<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Security\CryptoService;
use PDO;

final class UserRepository
{
    private PDO $pdo;
    private CryptoService $crypto;

    public function __construct(PDO $pdo, CryptoService $crypto)
    {
        $this->pdo = $pdo;
        $this->crypto = $crypto;
    }

    public function upsertFromTelegram(
        int $telegramId,
        ?string $username,
        ?string $firstName,
        ?string $lastName,
        string $role = 'user',
        string $defaultLanguage = 'en'
    ): array {
        $now = gmdate('Y-m-d H:i:s');
        $existing = $this->findByTelegramId($telegramId);

        if ($existing === null) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO users (telegram_id, username, first_name, last_name, role, language, is_blocked, last_active_at, created_at, updated_at)
                 VALUES (:tid, :username, :first_name, :last_name, :role, :language, 0, :last_active, :created_at, :updated_at)'
            );
            $stmt->execute([
                ':tid' => $telegramId,
                ':username' => $username,
                ':first_name' => $firstName,
                ':last_name' => $lastName,
                ':role' => $role,
                ':language' => $defaultLanguage,
                ':last_active' => $now,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE users
                 SET username = :username,
                     first_name = :first_name,
                     last_name = :last_name,
                     role = :role,
                     last_active_at = :last_active,
                     updated_at = :updated_at
                 WHERE telegram_id = :tid'
            );
            $stmt->execute([
                ':tid' => $telegramId,
                ':username' => $username,
                ':first_name' => $firstName,
                ':last_name' => $lastName,
                ':role' => $role,
                ':last_active' => $now,
                ':updated_at' => $now,
            ]);
        }

        return $this->findByTelegramId($telegramId) ?? [];
    }

    public function setLanguage(int $telegramId, string $language): array
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users SET language = :lang, updated_at = :updated WHERE telegram_id = :tid'
        );
        $stmt->execute([
            ':lang' => $language,
            ':updated' => gmdate('Y-m-d H:i:s'),
            ':tid' => $telegramId,
        ]);

        return $this->findByTelegramId($telegramId) ?? [];
    }

    public function findByTelegramId(int $telegramId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE telegram_id = :tid LIMIT 1');
        $stmt->execute([':tid' => $telegramId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function setConversationState(int $telegramId, ?string $state, ?array $payload = null): void
    {
        $encPayload = null;
        if ($payload !== null) {
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            $encPayload = $this->crypto->encrypt($json);
        }

        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE users
             SET conversation_state = :state,
                 state_payload_enc = :payload,
                 state_updated_at = :state_updated,
                 updated_at = :updated
             WHERE telegram_id = :tid'
        );
        $stmt->execute([
            ':state' => $state,
            ':payload' => $encPayload,
            ':state_updated' => $state !== null ? $now : null,
            ':updated' => $now,
            ':tid' => $telegramId,
        ]);
    }

    public function clearConversationState(int $telegramId): void
    {
        $this->setConversationState($telegramId, null, null);
    }

    public function getStatePayload(array $user, int $ttlSeconds = 600): ?array
    {
        $rawEnc = $user['state_payload_enc'] ?? null;
        if (!is_string($rawEnc) || $rawEnc === '') {
            return null;
        }

        $updatedAt = $user['state_updated_at'] ?? null;
        if (is_string($updatedAt) && $updatedAt !== '') {
            $ts = strtotime($updatedAt . ' UTC');
            if ($ts !== false && (time() - $ts) > $ttlSeconds) {
                return null;
            }
        }

        try {
            $json = $this->crypto->decrypt($rawEnc);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function setBlocked(int $telegramId, bool $blocked, ?string $reason = null): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE users SET is_blocked = :blocked, block_reason = :reason, updated_at = :updated WHERE telegram_id = :tid'
        );
        $stmt->execute([
            ':blocked' => $blocked ? 1 : 0,
            ':reason' => $blocked ? $reason : null,
            ':updated' => gmdate('Y-m-d H:i:s'),
            ':tid' => $telegramId,
        ]);

        if ($blocked) {
            $this->clearConversationState($telegramId);
        }

        return $stmt->rowCount() > 0;
    }

    public function countTotal(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public function countActive(int $days = 30): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * 86400));
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE is_blocked = 0 AND last_active_at >= :cutoff');
        $stmt->execute([':cutoff' => $cutoff]);
        return (int) $stmt->fetchColumn();
    }

    public function countBlocked(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users WHERE is_blocked = 1')->fetchColumn();
    }

    /**
     * @return array[]
     */
    public function listRecent(int $limit = 15, int $offset = 0): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT telegram_id, username, first_name, last_name, role, is_blocked, last_active_at, created_at
             FROM users
             ORDER BY last_active_at DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return int[]
     */
    public function listActiveBroadcastRecipientIds(): array
    {
        $stmt = $this->pdo->query('SELECT telegram_id FROM users WHERE is_blocked = 0');
        $rows = $stmt->fetchAll();
        return array_map(static fn(array $r): int => (int) $r['telegram_id'], $rows);
    }
}
