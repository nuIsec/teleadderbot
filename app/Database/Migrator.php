<?php
declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Initializes and migrates database tables idempotently.
 */
final class Migrator
{
    private PDO $pdo;
    private string $driver;
    private string $schemaDir;

    public function __construct(PDO $pdo, string $driver, string $schemaDir)
    {
        $this->pdo = $pdo;
        $this->driver = strtolower($driver);
        $this->schemaDir = rtrim($schemaDir, '/\\');
    }

    public function migrate(): void
    {
        $schemaFile = $this->driver === 'mysql'
            ? $this->schemaDir . '/schema.mysql.sql'
            : $this->schemaDir . '/schema.sql';

        if (!is_file($schemaFile)) {
            throw new \RuntimeException('Database schema file could not be located.');
        }

        $sql = file_get_contents($schemaFile);
        if ($sql === false) {
            throw new \RuntimeException('Failed to read database schema.');
        }

        $statements = $this->splitSqlStatements($sql);
        foreach ($statements as $statement) {
            if ($statement !== '') {
                $this->pdo->exec($statement);
            }
        }

        $this->ensureUserLanguageColumn();
        $this->seedDefaultSettings();
    }

    private function ensureUserLanguageColumn(): void
    {
        if ($this->driver === 'sqlite') {
            $cols = $this->pdo->query('PRAGMA table_info(users)')->fetchAll();
            foreach ($cols as $col) {
                if (($col['name'] ?? '') === 'language') {
                    return;
                }
            }
            $this->pdo->exec("ALTER TABLE users ADD COLUMN language TEXT NOT NULL DEFAULT 'en'");
            return;
        }

        $stmt = $this->pdo->query("SHOW COLUMNS FROM users LIKE 'language'");
        if ($stmt && $stmt->fetch() === false) {
            $this->pdo->exec("ALTER TABLE users ADD COLUMN language VARCHAR(8) NOT NULL DEFAULT 'en' AFTER role");
        }
    }

    private function seedDefaultSettings(): void
    {
        $defaults = [
            'maintenance_mode' => '0',
            'allow_registrations' => '1',
            'notify_admin_on_connect' => '1',
            'max_accounts_per_user' => '5',
            'welcome_note' => 'Authorized Telegram Account & Group Management Bot.',
        ];

        $now = gmdate('Y-m-d H:i:s');
        $checkStmt = $this->pdo->prepare('SELECT COUNT(*) FROM bot_settings WHERE setting_key = :key');
        $insertStmt = $this->pdo->prepare(
            'INSERT INTO bot_settings (setting_key, setting_value, updated_by_admin_id, updated_at)
             VALUES (:key, :val, NULL, :updated_at)'
        );

        foreach ($defaults as $key => $value) {
            $checkStmt->execute([':key' => $key]);
            if ((int) $checkStmt->fetchColumn() === 0) {
                $insertStmt->execute([
                    ':key' => $key,
                    ':val' => $value,
                    ':updated_at' => $now,
                ]);
            }
        }
    }

    /**
     * @return string[]
     */
    private function splitSqlStatements(string $sql): array
    {
        // Remove full-line SQL comments
        $lines = preg_split('/\R/', $sql) ?: [];
        $cleaned = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            $cleaned[] = $line;
        }

        $normalized = implode("\n", $cleaned);
        $parts = explode(';', $normalized);
        $statements = [];
        foreach ($parts as $part) {
            $stmt = trim($part);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
        }

        return $statements;
    }
}
