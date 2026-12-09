<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class LogRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array[]
     */
    public function getRecentActivities(int $limit = 15): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_telegram_id, action, target_ref, status, details, created_at
             FROM activity_logs
             ORDER BY id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function createNotification(int $userTelegramId, ?int $accountId, string $type, string $message): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO account_notifications (user_telegram_id, account_id, type, message, is_read, created_at)
             VALUES (:uid, :acc_id, :type, :msg, 0, :created)'
        );
        $stmt->execute([
            ':uid' => $userTelegramId,
            ':acc_id' => $accountId,
            ':type' => $type,
            ':msg' => $message,
            ':created' => gmdate('Y-m-d H:i:s'),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array[]
     */
    public function listUserNotifications(int $userTelegramId, int $limit = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, account_id, type, message, is_read, created_at
             FROM account_notifications
             WHERE user_telegram_id = :uid
             ORDER BY id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':uid', $userTelegramId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function markUserNotificationsRead(int $userTelegramId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE account_notifications SET is_read = 1 WHERE user_telegram_id = :uid AND is_read = 0'
        );
        $stmt->execute([':uid' => $userTelegramId]);
    }

    public function countUnreadForUser(int $userTelegramId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM account_notifications WHERE user_telegram_id = :uid AND is_read = 0'
        );
        $stmt->execute([':uid' => $userTelegramId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array[]
     */
    public function listRecentConnectionNotificationsForAdmin(int $limit = 15): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT n.id, n.user_telegram_id, u.username, n.type, n.message, n.created_at
             FROM account_notifications n
             LEFT JOIN users u ON u.telegram_id = n.user_telegram_id
             WHERE n.type IN ("connected", "reauth_required", "disconnected")
             ORDER BY n.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
