<?php
declare(strict_types=1);

namespace App\Config;

/**
 * Immutable configuration wrapper that safeguards sensitive credentials.
 */
final class Config
{
    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function fromFile(string $configPath): self
    {
        if (!is_file($configPath)) {
            throw new \RuntimeException('Application configuration file is missing.');
        }

        /** @var array $loaded */
        $loaded = require $configPath;
        if (!is_array($loaded)) {
            throw new \RuntimeException('Invalid application configuration format.');
        }

        return new self($loaded);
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
