<?php

declare(strict_types=1);

//formulario para consultar el estado de una transacción en la API de Rapyd.

//Al enviar el ID (payment_...), se consulta GET /v1/payments/{id} y se muestra el estado
//en Rapyd junto con la transacción local de VirtualPay, si existe.
 

require_once __DIR__ . '/../src/configuracion.php';

$idPago = trim((string) ($_GET['payment_id'] ?? ''));
$pago = null;
$transaccionLocal = null;
$mensajeError = null;

if ($idPago !== '') {
    if (!preg_match('/^payment_[A-Za-z0-9]{1,64}$/', $idPago)) {
        $mensajeError = 'El ID debe tener el formato payment_ seguido de letras y números.';
    } else {
        try {
            $clienteRapyd = crearClienteRapyd();
            $pago = $clienteRapyd->consultarPago($idPago);

            // La consulta local es opcional: si la base no responde, igual se muestra el estado de Rapyd.
            try {
                $procesador = new ProcesadorPagos(conectarBaseDatos(), $clienteRapyd);
                $transaccionLocal = $procesador->buscarTransaccionDelPago($pago);
            } catch (PDOException $error) {
                registrarEvento('error', 'No se pudo consultar la base de datos.', ['detalle' => $error->getMessage()]);
            }
        } catch (ExcepcionRapyd $error) {
            $mensajeError = $error->esPagoNoEncontrado()
                ? 'Rapyd no encontró ninguna transacción con ese ID.'
                : 'No fue posible consultar Rapyd en este momento. Intente de nuevo.';
            registrarEvento('advertencia', 'Consulta de pago fallida.', ['pago' => $idPago, 'codigo' => $error->codigoError]);
        } catch (Throwable $error) {
            $mensajeError = 'Error interno. Revise storage/logs/app.log.';
            registrarEvento('error', 'Error en la consulta.', ['detalle' => $error->getMessage()]);
        }
    }
}

// Convierte un timestamp a formato legible, o devuelve '—' si no es válido.
function formatearFecha(mixed $marcaTiempo): string
{
    return is_int($marcaTiempo) && $marcaTiempo > 0 ? gmdate('Y-m-d H:i:s', $marcaTiempo) . ' UTC' : '—';
}

$filasResultado = [];
$claseResultado = '';
if ($pago !== null) {
    $estado = (string) ($pago['status'] ?? '');
    $claseResultado = match ($estado) {
        'CLO' => 'aprobado',
        'ACT' => 'pendiente',
        default => 'fallido',
    };

    $filasResultado = [
        'ID de transacción' => $pago['id'] ?? $idPago,
        'Estado en Rapyd' => $estado . ' — ' . (ProcesadorPagos::NOMBRES_ESTADOS_RAPYD[$estado] ?? 'Desconocido'),
        'Monto' => ($pago['amount'] ?? '?') . ' ' . ($pago['currency_code'] ?? ''),
        'Referencia del comercio' => ($pago['merchant_reference_id'] ?? '') ?: '—',
        'Creado' => formatearFecha($pago['created_at'] ?? null),
        'Pagado' => formatearFecha($pago['paid_at'] ?? null),
    ];
    if (($pago['failure_message'] ?? '') !== '') {
        $filasResultado['Motivo del fallo'] = $pago['failure_message'];
    }
    $filasResultado['Transacción local'] = $transaccionLocal === null
        ? 'No está vinculada a una transacción de VirtualPay'
        : $transaccionLocal['reference_code'] . ' — estado ' . $transaccionLocal['status']
            . ($transaccionLocal['credited_at'] !== null ? ' — saldo acreditado' : ' — saldo no acreditado');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>VirtualPay — Consulta de transacción</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f4f6f8; color: #1d2733; margin: 0; }
        main { max-width: 640px; margin: 48px auto; padding: 0 16px; }
        h1 { margin-bottom: 4px; }
        .subtitulo { color: #5b6876; margin-top: 0; }
        form { display: flex; gap: 8px; margin: 24px 0; }
        input { flex: 1; padding: 10px 12px; font-size: 1rem; border: 1px solid #c3ccd5; border-radius: 6px; }
        button { padding: 10px 18px; font-size: 1rem; border: 0; border-radius: 6px; background: #1f5eff; color: #fff; cursor: pointer; }
        .resultado { background: #fff; border-radius: 8px; padding: 16px 20px; border-left: 6px solid #8a96a3; }
        .aprobado { border-color: #1e9e5a; } .pendiente { border-color: #e0a100; } .fallido { border-color: #d64545; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 16px; margin: 0; }
        dt { font-weight: 600; } dd { margin: 0; word-break: break-all; }
    </style>
</head>
<body>
<main>
    <h1>VirtualPay</h1>
    <p class="subtitulo">Consulta el estado de una transacción en la pasarela Rapyd.</p>

    <form method="get" action="">
        <input name="payment_id" placeholder="payment_..." aria-label="ID de transacción"
               value="<?= escapar($idPago) ?>" maxlength="80" required autocomplete="off">
        <button type="submit">Consultar</button>
    </form>

    <?php if ($mensajeError !== null): ?>
        <section class="resultado fallido" role="alert">
            <h2>No se pudo consultar</h2>
            <p><?= escapar($mensajeError) ?></p>
        </section>
    <?php elseif ($pago !== null): ?>
        <section class="resultado <?= $claseResultado ?>">
            <h2>Resultado</h2>
            <dl>
                <?php foreach ($filasResultado as $etiqueta => $valor): ?>
                    <dt><?= escapar($etiqueta) ?></dt>
                    <dd><?= escapar($valor) ?></dd>
                <?php endforeach; ?>
            </dl>
        </section>
    <?php endif; ?>
</main>
</body>
</html>
