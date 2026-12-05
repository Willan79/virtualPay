<?php

declare(strict_types=1);

//El webhook no tiene la estructura mínima esperada (id, type, data).
// Se lanza para que el webhook se registre en el log y se responda 400 a Rapyd.
final class ExcepcionNotificacionInvalida extends RuntimeException
{ 
}


// Lógica de negocio de los pagos:
// procesar las notificaciones (webhooks) de Rapyd y actualizar la transacción;
//acreditar el saldo de la billetera UNA sola vez cuando el pago se completa;
//convertir importes sin usar float (se trabaja en centavos).
 
final class ProcesadorPagos
{
    // Estado de Rapyd → estado local (valores permitidos por schema.sql).
    // REV (reversado) es null: se registra la notificación pero no cambia el estado local.
     
    public const ESTADOS_RAPYD = [
        'ACT' => 'pending',    // Activo: esperando el pago
        'CLO' => 'approved',   // Completado: el dinero se recibió
        'CAN' => 'cancelled',  // Cancelado
        'EXP' => 'cancelled',  // Expirado
        'ERR' => 'failed',     // Error en el pago
        'REV' => null,         // Reversado
    ];

    public const NOMBRES_ESTADOS_RAPYD = [
        'ACT' => 'Activo (pendiente de pago)',
        'CLO' => 'Completado',
        'CAN' => 'Cancelado',
        'EXP' => 'Expirado',
        'ERR' => 'Error',
        'REV' => 'Reversado',
    ];

    public function __construct(
        private readonly PDO $baseDatos,
        private readonly ClienteRapyd $clienteRapyd,
        private readonly bool $confirmarConApi = true,
    ) {
    }

    
    // Procesa un webhook cuya firma YA fue verificada.
     
    // Devuelve el resultado: processed, duplicate, ignored, unknown_reference o unknown_payment.
   
    public function procesarNotificacion(array $evento): string
    {
        $idWebhook = $evento['id'] ?? null;
        $tipoEvento = $evento['type'] ?? null;
        $datosPago = $evento['data'] ?? null;

        if (!is_string($idWebhook) || !str_starts_with($idWebhook, 'wh_') || !is_string($tipoEvento) || !is_array($datosPago)) {
            throw new ExcepcionNotificacionInvalida('El webhook no trae id, type o data válidos.');
        }

        // Solo interesan los eventos de pagos (PAYMENT_COMPLETED, PAYMENT_FAILED, ...).
        $idPago = $datosPago['id'] ?? null;
        if (!str_starts_with($tipoEvento, 'PAYMENT_') || !is_string($idPago) || !str_starts_with($idPago, 'payment_')) {
            registrarEvento('info', 'Webhook ignorado: no es de un pago.', ['webhook' => $idWebhook, 'tipo' => $tipoEvento]);

            return 'ignored';
        }

        // No se confía solo en el contenido del webhook: se pide el estado actual a Rapyd.
        if ($this->confirmarConApi) {
            try {
                $pago = $this->clienteRapyd->consultarPago($idPago);
            } catch (ExcepcionRapyd $error) {
                if (!$error->esPagoNoEncontrado()) {
                    throw $error;
                }
                // Se responde 200 para que Rapyd no reintente para siempre; queda en el log.
                registrarEvento('advertencia', 'Webhook de un pago que Rapyd no reconoce.', ['webhook' => $idWebhook, 'pago' => $idPago]);

                return 'unknown_payment';
            }
        } else {
            $pago = $datosPago;
        }

        $estadoRapyd = (string) ($pago['status'] ?? '');
        if (!array_key_exists($estadoRapyd, self::ESTADOS_RAPYD)) {
            throw new ExcepcionNotificacionInvalida("Estado de Rapyd desconocido: {$estadoRapyd}");
        }

        $transaccion = $this->buscarTransaccionDelPago($pago);
        if ($transaccion === null) {
            registrarEvento('advertencia', 'Webhook de un pago sin transacción local.', [
                'webhook' => $idWebhook,
                'pago' => $pago['id'] ?? $idPago,
                'referencia' => $pago['merchant_reference_id'] ?? null,
            ]);

            return 'unknown_reference';
        }

        // Todos los cambios van en una sola transacción SQL: o se guardan todos o ninguno.
        $this->baseDatos->beginTransaction();
        try {
            $resultado = $this->aplicarCambios((int) $transaccion['id'], $idWebhook, $tipoEvento, $pago);
            $this->baseDatos->commit();
        } catch (Throwable $error) {
            $this->baseDatos->rollBack();
            throw $error;
        }

        return $resultado;
    }

    
    //Busca la transacción local de un pago: primero por la referencia del comercio
    // (merchant_reference_id = reference_code) y, si no, por un intento de pago ya registrado.
    
    public function buscarTransaccionDelPago(array $pago): ?array
    {
        $referencia = $pago['merchant_reference_id'] ?? null;
        if (is_string($referencia) && $referencia !== '') {
            $consulta = $this->baseDatos->prepare('SELECT * FROM transactions WHERE reference_code = ?');
            $consulta->execute([$referencia]);
            $transaccion = $consulta->fetch();
            if ($transaccion !== false) {
                return $transaccion;
            }
        }

        $consulta = $this->baseDatos->prepare(
            'SELECT t.* FROM transactions t
             INNER JOIN payment_attempts a ON a.transaction_id = t.id
             WHERE a.gateway_transaction_id = ?'
        );
        $consulta->execute([(string) ($pago['id'] ?? '')]);
        $transaccion = $consulta->fetch();

        return $transaccion === false ? null : $transaccion;
    }

    /** @param array<string, mixed> $pago */
    private function aplicarCambios(int $idTransaccion, string $idWebhook, string $tipoEvento, array $pago): string
    {
        // Bloquear la transacción: si llegan dos webhooks a la vez, el segundo espera aquí.
        $consulta = $this->baseDatos->prepare('SELECT * FROM transactions WHERE id = ? FOR UPDATE');
        $consulta->execute([$idTransaccion]);
        $transaccion = $consulta->fetch();

        // Registrar la notificación. notification_key es UNIQUE: un webhook repetido no tiene efecto.
        $idNotificacion = $this->registrarNotificacion($idTransaccion, $idWebhook, $tipoEvento, $pago);
        if ($idNotificacion === null) {
            registrarEvento('info', 'Webhook duplicado; no se hace nada.', ['webhook' => $idWebhook]);

            return 'duplicate';
        }

        // Guardar (o actualizar) el intento de pago con el estado de Rapyd.
        $idIntento = $this->guardarIntentoPago($idTransaccion, $pago);

        // Cambiar el estado local si la regla de transición lo permite.
        $estadoActual = (string) $transaccion['status'];
        $estadoNuevo = self::ESTADOS_RAPYD[(string) $pago['status']];

        if ($estadoNuevo === 'approved' && !$this->importeCoincide($transaccion, $pago, $idWebhook)) {
            $estadoNuevo = null; // Importe o moneda distintos: no se aprueba ni se acredita.
        }

        if ($estadoNuevo !== null && self::puedeCambiarEstado($estadoActual, $estadoNuevo)) {
            $this->baseDatos->prepare('UPDATE transactions SET status = ? WHERE id = ?')->execute([$estadoNuevo, $idTransaccion]);
            $estadoActual = $estadoNuevo;
        }

        // Acreditar el saldo si quedó aprobada y todavía no se había acreditado.
        if ($estadoActual === 'approved' && $transaccion['credited_at'] === null) {
            $this->acreditarSaldo($transaccion, (string) $pago['id']);
        }

        $this->baseDatos->prepare('UPDATE payment_notifications SET processed_at = NOW(), payment_attempt_id = ? WHERE id = ?')
            ->execute([$idIntento, $idNotificacion]);

        registrarEvento('info', 'Webhook procesado.', [
            'webhook' => $idWebhook,
            'pago' => $pago['id'],
            'estado_rapyd' => $pago['status'],
            'estado_local' => $estadoActual,
        ]);

        return 'processed';
    }

    
    //Reglas de cambio de estado: `approved` es final y un estado terminal
    //nunca vuelve a `pending` (protege contra webhooks tardíos o desordenados).
    
    public static function puedeCambiarEstado(string $estadoActual, string $estadoNuevo): bool
    {
        if ($estadoActual === $estadoNuevo || $estadoActual === 'approved') {
            return false;
        }
        if ($estadoNuevo === 'pending') {
            return false;
        }

        return true;
    }

    
    private function acreditarSaldo(array $transaccion, string $idPago): void
    {
        $consulta = $this->baseDatos->prepare('SELECT * FROM wallets WHERE user_id = ? FOR UPDATE');
        $consulta->execute([$transaccion['user_id']]);
        $billetera = $consulta->fetch();
        if ($billetera === false) {
            // Provoca rollback: el webhook se puede reprocesar cuando exista la billetera.
            throw new RuntimeException('El usuario de la transacción no tiene billetera.');
        }

        $montoCentavos = self::aCentavos($transaccion['amount']);
        $saldoAntes = self::aCentavos($billetera['balance']);
        $saldoDespues = $saldoAntes + $montoCentavos;

        $this->baseDatos->prepare(
            'INSERT INTO wallet_movements (wallet_id, transaction_id, movement_type, amount, balance_before, balance_after, description)
             VALUES (?, ?, \'credit\', ?, ?, ?, ?)'
        )->execute([
            $billetera['id'],
            $transaccion['id'],
            self::aDecimal($montoCentavos),
            self::aDecimal($saldoAntes),
            self::aDecimal($saldoDespues),
            'Depósito Rapyd ' . $idPago,
        ]);

        $this->baseDatos->prepare('UPDATE wallets SET balance = ? WHERE id = ?')
            ->execute([self::aDecimal($saldoDespues), $billetera['id']]);
        $this->baseDatos->prepare('UPDATE transactions SET credited_at = NOW() WHERE id = ?')
            ->execute([$transaccion['id']]);

        registrarEvento('info', 'Saldo acreditado.', [
            'transaccion' => (int) $transaccion['id'],
            'billetera' => (int) $billetera['id'],
            'monto' => self::aDecimal($montoCentavos),
        ]);
    }

    
    //Inserta la notificación. Devuelve su id, o null si ese webhook ya se había recibido.

    
    private function registrarNotificacion(int $idTransaccion, string $idWebhook, string $tipoEvento, array $pago): ?int
    {
        // Solo se guardan identificadores y estados, nunca datos de la tarjeta.
        $resumen = [
            'webhook_id' => $idWebhook,
            'type' => $tipoEvento,
            'payment_id' => $pago['id'] ?? null,
            'status' => $pago['status'] ?? null,
            'amount' => $pago['amount'] ?? null,
            'currency' => $pago['currency_code'] ?? null,
            'merchant_reference_id' => $pago['merchant_reference_id'] ?? null,
            'confirmed_with_api' => $this->confirmarConApi,
        ];

        try {
            $this->baseDatos->prepare(
                'INSERT INTO payment_notifications
                    (transaction_id, notification_key, gateway_transaction_id, gateway_state, signature_valid, payload)
                 VALUES (?, ?, ?, ?, TRUE, ?)'
            )->execute([
                $idTransaccion,
                $idWebhook,
                $pago['id'] ?? null,
                $pago['status'] ?? null,
                json_encode($resumen, JSON_UNESCAPED_SLASHES),
            ]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) { // 1062 = clave duplicada en MySQL
                return null;
            }
            throw $error;
        }

        return (int) $this->baseDatos->lastInsertId();
    }

    /** @param array<string, mixed> $pago */
    private function guardarIntentoPago(int $idTransaccion, array $pago): int
    {
        // gateway_transaction_id es UNIQUE: si ya existe se actualiza su estado.
        $this->baseDatos->prepare(
            'INSERT INTO payment_attempts (transaction_id, gateway_transaction_id, gateway_state, response_code, response_message)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                id = LAST_INSERT_ID(id),
                gateway_state = VALUES(gateway_state),
                response_code = VALUES(response_code),
                response_message = VALUES(response_message)'
        )->execute([
            $idTransaccion,
            $pago['id'],
            $pago['status'],
            ($pago['failure_code'] ?? '') !== '' ? $pago['failure_code'] : null,
            ($pago['failure_message'] ?? '') !== '' ? $pago['failure_message'] : null,
        ]);

        return (int) $this->baseDatos->lastInsertId();
    }

    /**
     * El pago de Rapyd debe tener el mismo importe y moneda que la transacción local.
     *
     * @param array<string, mixed> $transaccion
     * @param array<string, mixed> $pago
     */
    private function importeCoincide(array $transaccion, array $pago, string $idWebhook): bool
    {
        try {
            $coincide = self::aCentavos($pago['amount'] ?? '') === self::aCentavos($transaccion['amount'])
                && strtoupper((string) ($pago['currency_code'] ?? '')) === strtoupper((string) $transaccion['currency']);
        } catch (InvalidArgumentException) {
            $coincide = false;
        }

        if (!$coincide) {
            registrarEvento('advertencia', 'El pago no coincide con la transacción; no se acredita.', [
                'webhook' => $idWebhook,
                'esperado' => $transaccion['amount'] . ' ' . $transaccion['currency'],
                'recibido' => ($pago['amount'] ?? '?') . ' ' . ($pago['currency_code'] ?? '?'),
            ]);
        }

        return $coincide;
    }

    /**
     * Convierte un importe a centavos (entero) sin errores de coma flotante.
     * Acepta "50000", "50000.5", "50000.50" (texto de MySQL) o un número JSON de Rapyd.
     * Rechaza más de 2 decimales en lugar de redondear.
     */
    public static function aCentavos(mixed $monto): int
    {
        if (is_float($monto)) {
            // json_encode da la representación decimal más corta del número (50000.5 → "50000.5").
            $monto = json_encode($monto);
        }
        $texto = trim((string) $monto);

        if (!preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $texto, $partes)) {
            throw new InvalidArgumentException("Importe no válido: {$texto}");
        }

        return (int) $partes[1] * 100 + (int) str_pad($partes[2] ?? '0', 2, '0');
    }

    /** Convierte centavos a texto decimal para MySQL: 5000050 → "50000.50". */
    public static function aDecimal(int $centavos): string
    {
        return intdiv($centavos, 100) . '.' . str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }
}
