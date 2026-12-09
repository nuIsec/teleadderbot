<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class SettingsRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function get(string $key, string $default = ''): string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM bot_settings WHERE setting_key = :key LIMIT 1');
        $stmt->execute([':key' => $key]);
        $val = $stmt->fetchColumn();
        return $val === false ? $default : (string) $val;
    }

    public function set(string $key, string $value, ?int $adminId = null): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM bot_settings WHERE setting_key = :key');
        $stmt->execute([':key' => $key]);

        if ((int) $stmt->fetchColumn() > 0) {
            $upd = $this->pdo->prepare(
                'UPDATE bot_settings SET setting_value = :val, updated_by_admin_id = :aid, updated_at = :updated WHERE setting_key = :key'
            );
            $upd->execute([
                ':val' => $value,
                ':aid' => $adminId,
                ':updated' => $now,
                ':key' => $key,
            ]);
            return;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO bot_settings (setting_key, setting_value, updated_by_admin_id, updated_at)
             VALUES (:key, :val, :aid, :updated)'
        );
        $ins->execute([
            ':key' => $key,
            ':val' => $value,
            ':aid' => $adminId,
            ':updated' => $now,
        ]);
    }

    public function getAll(): array
    {
        $stmt = $this->pdo->query('SELECT setting_key, setting_value FROM bot_settings ORDER BY setting_key ASC');
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['setting_key']] = (string) $row['setting_value'];
        }
        return $out;
    }

    public function recordAnnouncement(
        string $title,
        string $message,
        string $audience,
        int $sentCount,
        int $failedCount,
        int $adminId
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO announcements (title, message, target_audience, sent_count, failed_count, created_by_admin_id, created_at)
             VALUES (:title, :msg, :aud, :sent, :failed, :aid, :created)'
        );
        $stmt->execute([
            ':title' => $title,
            ':msg' => $message,
            ':aud' => $audience,
            ':sent' => $sentCount,
            ':failed' => $failedCount,
            ':aid' => $adminId,
            ':created' => gmdate('Y-m-d H:i:s'),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array[]
     */
    public function listRecentAnnouncements(int $limit = 10): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM announcements ORDER BY id DESC LIMIT :limit');
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
