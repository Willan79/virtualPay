<?php

declare(strict_types=1);

/**
 * webhook.php — recibe las notificaciones de cambio de estado que envía Rapyd.
 *
 * 1. Validar método, tamaño y tipo de contenido.
 * 2. Verificar la firma (cabeceras salt, timestamp y signature). Si no es válida → 401.
 * 3. Procesar el evento (ProcesadorPagos::procesarNotificacion).
 * 4. Responder 200 para que Rapyd no reintente; 503 si Rapyd no respondió (sí debe reintentar).
 */

require_once __DIR__ . '/../src/configuracion.php';

const TAMANO_MAXIMO_CUERPO = 1048576; // 1 MiB

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responderJson(405, ['success' => false, 'error' => 'Método no permitido.']);
}

if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    responderJson(415, ['success' => false, 'error' => 'Se esperaba application/json.']);
}

$cuerpoCrudo = (string) file_get_contents('php://input', false, null, 0, TAMANO_MAXIMO_CUERPO + 1);
if (strlen($cuerpoCrudo) > TAMANO_MAXIMO_CUERPO) {
    responderJson(413, ['success' => false, 'error' => 'El cuerpo es demasiado grande.']);
}

try {
    $clienteRapyd = crearClienteRapyd();

    // En PHP las cabeceras HTTP llegan en $_SERVER como HTTP_NOMBRE.
    $firmaValida = $clienteRapyd->webhookEsAutentico(
        configuracionObligatoria('RAPYD_WEBHOOK_URL'),
        (string) ($_SERVER['HTTP_SALT'] ?? ''),
        (string) ($_SERVER['HTTP_TIMESTAMP'] ?? ''),
        (string) ($_SERVER['HTTP_SIGNATURE'] ?? ''),
        $cuerpoCrudo,
    );
    if (!$firmaValida) {
        registrarEvento('advertencia', 'Webhook rechazado: firma inválida.', ['ip' => $_SERVER['REMOTE_ADDR'] ?? null]);
        responderJson(401, ['success' => false, 'error' => 'Firma inválida.']);
    }

    $evento = json_decode($cuerpoCrudo, true);
    if (!is_array($evento)) {
        responderJson(400, ['success' => false, 'error' => 'JSON no válido.']);
    }

    $procesador = new ProcesadorPagos(
        conectarBaseDatos(),
        $clienteRapyd,
        configuracionBooleana('RAPYD_WEBHOOK_VERIFY_WITH_API', true),
    );
    $resultado = $procesador->procesarNotificacion($evento);

    responderJson(200, ['success' => true, 'data' => ['outcome' => $resultado]]);
} catch (ExcepcionNotificacionInvalida $error) {
    responderJson(400, ['success' => false, 'error' => $error->getMessage()]);
} catch (ExcepcionRapyd $error) {
    // No se pudo confirmar el pago con Rapyd: no se cambió nada y Rapyd reintentará el webhook.
    registrarEvento('error', 'No se pudo confirmar el pago con Rapyd.', ['detalle' => $error->getMessage(), 'codigo' => $error->codigoError]);
    responderJson(503, ['success' => false, 'error' => 'Pasarela no disponible; reintente más tarde.']);
} catch (Throwable $error) {
    registrarEvento('error', 'Error interno procesando el webhook.', ['detalle' => $error->getMessage()]);
    responderJson(500, ['success' => false, 'error' => 'Error interno.']);
}
