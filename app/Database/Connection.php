<?php
declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use PDO;

/**
 * Manages MySQL PDO database connections with prepared-statement enforcement.
 */
final class Connection
{
    public static function create(Config $config): PDO
    {
        $driver = $config->getDatabaseDriver();
        if ($driver !== 'mysql') {
            throw new \RuntimeException('Unsupported database driver configured. Only MySQL is supported.');
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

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
}
