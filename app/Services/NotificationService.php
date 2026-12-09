<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Repositories\LogRepository;
use App\Repositories\SettingsRepository;
use App\Security\Validator;
use App\Telegram\BotApiInterface;

/**
 * Handles administrator alerts and user-facing account status notifications.
 * Strictly prohibits sending verification codes, passwords, or private chat messages.
 */
final class NotificationService
{
    private Config $config;
    private BotApiInterface $botApi;
    private LogRepository $logs;
    private SettingsRepository $settings;

    public function __construct(
        Config $config,
        BotApiInterface $botApi,
        LogRepository $logs,
        SettingsRepository $settings
    ) {
        $this->config = $config;
        $this->botApi = $botApi;
        $this->logs = $logs;
        $this->settings = $settings;
    }

    public function notifyAccountConnected(
        int $userTelegramId,
        ?string $username,
        string $phoneMasked,
        int $accountId
    ): void {
        $timestamp = gmdate('Y-m-d H:i:s') . ' UTC';

        // Store user notification
        $this->logs->createNotification(
            $userTelegramId,
            $accountId,
            'connected',
            "Account {$phoneMasked} was successfully connected on {$timestamp}."
        );

        if ($this->settings->get('notify_admin_on_connect', '1') !== '1') {
            return;
        }

        $safeUsername = $username !== null && trim($username) !== ''
            ? '@' . Validator::escapeHtml(ltrim(trim($username), '@'))
            : 'N/A';

        $adminText = implode("\n", [
            '<b>New Telegram Account Connected</b>',
            '',
            '<b>User ID:</b> <code>' . $userTelegramId . '</code>',
            '<b>Username:</b> ' . $safeUsername,
            '<b>Phone:</b> <code>' . Validator::escapeHtml($phoneMasked) . '</code>',
            '<b>Status:</b> Successfully Connected',
            '<b>Timestamp:</b> <code>' . Validator::escapeHtml($timestamp) . '</code>',
        ]);

        foreach ($this->config->getAdminIds() as $adminId) {
            $this->botApi->sendMessage($adminId, $adminText);
        }
    }

    public function notifyUserReauthRequired(
        int $userTelegramId,
        int $accountId,
        string $phoneMasked,
        string $reason
    ): void {
        $msg = "Account {$phoneMasked} needs reauthentication ({$reason}). Open Manage Accounts to reconnect.";
        $this->logs->createNotification($userTelegramId, $accountId, 'reauth_required', $msg);

        $text = implode("\n", [
            '<b>Account Reauthentication Required</b>',
            '',
            '<b>Account:</b> <code>' . Validator::escapeHtml($phoneMasked) . '</code>',
            '<b>Reason:</b> ' . Validator::escapeHtml($reason),
            '',
            'Please open <b>Manage Accounts</b> to reconnect your Telegram account.',
        ]);

        $this->botApi->sendMessage($userTelegramId, $text);
    }

    public function notifyUserAccountRemoved(int $userTelegramId, string $phoneMasked): void
    {
        $this->logs->createNotification(
            $userTelegramId,
            null,
            'removed',
            "Account {$phoneMasked} was disconnected and removed."
        );
    }
}
