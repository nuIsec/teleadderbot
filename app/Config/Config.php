<?php
declare(strict_types=1);

namespace App\Config;

/**
 * Immutable configuration wrapper loaded from the project's single .env file.
 * Safeguards sensitive credentials and resolves relative storage paths safely.
 */
final class Config
{
    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function fromEnvFile(string $envPath, string $projectRoot): self
    {
        $root = rtrim($projectRoot, '/\\');
        $vars = EnvLoader::load($envPath);

        $get = static function (string $key, string $default = '') use ($vars): string {
            if (array_key_exists($key, $vars) && $vars[$key] !== '') {
                return $vars[$key];
            }
            $envVal = getenv($key);
            return ($envVal !== false && $envVal !== '') ? $envVal : $default;
        };

        $resolvePath = static function (string $rawPath, string $fallbackRelative) use ($root): string {
            $path = trim($rawPath) !== '' ? trim($rawPath) : $fallbackRelative;
            if ($path === ':memory:') {
                return ':memory:';
            }
            if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
                return $path;
            }
            return $root . DIRECTORY_SEPARATOR . ltrim($path, '/\\');
        };

        $rawAdmins = $get('ADMIN_TELEGRAM_IDS', '');
        $adminIds = $rawAdmins !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $rawAdmins)), static fn(int $id): bool => $id > 0))
            : [];

        $defaultLang = strtolower($get('DEFAULT_LANGUAGE', 'en'));
        if (!in_array($defaultLang, ['en', 'ar', 'ru', 'zh'], true)) {
            $defaultLang = 'en';
        }

        return new self([
            'app' => [
                'name' => $get('APP_NAME', 'Telegram Group & Account Manager Bot'),
                'version' => $get('APP_VERSION', '1.0.0'),
                'timezone' => $get('APP_TIMEZONE', 'UTC'),
                'debug' => filter_var($get('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN),
                'default_language' => $defaultLang,
                'encryption_key' => $get('APP_ENCRYPTION_KEY', ''),
                'max_accounts_per_user' => (int) $get('MAX_ACCOUNTS_PER_USER', '5'),
                'session_check_interval_seconds' => (int) $get('SESSION_CHECK_INTERVAL', '3600'),
                'auth_flow_ttl_seconds' => (int) $get('AUTH_FLOW_TTL', '600'),
            ],
            'telegram' => [
                'api_id' => $get('TELEGRAM_API_ID', 'YOUR_API_ID'),
                'api_hash' => $get('TELEGRAM_API_HASH', 'YOUR_API_HASH'),
                'bot_token' => $get('TELEGRAM_BOT_TOKEN', 'YOUR_BOT_TOKEN'),
                'webhook_secret' => $get('TELEGRAM_WEBHOOK_SECRET', ''),
                'api_base_url' => 'https://api.telegram.org',
                'request_timeout_seconds' => (int) $get('REQUEST_TIMEOUT', '20'),
            ],
            'admins' => $adminIds,
            'database' => [
                'driver' => strtolower($get('DB_DRIVER', 'sqlite')),
                'sqlite_path' => $resolvePath($get('DB_SQLITE_PATH', ''), 'storage/database/bot.sqlite'),
                'mysql' => [
                    'host' => $get('DB_HOST', '127.0.0.1'),
                    'port' => (int) $get('DB_PORT', '3306'),
                    'database' => $get('DB_NAME', 'telegram_manager_bot'),
                    'username' => $get('DB_USER', ''),
                    'password' => $get('DB_PASS', ''),
                    'charset' => $get('DB_CHARSET', 'utf8mb4'),
                ],
            ],
            'storage' => [
                'base_path' => $resolvePath($get('STORAGE_BASE_PATH', ''), 'storage'),
                'database_path' => $resolvePath($get('STORAGE_DATABASE_PATH', ''), 'storage/database'),
                'sessions_path' => $resolvePath($get('STORAGE_SESSIONS_PATH', ''), 'storage/sessions'),
                'logs_path' => $resolvePath($get('STORAGE_LOGS_PATH', ''), 'storage/logs'),
                'exports_path' => $resolvePath($get('STORAGE_EXPORTS_PATH', ''), 'storage/exports'),
            ],
        ]);
    }

    public function getAppName(): string
    {
        return (string) ($this->data['app']['name'] ?? 'Telegram Group & Account Manager Bot');
    }

    public function getAppVersion(): string
    {
        return (string) ($this->data['app']['version'] ?? '1.0.0');
    }

    public function getTimezone(): string
    {
        return (string) ($this->data['app']['timezone'] ?? 'UTC');
    }

    public function getDefaultLanguage(): string
    {
        $lang = strtolower((string) ($this->data['app']['default_language'] ?? 'en'));
        return in_array($lang, ['en', 'ar', 'ru', 'zh'], true) ? $lang : 'en';
    }

    public function getEncryptionKey(): string
    {
        return (string) ($this->data['app']['encryption_key'] ?? '');
    }

    public function getMaxAccountsPerUser(): int
    {
        return max(1, (int) ($this->data['app']['max_accounts_per_user'] ?? 5));
    }

    public function getSessionCheckInterval(): int
    {
        return max(60, (int) ($this->data['app']['session_check_interval_seconds'] ?? 3600));
    }

    public function getAuthFlowTtl(): int
    {
        return max(60, (int) ($this->data['app']['auth_flow_ttl_seconds'] ?? 600));
    }

    public function getTelegramApiId(): string
    {
        return (string) ($this->data['telegram']['api_id'] ?? '');
    }

    public function getTelegramApiHash(): string
    {
        return (string) ($this->data['telegram']['api_hash'] ?? '');
    }

    public function getBotToken(): string
    {
        return (string) ($this->data['telegram']['bot_token'] ?? '');
    }

    public function getWebhookSecret(): string
    {
        return (string) ($this->data['telegram']['webhook_secret'] ?? '');
    }

    public function getApiBaseUrl(): string
    {
        return rtrim((string) ($this->data['telegram']['api_base_url'] ?? 'https://api.telegram.org'), '/');
    }

    public function getRequestTimeout(): int
    {
        return max(5, (int) ($this->data['telegram']['request_timeout_seconds'] ?? 20));
    }

    public function hasMtprotoCredentials(): bool
    {
        $apiId = trim($this->getTelegramApiId());
        $apiHash = trim($this->getTelegramApiHash());

        return ctype_digit($apiId)
            && (int) $apiId > 0
            && $apiHash !== ''
            && $apiHash !== 'YOUR_API_HASH';
    }

    public function hasBotToken(): bool
    {
        $token = trim($this->getBotToken());
        return $token !== '' && $token !== 'YOUR_BOT_TOKEN' && str_contains($token, ':');
    }

    /**
     * @return int[]
     */
    public function getAdminIds(): array
    {
        $raw = $this->data['admins'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[] = $intId;
            }
        }

        return array_values(array_unique($ids));
    }

    public function isAdmin(int $telegramUserId): bool
    {
        return $telegramUserId > 0 && in_array($telegramUserId, $this->getAdminIds(), true);
    }

    public function getDatabaseDriver(): string
    {
        return strtolower((string) ($this->data['database']['driver'] ?? 'sqlite'));
    }

    public function getSqlitePath(): string
    {
        return (string) ($this->data['database']['sqlite_path'] ?? '');
    }

    public function getMysqlConfig(): array
    {
        $mysql = $this->data['database']['mysql'] ?? [];
        return is_array($mysql) ? $mysql : [];
    }

    public function getStoragePath(string $key): string
    {
        return rtrim((string) ($this->data['storage'][$key] ?? ''), '/\\');
    }
}
