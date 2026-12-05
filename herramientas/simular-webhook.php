<?php

declare(strict_types=1);

/**
 * Herramienta de DESARROLLO: envía al servidor local un webhook firmado igual que Rapyd,
 * usando las claves y RAPYD_WEBHOOK_URL del .env. Sirve para probar sin una URL pública.
 *
 * Con RAPYD_WEBHOOK_VERIFY_WITH_API=true el servidor consulta el pago real en Rapyd,
 * así que --pago debe existir en Sandbox. Para una prueba 100 % local use false.
 *
 * Uso:
 *   php herramientas/simular-webhook.php --referencia=VP-PRUEBA-1 --monto=50000
 *        [--moneda=COP] [--estado=CLO] [--pago=payment_xxx] [--id-webhook=wh_xxx] [--firma-falsa]
 */

require_once __DIR__ . '/../src/configuracion.php';

$opciones = getopt('', ['referencia:', 'monto:', 'moneda::', 'estado::', 'pago::', 'id-webhook::', 'firma-falsa']);
if (!isset($opciones['referencia'], $opciones['monto'])) {
    fwrite(STDERR, "Uso: php herramientas/simular-webhook.php --referencia=VP-PRUEBA-1 --monto=50000 [--estado=CLO]\n");
    exit(1);
}

$estado = strtoupper((string) ($opciones['estado'] ?? 'CLO'));
$tiposEvento = [
    'CLO' => 'PAYMENT_COMPLETED', 'ERR' => 'PAYMENT_FAILED', 'EXP' => 'PAYMENT_EXPIRED',
    'CAN' => 'PAYMENT_CANCELED', 'REV' => 'PAYMENT_REVERSED', 'ACT' => 'PAYMENT_SUCCEEDED',
];
$idPago = (string) ($opciones['pago'] ?? 'payment_' . bin2hex(random_bytes(16)));

// Mismo formato que envía Rapyd. El monto va como número JSON.
$cuerpo = json_encode([
    'id' => (string) ($opciones['id-webhook'] ?? 'wh_' . bin2hex(random_bytes(16))),
    'type' => $tiposEvento[$estado] ?? 'PAYMENT_UPDATED',
    'data' => [
        'id' => $idPago,
        'status' => $estado,
        'amount' => is_numeric($opciones['monto']) ? $opciones['monto'] + 0 : $opciones['monto'],
        'currency_code' => strtoupper((string) ($opciones['moneda'] ?? 'COP')),
        'merchant_reference_id' => (string) $opciones['referencia'],
        'created_at' => time(),
        'paid_at' => $estado === 'CLO' ? time() : 0,
    ],
    'status' => 'NEW',
    'created_at' => time(),
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

$urlWebhook = configuracionObligatoria('RAPYD_WEBHOOK_URL');
$salt = bin2hex(random_bytes(8));
$marcaTiempo = (string) time();
$firma = crearClienteRapyd()->firmarWebhook($urlWebhook, $salt, $marcaTiempo, $cuerpo);
if (isset($opciones['firma-falsa'])) {
    $firma = base64_encode(str_repeat('0', 64)); // Para comprobar que el servidor responde 401.
}

$curl = curl_init($urlWebhook);
curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $cuerpo,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'salt: ' . $salt, 'timestamp: ' . $marcaTiempo, 'signature: ' . $firma],
]);
$respuesta = curl_exec($curl);
$codigoHttp = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
curl_close($curl);

echo "POST {$urlWebhook}\nPago: {$idPago}\nHTTP {$codigoHttp}\n{$respuesta}\n";
