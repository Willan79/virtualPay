<?php

declare(strict_types=1);

/**
 * Herramienta de DEMOSTRACIÓN con Rapyd Sandbox:
 * 1. Crea la transacción local en estado `pending` con una referencia única.
 * 2. Crea una página de pago (checkout) en Rapyd con merchant_reference_id = esa referencia.
 * 3. Muestra la URL donde se paga con un método de prueba.
 *
 * El saldo NO se acredita aquí: solo cuando llega el webhook verificado PAYMENT_COMPLETED.
 *
 * Uso:
 *   php herramientas/crear-deposito.php --usuario=1 --monto=50000 [--pais=CO]
 */

require_once __DIR__ . '/../src/configuracion.php';

$opciones = getopt('', ['usuario:', 'monto:', 'pais::']);
if (!isset($opciones['usuario'], $opciones['monto'])) {
    fwrite(STDERR, "Uso: php herramientas/crear-deposito.php --usuario=1 --monto=50000 [--pais=CO]\n");
    exit(1);
}

$baseDatos = conectarBaseDatos();
$idUsuario = (int) $opciones['usuario'];

$consulta = $baseDatos->prepare('SELECT * FROM wallets WHERE user_id = ?');
$consulta->execute([$idUsuario]);
$billetera = $consulta->fetch();
if ($billetera === false) {
    fwrite(STDERR, "El usuario {$idUsuario} no existe o no tiene billetera. ¿Ejecutó database/seed.sql?\n");
    exit(1);
}

try {
    $montoCentavos = ProcesadorPagos::aCentavos($opciones['monto']);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
if ($montoCentavos <= 0) {
    fwrite(STDERR, "El monto debe ser mayor que cero.\n");
    exit(1);
}
$monto = ProcesadorPagos::aDecimal($montoCentavos);
$moneda = (string) $billetera['currency'];

// Rapyd admite hasta 45 caracteres en merchant_reference_id.
$referencia = 'VP-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
$baseDatos->prepare('INSERT INTO transactions (user_id, reference_code, amount, currency) VALUES (?, ?, ?, ?)')
    ->execute([$idUsuario, $referencia, $monto, $moneda]);

$urlAplicacion = rtrim((string) configuracion('APP_URL', 'http://localhost:8888'), '/');

try {
    $checkout = crearClienteRapyd()->crearCheckout([
        'amount' => $monto,
        'currency' => $moneda,
        'country' => strtoupper((string) ($opciones['pais'] ?? 'CO')),
        'merchant_reference_id' => $referencia,
        'complete_checkout_url' => $urlAplicacion . '/',
        'cancel_checkout_url' => $urlAplicacion . '/',
    ], $referencia);
} catch (ExcepcionRapyd $error) {
    fwrite(STDERR, sprintf(
        "Rapyd rechazó la solicitud (HTTP %d, %s). La transacción %s queda en pending.\n",
        $error->codigoHttp,
        $error->codigoError ?? 'sin código',
        $referencia,
    ));
    exit(1);
}

echo "Transacción local : {$referencia} (pending)\n";
echo "Monto             : {$monto} {$moneda}\n";
echo 'URL de pago       : ' . ($checkout['redirect_url'] ?? '?') . "\n\n";
echo "Abra la URL, pague con un método de prueba del Sandbox y espere el webhook PAYMENT_COMPLETED.\n";
