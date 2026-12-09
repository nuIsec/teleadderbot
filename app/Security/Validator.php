<?php
declare(strict_types=1);

namespace App\Security;

/**
 * Input validation and normalization utilities for Telegram Bot workflows.
 */
final class Validator
{
    public static function normalizePhone(string $raw): string
    {
        $trimmed = trim($raw);
        $stripped = preg_replace('/[\s\-\(\)]+/', '', $trimmed) ?? '';
        return $stripped;
    }

    public static function isValidPhone(string $phone): bool
    {
        return (bool) preg_match('/^\+[1-9]\d{7,14}$/', $phone);
    }

    public static function normalizeVerificationCode(string $raw): string
    {
        return preg_replace('/[\s\-]+/', '', trim($raw)) ?? '';
    }

    public static function isValidVerificationCode(string $code): bool
    {
        return (bool) preg_match('/^\d{4,8}$/', $code);
    }

    public static function isValidGroupRef(string $raw): bool
    {
        $val = trim($raw);
        if ($val === '' || mb_strlen($val) > 200) {
            return false;
        }

        // @username
        if (preg_match('/^@[A-Za-z][A-Za-z0-9_]{3,31}$/', $val)) {
            return true;
        }

        // Numeric group/channel ID
        if (preg_match('/^-?\d{5,20}$/', $val)) {
            return true;
        }

        // t.me public/invite link
        if (preg_match('#^(?:https?://)?t\.me/[A-Za-z0-9_+/]{3,64}$#i', $val)) {
            return true;
        }

        return false;
    }

    public static function isValidMemberRef(string $raw): bool
    {
        $val = trim($raw);
        if ($val === '' || mb_strlen($val) > 64) {
            return false;
        }

        if (preg_match('/^@?[A-Za-z][A-Za-z0-9_]{3,31}$/', $val)) {
            return true;
        }

        if (preg_match('/^\d{3,20}$/', $val)) {
            return true;
        }

        return false;
    }

    public static function isValidChannelIdentifier(string $raw): bool
    {
        $val = trim($raw);
        if (preg_match('/^@[A-Za-z][A-Za-z0-9_]{3,31}$/', $val)) {
            return true;
        }

        if (preg_match('/^-100\d{5,18}$/', $val)) {
            return true;
        }

        return false;
    }

    public static function isValidInviteLink(?string $link): bool
    {
        if ($link === null || trim($link) === '') {
            return true;
        }
        return (bool) preg_match('#^https://t\.me/[A-Za-z0-9_+/=-]{3,128}$#i', trim($link));
    }

    public static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
