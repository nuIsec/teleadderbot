<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\I18n\Translator;
use App\Repositories\LogRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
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
    private UserRepository $users;
    private Translator $translator;

    public function __construct(
        Config $config,
        BotApiInterface $botApi,
        LogRepository $logs,
        SettingsRepository $settings,
        UserRepository $users,
        Translator $translator
    ) {
        $this->config = $config;
        $this->botApi = $botApi;
        $this->logs = $logs;
        $this->settings = $settings;
        $this->users = $users;
        $this->translator = $translator;
    }

    public function notifyAccountConnected(
        int $userTelegramId,
        ?string $username,
        string $phoneMasked,
        int $accountId
    ): void {
        $timestamp = gmdate('Y-m-d H:i:s') . ' UTC';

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

        foreach ($this->config->getAdminIds() as $adminId) {
            $adminRow = $this->users->findByTelegramId($adminId);
            $adminLang = Translator::normalizeLanguage($adminRow['language'] ?? $this->config->getDefaultLanguage());
            $adminText = $this->translator->t($adminLang, 'notif_admin_connected', [
                'user_id' => $userTelegramId,
                'username' => $safeUsername,
                'phone' => Validator::escapeHtml($phoneMasked),
                'timestamp' => Validator::escapeHtml($timestamp),
            ]);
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

        $userRow = $this->users->findByTelegramId($userTelegramId);
        $userLang = Translator::normalizeLanguage($userRow['language'] ?? $this->config->getDefaultLanguage());
        $text = $this->translator->t($userLang, 'notif_reauth_msg', [
            'phone' => Validator::escapeHtml($phoneMasked),
            'reason' => Validator::escapeHtml($reason),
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
