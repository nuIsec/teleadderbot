-- SQLite Database Schema for Telegram Group & Account Manager Bot

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    telegram_id INTEGER NOT NULL UNIQUE,
    username TEXT NULL,
    first_name TEXT NULL,
    last_name TEXT NULL,
    role TEXT NOT NULL DEFAULT 'user', -- 'user' | 'admin'
    language TEXT NOT NULL DEFAULT 'en', -- 'en' | 'ar' | 'ru' | 'zh'
    is_blocked INTEGER NOT NULL DEFAULT 0,
    block_reason TEXT NULL,
    conversation_state TEXT NULL,
    state_payload_enc TEXT NULL,
    state_updated_at TEXT NULL,
    last_active_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_users_telegram_id ON users(telegram_id);
CREATE INDEX IF NOT EXISTS idx_users_is_blocked ON users(is_blocked);
CREATE INDEX IF NOT EXISTS idx_users_last_active ON users(last_active_at);

CREATE TABLE IF NOT EXISTS telegram_accounts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_telegram_id INTEGER NOT NULL,
    phone_masked TEXT NOT NULL,
    phone_hash TEXT NOT NULL,
    phone_enc TEXT NOT NULL,
    account_telegram_id INTEGER NULL,
    account_username TEXT NULL,
    account_display_name TEXT NULL,
    session_ref TEXT NOT NULL UNIQUE,
    session_key_hash TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'authorized', -- 'authorized' | 'reauth_required' | 'disconnected' | 'error'
    has_2fa INTEGER NOT NULL DEFAULT 0,
    last_error_code TEXT NULL,
    last_checked_at TEXT NULL,
    connected_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    FOREIGN KEY (user_telegram_id) REFERENCES users(telegram_id) ON DELETE CASCADE,
    UNIQUE (user_telegram_id, phone_hash)
);

CREATE INDEX IF NOT EXISTS idx_accounts_user_id ON telegram_accounts(user_telegram_id);
CREATE INDEX IF NOT EXISTS idx_accounts_status ON telegram_accounts(status);

CREATE TABLE IF NOT EXISTS mandatory_channels (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    channel_identifier TEXT NOT NULL UNIQUE, -- '@channel' or '-100...'
    channel_title TEXT NOT NULL,
    invite_link TEXT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    added_by_admin_id INTEGER NOT NULL,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_channels_active ON mandatory_channels(is_active);

CREATE TABLE IF NOT EXISTS subscription_checks (
    user_telegram_id INTEGER PRIMARY KEY,
    all_subscribed INTEGER NOT NULL DEFAULT 0,
    checked_at TEXT NOT NULL,
    FOREIGN KEY (user_telegram_id) REFERENCES users(telegram_id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS bot_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NOT NULL,
    updated_by_admin_id INTEGER NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS announcements (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    target_audience TEXT NOT NULL DEFAULT 'active',
    sent_count INTEGER NOT NULL DEFAULT 0,
    failed_count INTEGER NOT NULL DEFAULT 0,
    created_by_admin_id INTEGER NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS activity_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_telegram_id INTEGER NULL,
    action TEXT NOT NULL,
    target_ref TEXT NULL,
    status TEXT NOT NULL DEFAULT 'info', -- 'info' | 'success' | 'warning' | 'error'
    details TEXT NULL,
    created_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_logs_created_at ON activity_logs(created_at);
CREATE INDEX IF NOT EXISTS idx_logs_user_id ON activity_logs(user_telegram_id);

CREATE TABLE IF NOT EXISTS account_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_telegram_id INTEGER NOT NULL,
    account_id INTEGER NULL,
    type TEXT NOT NULL, -- 'connected' | 'reauth_required' | 'disconnected' | 'removed' | 'admin_notice'
    message TEXT NOT NULL,
    is_read INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    FOREIGN KEY (user_telegram_id) REFERENCES users(telegram_id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_notifications_user_read ON account_notifications(user_telegram_id, is_read);
