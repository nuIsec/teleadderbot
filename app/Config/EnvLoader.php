<?php
declare(strict_types=1);

namespace App\Config;

/**
 * Lightweight, dependency-free .env file parser.
 */
final class EnvLoader
{
    /**
     * Parses a .env file into key => value pairs without leaking values.
     *
     * @return array<string, string>
     */
    public static function parseFile(string $envPath): array
    {
        if (!is_file($envPath) || !is_readable($envPath)) {
            return [];
        }

        $lines = file($envPath, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }

        $vars = [];
        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $eqPos));
            $val = trim(substr($line, $eqPos + 1));

            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }

            $vars[$key] = self::unquoteValue($val);
        }

        return $vars;
    }

    /**
     * Loads variables from .env and merges with real process environment variables
     * (process environment takes precedence when already defined).
     *
     * @return array<string, string>
     */
    public static function load(string $envPath): array
    {
        $fileVars = self::parseFile($envPath);
        foreach ($fileVars as $key => $value) {
            $existing = getenv($key);
            if ($existing !== false && $existing !== '') {
                $fileVars[$key] = $existing;
            }
        }
        return $fileVars;
    }

    private static function unquoteValue(string $val): string
    {
        $len = strlen($val);
        if ($len >= 2) {
            $first = $val[0];
            $last = $val[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $inner = substr($val, 1, -1);
                if ($first === '"') {
                    $inner = str_replace(['\\n', '\\r', '\\t', '\\"'], ["\n", "\r", "\t", '"'], $inner);
                }
                return $inner;
            }
        }

        // Strip inline comments on unquoted values (e.g., FOO=bar # comment)
        $hashPos = strpos($val, ' #');
        if ($hashPos !== false) {
            $val = trim(substr($val, 0, $hashPos));
        }

        return $val;
    }
}
