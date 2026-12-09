<?php
declare(strict_types=1);

/**
 * Application Configuration File
 *
 * Keep this file private and never commit real credentials to version control.
 * Environment variables (if set in hosting/server config) override the defaults below.
 */

// Required Telegram API constants (obtain from https://my.telegram.org)
if (!defined('TELEGRAM_API_ID')) {
    define('TELEGRAM_API_ID', getenv('TELEGRAM_API_ID') ?: 'YOUR_API_ID');
}
if (!defined('TELEGRAM_API_HASH')) {
    define('TELEGRAM_API_HASH', getenv('TELEGRAM_API_HASH') ?: 'YOUR_API_HASH');
}
if (!defined('TELEGRAM_BOT_TOKEN')) {
    define('TELEGRAM_BOT_TOKEN', getenv('TELEGRAM_BOT_TOKEN') ?: 'YOUR_BOT_TOKEN');
}
if (!defined('TELEGRAM_WEBHOOK_SECRET')) {
    define('TELEGRAM_WEBHOOK_SECRET', getenv('TELEGRAM_WEBHOOK_SECRET') ?: 'CHANGE_THIS_WEBHOOK_SECRET');
}

// Parse comma-separated admin Telegram IDs from env if provided, otherwise use array below
$envAdmins = getenv('ADMIN_TELEGRAM_IDS');
$adminIds = $envAdmins !== false && trim($envAdmins) !== ''
    ? array_values(array_filter(array_map('intval', explode(',', $envAdmins)), static fn(int $id): bool => $id > 0))
    : [123456789];

return [
    'app' => [
        'name' => 'Telegram Group & Account Manager Bot',
        'version' => '1.0.0',
        'timezone' => getenv('APP_TIMEZONE') ?: 'UTC',
        'debug' => false, // Always keep false in production to avoid leaking internals
        'encryption_key' => getenv('APP_ENCRYPTION_KEY') ?: 'CHANGE_THIS_32_BYTE_RANDOM_ENCRYPTION_KEY_HEX',
        'max_accounts_per_user' => (int) (getenv('MAX_ACCOUNTS_PER_USER') ?: 5),
        'session_check_interval_seconds' => (int) (getenv('SESSION_CHECK_INTERVAL') ?: 3600),
        'auth_flow_ttl_seconds' => 600,
    ],

    'telegram' => [
        'api_id' => TELEGRAM_API_ID,
        'api_hash' => TELEGRAM_API_HASH,
        'bot_token' => TELEGRAM_BOT_TOKEN,
        'webhook_secret' => TELEGRAM_WEBHOOK_SECRET,
        'api_base_url' => 'https://api.telegram.org',
        'request_timeout_seconds' => 20,
    ],

    'admins' => $adminIds,

    'database' => [
        // Supported drivers: 'sqlite' (zero-setup default) or 'mysql'
        'driver' => getenv('DB_DRIVER') ?: 'sqlite',
        'sqlite_path' => getenv('DB_SQLITE_PATH') ?: __DIR__ . '/storage/database/bot.sqlite',
        'mysql' => [
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('DB_PORT') ?: 3306),
            'database' => getenv('DB_NAME') ?: 'telegram_manager_bot',
            'username' => getenv('DB_USER') ?: 'YOUR_DB_USER',
            'password' => getenv('DB_PASS') ?: 'YOUR_DB_PASS',
            'charset' => 'utf8mb4',
        ],
    ],

    'storage' => [
        'base_path' => __DIR__ . '/storage',
        'database_path' => __DIR__ . '/storage/database',
        'sessions_path' => __DIR__ . '/storage/sessions',
        'logs_path' => __DIR__ . '/storage/logs',
        'exports_path' => __DIR__ . '/storage/exports',
    ],
];
