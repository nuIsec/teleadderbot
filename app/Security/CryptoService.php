<?php
declare(strict_types=1);

namespace App\Security;

/**
 * Handles AES-256-GCM authenticated encryption, blind HMAC indexing,
 * phone masking, opaque session references, and error sanitization.
 */
final class CryptoService
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    private string $encKey;
    private string $hmacKey;

    public function __construct(string $masterKey)
    {
        $secret = trim($masterKey);
        if ($secret === '' || $secret === 'CHANGE_THIS_32_BYTE_RANDOM_ENCRYPTION_KEY_HEX') {
            // Derive a stable process/host fallback only when unconfigured so development/tests work,
            // while production should always supply a dedicated APP_ENCRYPTION_KEY.
            $secret = hash('sha256', __DIR__ . '|' . php_uname('n'), true);
        }

        $this->encKey = hash_hkdf('sha256', $secret, 32, 'tg-manager-encryption');
        $this->hmacKey = hash_hkdf('sha256', $secret, 32, 'tg-manager-blind-index');
    }

    public function encrypt(string $plaintext): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->encKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_BYTES
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new \RuntimeException('Failed to encrypt sensitive payload.');
        }

        return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ciphertext);
    }

    public function decrypt(string $encoded): string
    {
        $parts = explode(':', $encoded, 4);
        if (count($parts) !== 4 || $parts[0] !== 'v1') {
            throw new \RuntimeException('Invalid encrypted payload format.');
        }

        $iv = base64_decode($parts[1], true);
        $tag = base64_decode($parts[2], true);
        $ciphertext = base64_decode($parts[3], true);

        if ($iv === false || $tag === false || $ciphertext === false) {
            throw new \RuntimeException('Corrupted encrypted payload.');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->encKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($plaintext === false) {
            throw new \RuntimeException('Unable to decrypt payload.');
        }

        return $plaintext;
    }

    public function blindHash(string $value): string
    {
        return hash_hmac('sha256', $value, $this->hmacKey);
    }

    public function generateSessionRef(): string
    {
        return 'sess_' . bin2hex(random_bytes(16));
    }

    public static function maskPhone(string $phone): string
    {
        $clean = preg_replace('/[^0-9+]/', '', $phone) ?? '';
        $len = strlen($clean);
        if ($len <= 6) {
            return str_repeat('*', max(4, $len));
        }

        $prefixLen = str_starts_with($clean, '+') ? 3 : 2;
        $suffixLen = 3;
        $maskedCount = max(3, $len - $prefixLen - $suffixLen);

        return substr($clean, 0, $prefixLen)
            . str_repeat('*', $maskedCount)
            . substr($clean, -$suffixLen);
    }

    /**
     * Strips server paths, tokens, and internal details from any error text
     * before logging or displaying to users.
     */
    public static function sanitizeError(string $message): string
    {
        // Redact Telegram bot tokens like 123456789:ABCdef...
        $sanitized = preg_replace('/\b\d{6,12}:[A-Za-z0-9_-]{20,}\b/', '[REDACTED_TOKEN]', $message) ?? $message;
        // Redact absolute Unix paths
        $sanitized = preg_replace('#(?:/[A-Za-z0-9._-]+){2,}#', '[INTERNAL_PATH]', $sanitized) ?? $sanitized;
        // Redact Windows paths
        $sanitized = preg_replace('#[A-Za-z]:\\\\[^\s]+#', '[INTERNAL_PATH]', $sanitized) ?? $sanitized;
        // Redact 32+ char hex strings (hashes / API hashes)
        $sanitized = preg_replace('/\b[a-f0-9]{32,}\b/i', '[REDACTED_SECRET]', $sanitized) ?? $sanitized;

        return trim($sanitized);
    }
}
