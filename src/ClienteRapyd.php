<?php

declare(strict_types=1);


//Error al hablar con Rapyd.
//$codigoError: código que devuelve Rapyd (por ejemplo ERROR_GET_PAYMENT), o null.
//$esErrorDeConexion: true si no hubo respuesta (timeout, DNS, red).

final class ExcepcionRapyd extends RuntimeException
{
    public function __construct(
        string $mensaje,
        public readonly ?string $codigoError = null,
        public readonly int $codigoHttp = 0,
        public readonly bool $esErrorDeConexion = false,
    ) {
        parent::__construct($mensaje);
    }

    //Rapyd responde ERROR_GET_PAYMENT cuando el pago consultado no existe.
    public function esPagoNoEncontrado(): bool
    {
        return $this->codigoError === 'ERROR_GET_PAYMENT';
    }
}

/**
 * Cliente mínimo de la API de Rapyd: firma las peticiones, consulta pagos,
 * crea páginas de pago (checkout) y verifica la firma de los webhooks.
 */
final class ClienteRapyd
{
    public function __construct(
        private readonly string $claveAcceso,
        private readonly string $claveSecreta,
        private readonly string $urlBase,
    ) {
    }

    /**
     * Consulta un pago: GET /v1/payments/{id}.
     */
    public function consultarPago(string $idPago): array
    {
        return $this->enviarPeticion('get', '/v1/payments/' . rawurlencode($idPago), '');
    }

    /**
     * Crea una página de pago alojada por Rapyd: POST /v1/checkout.
     * La clave de idempotencia evita crear dos cobros si se reintenta tras un timeout.
     */
    public function crearCheckout(array $datos, string $claveIdempotencia): array
    {
        // La firma se calcula sobre exactamente el mismo JSON compacto que se envía.
        $cuerpo = json_encode($datos, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->enviarPeticion('post', '/v1/checkout', $cuerpo, $claveIdempotencia);
    }

    /**
     * Comprueba que un webhook lo envió Rapyd, comparando la firma recibida con la esperada.
     */
    public function webhookEsAutentico(string $urlWebhook, string $salt, string $marcaTiempo, string $firmaRecibida, string $cuerpoCrudo): bool
    {
        if ($salt === '' || $firmaRecibida === '' || !ctype_digit($marcaTiempo)) {
            return false;
        }

        // Rechaza webhooks antiguos o con fecha futura: limita los ataques de replay.
        if (abs(time() - (int) $marcaTiempo) > 300) {
            return false;
        }

        $firmaEsperada = $this->firmarWebhook($urlWebhook, $salt, $marcaTiempo, $cuerpoCrudo);

        // hash_equals compara en tiempo constante: no revela información por tiempos de respuesta.
        return hash_equals($firmaEsperada, $firmaRecibida);
    }

    /** Firma de un webhook: url + salt + timestamp + access_key + secret_key + cuerpo. */
    public function firmarWebhook(string $urlWebhook, string $salt, string $marcaTiempo, string $cuerpo): string
    {
        return $this->firmar($urlWebhook . $salt . $marcaTiempo . $this->claveAcceso . $this->claveSecreta . $cuerpo);
    }

    /** @return array<string, mixed> */
    private function enviarPeticion(string $metodo, string $ruta, string $cuerpo, ?string $claveIdempotencia = null): array
    {
        $salt = bin2hex(random_bytes(8));
        $marcaTiempo = (string) time();

        // Firma de petición: metodo (minúsculas) + ruta + salt + timestamp + access_key + secret_key + cuerpo.
        $firma = $this->firmar($metodo . $ruta . $salt . $marcaTiempo . $this->claveAcceso . $this->claveSecreta . $cuerpo);

        $cabeceras = [
            'Content-Type: application/json',
            'access_key: ' . $this->claveAcceso,
            'salt: ' . $salt,
            'timestamp: ' . $marcaTiempo,
            'signature: ' . $firma,
        ];
        if ($claveIdempotencia !== null) {
            $cabeceras[] = 'idempotency: ' . $claveIdempotencia;
        }

        $curl = curl_init(rtrim($this->urlBase, '/') . $ruta);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => strtoupper($metodo),
            CURLOPT_HTTPHEADER => $cabeceras,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => (int) configuracion('RAPYD_CONNECT_TIMEOUT', '5'),
            CURLOPT_TIMEOUT => (int) configuracion('RAPYD_TIMEOUT', '15'),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // En Windows, usa el almacén de certificados del sistema: PHP no trae CA bundle.
            CURLOPT_SSL_OPTIONS => defined('CURLSSLOPT_NATIVE_CA') ? CURLSSLOPT_NATIVE_CA : 0,
        ]);
        if ($cuerpo !== '') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $cuerpo);
        }

        $respuesta = curl_exec($curl);
        $codigoHttp = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $errorConexion = curl_error($curl);
        curl_close($curl);

        if ($respuesta === false) {
            throw new ExcepcionRapyd('No fue posible comunicarse con Rapyd: ' . $errorConexion, null, 0, true);
        }

        return $this->leerRespuesta((string) $respuesta, $codigoHttp);
    }

    /**
     * Rapyd envuelve cada respuesta así:
     * {"status": {"status": "SUCCESS" | "ERROR", "error_code": "..."}, "data": {...}}
    
     */
    private function leerRespuesta(string $respuesta, int $codigoHttp): array
    {
        $json = json_decode($respuesta, true);
        if (!is_array($json) || !isset($json['status']) || !is_array($json['status'])) {
            throw new ExcepcionRapyd('Rapyd devolvió una respuesta que no se puede interpretar.', null, $codigoHttp);
        }

        $codigoError = ($json['status']['error_code'] ?? '') !== '' ? (string) $json['status']['error_code'] : null;
        if ($codigoHttp < 200 || $codigoHttp >= 300 || ($json['status']['status'] ?? '') !== 'SUCCESS') {
            throw new ExcepcionRapyd('Rapyd rechazó la solicitud.', $codigoError, $codigoHttp);
        }

        if (!isset($json['data']) || !is_array($json['data'])) {
            throw new ExcepcionRapyd('La respuesta de Rapyd no trae datos.', null, $codigoHttp);
        }

        return $json['data'];
    }

    /**
     * Detalle importante: el ejemplo oficial de Rapyd en PHP codifica en Base64
     * el resultado HEXADECIMAL del HMAC, no los bytes crudos.
     */
    private function firmar(string $texto): string
    {
        return base64_encode(hash_hmac('sha256', $texto, $this->claveSecreta));
    }
}
