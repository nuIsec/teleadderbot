<?php
declare(strict_types=1);

namespace App\Logging;

use App\Security\CryptoService;
use PDO;

/**
 * Dual file + database application logger that strips sensitive secrets and paths.
 */
final class Logger
{
    private PDO $pdo;
    private string $logsDir;

    public function __construct(PDO $pdo, string $logsDir)
    {
        $this->pdo = $pdo;
        $this->logsDir = rtrim($logsDir, '/\\');
    }

    public function logActivity(
        ?int $userTelegramId,
        string $action,
        ?string $targetRef = null,
        string $status = 'info',
        ?string $details = null
    ): void {
        $safeDetails = $details !== null ? CryptoService::sanitizeError($details) : null;
        $safeTarget = $targetRef !== null ? CryptoService::sanitizeError($targetRef) : null;
        $now = gmdate('Y-m-d H:i:s');

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO activity_logs (user_telegram_id, action, target_ref, status, details, created_at)
                 VALUES (:uid, :action, :target, :status, :details, :created_at)'
            );
            $stmt->execute([
                ':uid' => $userTelegramId,
                ':action' => $action,
                ':target' => $safeTarget,
                ':status' => $status,
                ':details' => $safeDetails,
                ':created_at' => $now,
            ]);
        } catch (\Throwable $e) {
            $this->writeToFile('error', 'Failed to persist activity log: ' . CryptoService::sanitizeError($e->getMessage()));
        }

        $line = sprintf(
            '[%s] [%s] user=%s action=%s target=%s details=%s',
            $now,
            strtoupper($status),
            $userTelegramId !== null ? (string) $userTelegramId : 'system',
            $action,
            $safeTarget ?? '-',
            $safeDetails ?? '-'
        );
        $this->writeToFile($status, $line);
    }

    public function writeToFile(string $level, string $message): void
    {
        if ($this->logsDir === '') {
            return;
        }

        if (!is_dir($this->logsDir)) {
            @mkdir($this->logsDir, 0750, true);
        }

        if (!is_dir($this->logsDir)) {
            return;
        }

        $file = $this->logsDir . '/app-' . gmdate('Y-m-d') . '.log';
        $safeMsg = CryptoService::sanitizeError($message);
        $entry = sprintf("[%s] [%s] %s\n", gmdate('Y-m-d H:i:s'), strtoupper($level), $safeMsg);
        @file_put_contents($file, $entry, FILE_APPEND | LOCK_EX);
    }
}
