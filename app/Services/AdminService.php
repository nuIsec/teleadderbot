<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Logging\Logger;
use App\Repositories\AccountRepository;
use App\Repositories\ChannelRepository;
use App\Repositories\LogRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Security\Validator;
use App\Telegram\BotApiInterface;
use PDO;

/**
 * Provides strictly authorized administrative services inside the Telegram Bot.
 */
final class AdminService
{
    private Config $config;
    private PDO $pdo;
    private UserRepository $users;
    private AccountRepository $accounts;
    private ChannelRepository $channels;
    private SettingsRepository $settings;
    private LogRepository $logs;
    private BotApiInterface $botApi;
    private Logger $logger;

    public function __construct(
        Config $config,
        PDO $pdo,
        UserRepository $users,
        AccountRepository $accounts,
        ChannelRepository $channels,
        SettingsRepository $settings,
        LogRepository $logs,
        BotApiInterface $botApi,
        Logger $logger
    ) {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->users = $users;
        $this->accounts = $accounts;
        $this->channels = $channels;
        $this->settings = $settings;
        $this->logs = $logs;
        $this->botApi = $botApi;
        $this->logger = $logger;
    }

    public function assertAdmin(int $userTelegramId): void
    {
        if (!$this->config->isAdmin($userTelegramId)) {
            $this->logger->logActivity($userTelegramId, 'unauthorized_admin_attempt', null, 'warning', 'Blocked non-admin access attempt.');
            throw new \RuntimeException('Unauthorized: administrator access required.');
        }
    }

    public function getStatistics(int $adminId): array
    {
        $this->assertAdmin($adminId);

        return [
            'total_users' => $this->users->countTotal(),
            'active_users_30d' => $this->users->countActive(30),
            'blocked_users' => $this->users->countBlocked(),
            'accounts' => $this->accounts->getStatusStatistics(),
            'mandatory_channels' => count($this->channels->listActive()),
        ];
    }

    public function getSystemHealth(int $adminId): array
    {
        $this->assertAdmin($adminId);

        $dbOk = false;
        try {
            $this->pdo->query('SELECT 1');
            $dbOk = true;
        } catch (\Throwable) {
            $dbOk = false;
        }

        // Report generic health status without revealing filesystem paths or secrets
        return [
            'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'database_driver' => strtoupper($this->config->getDatabaseDriver()),
            'database_connected' => $dbOk,
            'bot_token_configured' => $this->config->hasBotToken(),
            'mtproto_api_configured' => $this->config->hasMtprotoCredentials(),
            'madeline_installed' => class_exists('\danog\MadelineProto\API'),
            'extensions' => [
                'pdo' => extension_loaded('pdo'),
                'curl' => extension_loaded('curl'),
                'openssl' => extension_loaded('openssl'),
                'mbstring' => extension_loaded('mbstring'),
            ],
            'server_time_utc' => gmdate('Y-m-d H:i:s') . ' UTC',
        ];
    }

    public function listUsers(int $adminId, int $limit = 15): array
    {
        $this->assertAdmin($adminId);
        return $this->users->listRecent($limit);
    }

    public function listAccounts(int $adminId, int $limit = 15): array
    {
        $this->assertAdmin($adminId);
        return $this->accounts->listRecentForAdmin($limit);
    }

    public function listRecentActivities(int $adminId, int $limit = 15): array
    {
        $this->assertAdmin($adminId);
        return $this->logs->getRecentActivities($limit);
    }

    public function listConnectionNotices(int $adminId, int $limit = 15): array
    {
        $this->assertAdmin($adminId);
        return $this->logs->listRecentConnectionNotificationsForAdmin($limit);
    }

    public function blockUser(int $adminId, int $targetUserId, ?string $reason = null): array
    {
        $this->assertAdmin($adminId);
        if ($this->config->isAdmin($targetUserId)) {
            return ['ok' => false, 'message' => 'Administrators cannot be blocked.'];
        }
        $target = $this->users->findByTelegramId($targetUserId);
        if ($target === null) {
            return ['ok' => false, 'message' => 'User ID not found in database.'];
        }

        $this->users->setBlocked($targetUserId, true, $reason ?? 'Blocked by administrator');
        $this->logger->logActivity($adminId, 'admin_block_user', (string) $targetUserId, 'warning', $reason ?? 'User blocked.');
        return ['ok' => true, 'message' => "User <code>{$targetUserId}</code> has been blocked."];
    }

    public function unblockUser(int $adminId, int $targetUserId): array
    {
        $this->assertAdmin($adminId);
        $target = $this->users->findByTelegramId($targetUserId);
        if ($target === null) {
            return ['ok' => false, 'message' => 'User ID not found in database.'];
        }

        $this->users->setBlocked($targetUserId, false);
        $this->logger->logActivity($adminId, 'admin_unblock_user', (string) $targetUserId, 'info', 'User unblocked.');
        return ['ok' => true, 'message' => "User <code>{$targetUserId}</code> has been unblocked."];
    }

    public function addMandatoryChannel(int $adminId, string $identifier, string $title, ?string $inviteLink = null): array
    {
        $this->assertAdmin($adminId);
        $ident = trim($identifier);
        $cleanTitle = trim($title);
        $cleanLink = $inviteLink !== null && trim($inviteLink) !== '' ? trim($inviteLink) : null;

        if (!Validator::isValidChannelIdentifier($ident)) {
            return ['ok' => false, 'message' => 'Invalid channel identifier. Use @channelusername or -1001234567890.'];
        }
        if ($cleanTitle === '' || mb_strlen($cleanTitle) > 100) {
            return ['ok' => false, 'message' => 'Please provide a channel title (1-100 characters).'];
        }
        if (!Validator::isValidInviteLink($cleanLink)) {
            return ['ok' => false, 'message' => 'Invalid invite link. Must begin with https://t.me/.'];
        }

        if ($cleanLink === null && str_starts_with($ident, '@')) {
            $cleanLink = 'https://t.me/' . ltrim($ident, '@');
        }

        $channel = $this->channels->add($ident, $cleanTitle, $cleanLink, $adminId);
        $this->logger->logActivity($adminId, 'admin_add_channel', $ident, 'success', "Added channel {$cleanTitle}.");

        return ['ok' => true, 'channel' => $channel];
    }

    public function removeMandatoryChannel(int $adminId, int $channelId): bool
    {
        $this->assertAdmin($adminId);
        $existing = $this->channels->findById($channelId);
        $removed = $this->channels->removeById($channelId);
        if ($removed) {
            $this->logger->logActivity(
                $adminId,
                'admin_remove_channel',
                $existing['channel_identifier'] ?? (string) $channelId,
                'info',
                'Removed mandatory subscription channel.'
            );
        }
        return $removed;
    }

    public function listMandatoryChannels(int $adminId): array
    {
        $this->assertAdmin($adminId);
        return $this->channels->listAll();
    }

    public function getSettings(int $adminId): array
    {
        $this->assertAdmin($adminId);
        return $this->settings->getAll();
    }

    public function toggleSetting(int $adminId, string $key): string
    {
        $this->assertAdmin($adminId);
        $allowed = ['maintenance_mode', 'allow_registrations', 'notify_admin_on_connect'];
        if (!in_array($key, $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported setting key.');
        }

        $current = $this->settings->get($key, '0');
        $next = $current === '1' ? '0' : '1';
        $this->settings->set($key, $next, $adminId);
        $this->logger->logActivity($adminId, 'admin_toggle_setting', $key, 'info', "Changed to {$next}");

        return $next;
    }

    public function setMaxAccountsPerUser(int $adminId, int $limit): array
    {
        $this->assertAdmin($adminId);
        if ($limit < 1 || $limit > 50) {
            return ['ok' => false, 'message' => 'Limit must be between 1 and 50.'];
        }
        $this->settings->set('max_accounts_per_user', (string) $limit, $adminId);
        $this->logger->logActivity($adminId, 'admin_set_max_accounts', (string) $limit, 'info', 'Updated max accounts per user.');
        return ['ok' => true, 'message' => "Max accounts per user updated to <b>{$limit}</b>."];
    }

    public function broadcastAnnouncement(int $adminId, string $title, string $body): array
    {
        $this->assertAdmin($adminId);
        $cleanTitle = trim($title);
        $cleanBody = trim($body);
        if ($cleanTitle === '' || $cleanBody === '') {
            return ['ok' => false, 'message' => 'Announcement title and message cannot be empty.'];
        }

        $recipients = $this->users->listActiveBroadcastRecipientIds();
        $sent = 0;
        $failed = 0;

        $text = "<b>" . Validator::escapeHtml($cleanTitle) . "</b>\n\n" . Validator::escapeHtml($cleanBody);

        foreach ($recipients as $recipientId) {
            $resp = $this->botApi->sendMessage($recipientId, $text);
            if (!empty($resp['ok'])) {
                $sent++;
            } else {
                $failed++;
            }
        }

        $this->settings->recordAnnouncement($cleanTitle, $cleanBody, 'active', $sent, $failed, $adminId);
        $this->logger->logActivity($adminId, 'admin_announcement_sent', null, 'success', "Sent: {$sent}, Failed: {$failed}");

        return [
            'ok' => true,
            'sent' => $sent,
            'failed' => $failed,
        ];
    }
}
