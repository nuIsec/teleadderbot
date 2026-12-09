<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ChannelRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array[]
     */
    public function listActive(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM mandatory_channels WHERE is_active = 1 ORDER BY id ASC'
        );
        return $stmt->fetchAll();
    }

    /**
     * @return array[]
     */
    public function listAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM mandatory_channels ORDER BY id ASC');
        return $stmt->fetchAll();
    }

    public function add(string $identifier, string $title, ?string $inviteLink, int $adminId): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $existing = $this->findByIdentifier($identifier);
        if ($existing !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE mandatory_channels
                 SET channel_title = :title, invite_link = :link, is_active = 1
                 WHERE id = :id'
            );
            $stmt->execute([
                ':title' => $title,
                ':link' => $inviteLink,
                ':id' => (int) $existing['id'],
            ]);
            return $this->findById((int) $existing['id']) ?? [];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO mandatory_channels (channel_identifier, channel_title, invite_link, is_active, added_by_admin_id, created_at)
             VALUES (:ident, :title, :link, 1, :admin_id, :created_at)'
        );
        $stmt->execute([
            ':ident' => $identifier,
            ':title' => $title,
            ':link' => $inviteLink,
            ':admin_id' => $adminId,
            ':created_at' => $now,
        ]);

        return $this->findById((int) $this->pdo->lastInsertId()) ?? [];
    }

    public function removeById(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM mandatory_channels WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mandatory_channels WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function findByIdentifier(string $identifier): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mandatory_channels WHERE channel_identifier = :ident LIMIT 1');
        $stmt->execute([':ident' => $identifier]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function recordSubscriptionCheck(int $userTelegramId, bool $allSubscribed): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM subscription_checks WHERE user_telegram_id = :uid');
        $stmt->execute([':uid' => $userTelegramId]);

        if ((int) $stmt->fetchColumn() > 0) {
            $upd = $this->pdo->prepare(
                'UPDATE subscription_checks SET all_subscribed = :sub, checked_at = :checked WHERE user_telegram_id = :uid'
            );
            $upd->execute([
                ':sub' => $allSubscribed ? 1 : 0,
                ':checked' => $now,
                ':uid' => $userTelegramId,
            ]);
            return;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO subscription_checks (user_telegram_id, all_subscribed, checked_at)
             VALUES (:uid, :sub, :checked)'
        );
        $ins->execute([
            ':uid' => $userTelegramId,
            ':sub' => $allSubscribed ? 1 : 0,
            ':checked' => $now,
        ]);
    }

    public function getLastSubscriptionCheck(int $userTelegramId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM subscription_checks WHERE user_telegram_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userTelegramId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }
}
