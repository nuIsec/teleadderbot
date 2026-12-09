<?php
declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use PDO;

/**
 * Manages PDO database connections with prepared-statement enforcement.
 */
final class Connection
{
    public static function create(Config $config): PDO
    {
        $driver = $config->getDatabaseDriver();
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if ($driver === 'mysql') {
            $mysql = $config->getMysqlConfig();
            $host = (string) ($mysql['host'] ?? '127.0.0.1');
            $port = (int) ($mysql['port'] ?? 3306);
            $dbName = (string) ($mysql['database'] ?? '');
            $charset = (string) ($mysql['charset'] ?? 'utf8mb4');
            $user = (string) ($mysql['username'] ?? '');
            $pass = (string) ($mysql['password'] ?? '');

            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbName, $charset);
            return new PDO($dsn, $user, $pass, $options);
        }

        if ($driver === 'sqlite') {
            $path = $config->getSqlitePath();
            if ($path !== ':memory:') {
                $dir = dirname($path);
                if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                    throw new \RuntimeException('Failed to initialize database storage directory.');
                }
            }

            $pdo = new PDO('sqlite:' . $path, null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            if ($path !== ':memory:') {
                $pdo->exec('PRAGMA journal_mode = WAL;');
            }
            return $pdo;
        }

        throw new \RuntimeException('Unsupported database driver configured.');
    }
}
