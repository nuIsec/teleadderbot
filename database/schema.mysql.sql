-- MySQL / MariaDB Database Schema for Telegram Group & Account Manager Bot

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    telegram_id BIGINT NOT NULL UNIQUE,
    username VARCHAR(128) NULL,
    first_name VARCHAR(255) NULL,
    last_name VARCHAR(255) NULL,
    role VARCHAR(32) NOT NULL DEFAULT 'user',
    language VARCHAR(8) NOT NULL DEFAULT 'en',
    is_blocked TINYINT(1) NOT NULL DEFAULT 0,
    block_reason VARCHAR(500) NULL,
    conversation_state VARCHAR(128) NULL,
    state_payload_enc TEXT NULL,
    state_updated_at DATETIME NULL,
    last_active_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_users_is_blocked (is_blocked),
    INDEX idx_users_last_active (last_active_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS telegram_accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_telegram_id BIGINT NOT NULL,
    phone_masked VARCHAR(64) NOT NULL,
    phone_hash CHAR(64) NOT NULL,
    phone_enc TEXT NOT NULL,
    account_telegram_id BIGINT NULL,
    account_username VARCHAR(128) NULL,
    account_display_name VARCHAR(255) NULL,
    session_ref VARCHAR(128) NOT NULL UNIQUE,
    session_key_hash CHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'authorized',
    has_2fa TINYINT(1) NOT NULL DEFAULT 0,
    last_error_code VARCHAR(128) NULL,
    last_checked_at DATETIME NULL,
    connected_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uniq_user_phone (user_telegram_id, phone_hash),
    INDEX idx_accounts_status (status),
    CONSTRAINT fk_accounts_user FOREIGN KEY (user_telegram_id) REFERENCES users(telegram_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mandatory_channels (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    channel_identifier VARCHAR(191) NOT NULL UNIQUE,
    channel_title VARCHAR(255) NOT NULL,
    invite_link VARCHAR(500) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    added_by_admin_id BIGINT NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_channels_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS subscription_checks (
    user_telegram_id BIGINT PRIMARY KEY,
    all_subscribed TINYINT(1) NOT NULL DEFAULT 0,
    checked_at DATETIME NOT NULL,
    CONSTRAINT fk_sub_user FOREIGN KEY (user_telegram_id) REFERENCES users(telegram_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bot_settings (
    setting_key VARCHAR(128) PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_by_admin_id BIGINT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS announcements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    target_audience VARCHAR(64) NOT NULL DEFAULT 'active',
    sent_count INT NOT NULL DEFAULT 0,
    failed_count INT NOT NULL DEFAULT 0,
    created_by_admin_id BIGINT NOT NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_telegram_id BIGINT NULL,
    action VARCHAR(128) NOT NULL,
    target_ref VARCHAR(191) NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'info',
    details TEXT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_logs_created_at (created_at),
    INDEX idx_logs_user_id (user_telegram_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_notifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_telegram_id BIGINT NOT NULL,
    account_id BIGINT UNSIGNED NULL,
    type VARCHAR(64) NOT NULL,
    message TEXT NOT NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    INDEX idx_notifications_user_read (user_telegram_id, is_read),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_telegram_id) REFERENCES users(telegram_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
