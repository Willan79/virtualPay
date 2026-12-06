
CREATE DATABASE IF NOT EXISTS virtualsoft_payments
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE virtualsoft_payments;


-- USERS

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(180) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT uq_users_email UNIQUE (email)
) ENGINE=InnoDB;


-- WALLETS

CREATE TABLE wallets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    currency CHAR(3) NOT NULL DEFAULT 'COP',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT uq_wallets_user UNIQUE (user_id),

    CONSTRAINT chk_wallets_balance
        CHECK (balance >= 0),

    CONSTRAINT fk_wallets_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT
) ENGINE=InnoDB;


-- TRANSACTIONS

CREATE TABLE transactions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    reference_code VARCHAR(100) NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'COP',
    status VARCHAR(30) NOT NULL DEFAULT 'pending',
    credited_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT uq_transactions_reference
        UNIQUE (reference_code),

    CONSTRAINT chk_transactions_amount
        CHECK (amount > 0),

    CONSTRAINT chk_transactions_status
        CHECK (status IN (
            'pending',
            'approved',
            'rejected',
            'cancelled',
            'failed'
        )),

    CONSTRAINT fk_transactions_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    INDEX idx_transactions_user (user_id),
    INDEX idx_transactions_status (status),
    INDEX idx_transactions_created (created_at)
) ENGINE=InnoDB;


-- PAYMENT ATTEMPTS

CREATE TABLE payment_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    transaction_id BIGINT UNSIGNED NOT NULL,
    gateway_transaction_id VARCHAR(120) NULL,
    gateway_order_id VARCHAR(120) NULL,
    gateway_state VARCHAR(50) NULL,
    response_code VARCHAR(50) NULL,
    response_message TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT uq_payment_gateway_transaction
        UNIQUE (gateway_transaction_id),

    CONSTRAINT uq_payment_gateway_order
        UNIQUE (gateway_order_id),

    CONSTRAINT fk_attempts_transaction
        FOREIGN KEY (transaction_id)
        REFERENCES transactions(id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    INDEX idx_attempts_transaction (transaction_id),
    INDEX idx_attempts_gateway_state (gateway_state)
) ENGINE=InnoDB;


-- WALLET MOVEMENTS

CREATE TABLE wallet_movements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    wallet_id BIGINT UNSIGNED NOT NULL,
    transaction_id BIGINT UNSIGNED NOT NULL,
    movement_type VARCHAR(10) NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    balance_before DECIMAL(15,2) NOT NULL,
    balance_after DECIMAL(15,2) NOT NULL,
    description VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT uq_movement_transaction_type
        UNIQUE (transaction_id, movement_type),

    CONSTRAINT chk_movement_type
        CHECK (movement_type IN ('credit', 'debit')),

    CONSTRAINT chk_movement_amount
        CHECK (amount > 0),

    CONSTRAINT chk_movement_balances
        CHECK (
            balance_before >= 0
            AND balance_after >= 0
            AND (
                (movement_type = 'credit'
                    AND balance_after = balance_before + amount)
                OR
                (movement_type = 'debit'
                    AND balance_after = balance_before - amount)
            )
        ),

    CONSTRAINT fk_movements_wallet
        FOREIGN KEY (wallet_id)
        REFERENCES wallets(id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_movements_transaction
        FOREIGN KEY (transaction_id)
        REFERENCES transactions(id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    INDEX idx_movements_wallet (wallet_id),
    INDEX idx_movements_created (created_at)
) ENGINE=InnoDB;


-- PAYMENT NOTIFICATIONS

CREATE TABLE payment_notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    transaction_id BIGINT UNSIGNED NOT NULL,
    payment_attempt_id BIGINT UNSIGNED NULL,
    notification_key VARCHAR(255) NOT NULL,
    gateway_transaction_id VARCHAR(120) NULL,
    gateway_state VARCHAR(50) NULL,
    signature_valid BOOLEAN NOT NULL DEFAULT FALSE,
    processed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    payload JSON NOT NULL,

    CONSTRAINT uq_notification_key
        UNIQUE (notification_key),

    CONSTRAINT fk_notifications_transaction
        FOREIGN KEY (transaction_id)
        REFERENCES transactions(id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_notifications_attempt
        FOREIGN KEY (payment_attempt_id)
        REFERENCES payment_attempts(id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    INDEX idx_notifications_transaction (transaction_id),
    INDEX idx_notifications_gateway_transaction (
        gateway_transaction_id
    ),
    INDEX idx_notifications_processed (processed_at)
) ENGINE=InnoDB;
