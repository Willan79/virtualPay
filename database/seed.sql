
USE virtualsoft_payments;

-- Usuario de prueba
INSERT INTO users (name, email)
VALUES (
    'Usuario de Prueba',
    'test@virtualsoft.com'
)
ON DUPLICATE KEY UPDATE
    id = LAST_INSERT_ID(id);

-- Recuperar el ID del usuario
SET @user_id = LAST_INSERT_ID();

-- Crear su billetera si todavía no existe
INSERT INTO wallets (user_id, balance, currency)
VALUES (
    @user_id,
    0.00,
    'COP'
)
ON DUPLICATE KEY UPDATE
    id = LAST_INSERT_ID(id);

-- Consultar usuario y billetera
SELECT
    u.id AS user_id,
    u.name,
    u.email,
    w.id AS wallet_id,
    w.balance,
    w.currency
FROM users u
INNER JOIN wallets w ON w.user_id = u.id
WHERE u.id = @user_id;
