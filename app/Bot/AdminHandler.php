<?php
declare(strict_types=1);

namespace App\Bot;

use App\Config\Config;
use App\Repositories\UserRepository;
use App\Security\Validator;
use App\Services\AdminService;
use App\Telegram\BotApiInterface;
use App\Telegram\KeyboardBuilder;

/**
 * Handles all administrator commands, inline dashboard screens, and admin input states.
 * Strictly enforces administrator authorization on every action.
 */
final class AdminHandler
{
    private Config $config;
    private BotApiInterface $botApi;
    private UserRepository $users;
    private AdminService $adminService;

    public function __construct(
        Config $config,
        BotApiInterface $botApi,
        UserRepository $users,
        AdminService $adminService
    ) {
        $this->config = $config;
        $this->botApi = $botApi;
        $this->users = $users;
        $this->adminService = $adminService;
    }

    public function handleAdminCommand(array $user, int $chatId): void
    {
        $userId = (int) $user['telegram_id'];
        try {
            $this->adminService->assertAdmin($userId);
        } catch (\Throwable) {
            $this->botApi->sendMessage($chatId, 'Access denied. Administrator privileges are required.');
            return;
        }

        $this->users->clearConversationState($userId);
        $this->showDashboard($userId, $chatId);
    }

    public function handleCallback(array $user, int $chatId, int $messageId, string $callbackId, string $data): void
    {
        $userId = (int) $user['telegram_id'];
        try {
            $this->adminService->assertAdmin($userId);
        } catch (\Throwable) {
            $this->botApi->answerCallbackQuery($callbackId, 'Unauthorized: admin access required.', true);
            return;
        }

        if ($data === 'admin:home') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showDashboard($userId, $chatId, $messageId);
            return;
        }

        if ($data === 'admin:stats') {
            $this->botApi->answerCallbackQuery($callbackId);
            $stats = $this->adminService->getStatistics($userId);
            $acc = $stats['accounts'];
            $text = implode("\n", [
                '<b>Application Statistics</b>',
                '',
                '<b>Total Users:</b> ' . $stats['total_users'],
                '<b>Active Users (30d):</b> ' . $stats['active_users_30d'],
                '<b>Blocked Users:</b> ' . $stats['blocked_users'],
                '<b>Mandatory Channels:</b> ' . $stats['mandatory_channels'],
                '',
                '<b>Connected Accounts:</b>',
                '• Total: ' . $acc['total'],
                '• Authorized: ' . $acc['authorized'],
                '• Reauth Required: ' . $acc['reauth_required'],
                '• Disconnected: ' . $acc['disconnected'],
                '• Errors: ' . $acc['error'],
            ]);
            $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::backToAdmin());
            return;
        }

        if ($data === 'admin:health') {
            $this->botApi->answerCallbackQuery($callbackId);
            $h = $this->adminService->getSystemHealth($userId);
            $ext = $h['extensions'];
            $text = implode("\n", [
                '<b>System Health</b>',
                '',
                '<b>PHP Version:</b> ' . Validator::escapeHtml($h['php_version']),
                '<b>Database Driver:</b> ' . Validator::escapeHtml($h['database_driver']),
                '<b>Database Status:</b> ' . ($h['database_connected'] ? 'Healthy' : 'Unavailable'),
                '<b>Bot Token Configured:</b> ' . ($h['bot_token_configured'] ? 'Yes' : 'No'),
                '<b>MTProto API Configured:</b> ' . ($h['mtproto_api_configured'] ? 'Yes' : 'No'),
                '<b>MadelineProto Loaded:</b> ' . ($h['madeline_installed'] ? 'Yes' : 'Not Installed'),
                '<b>Extensions:</b> PDO=' . ($ext['pdo'] ? 'OK' : 'Missing')
                    . ', cURL=' . ($ext['curl'] ? 'OK' : 'Missing')
                    . ', OpenSSL=' . ($ext['openssl'] ? 'OK' : 'Missing')
                    . ', mbstring=' . ($ext['mbstring'] ? 'OK' : 'Missing'),
                '<b>Time:</b> <code>' . Validator::escapeHtml($h['server_time_utc']) . '</code>',
            ]);
            $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::backToAdmin());
            return;
        }

        if ($data === 'admin:users') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listUsers($userId, 15);
            $lines = ['<b>Registered Users (Latest 15)</b>', ''];
            foreach ($rows as $r) {
                $uname = !empty($r['username']) ? '@' . Validator::escapeHtml((string) $r['username']) : 'no username';
                $status = !empty($r['is_blocked']) ? 'BLOCKED' : 'Active';
                $lines[] = sprintf(
                    '• <code>%d</code> (%s) — %s',
                    (int) $r['telegram_id'],
                    $uname,
                    $status
                );
            }
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin());
            return;
        }

        if ($data === 'admin:user_block_menu') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                '<b>User Moderation</b>\nChoose whether to block or unblock a user by Telegram ID:',
                KeyboardBuilder::adminBlockMenu()
            );
            return;
        }

        if ($data === 'admin:block_user') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_block_id', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                'Enter the numeric <b>Telegram User ID</b> to block (optionally followed by a space and reason):',
                KeyboardBuilder::cancelFlow('admin:home')
            );
            return;
        }

        if ($data === 'admin:unblock_user') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_unblock_id', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                'Enter the numeric <b>Telegram User ID</b> to unblock:',
                KeyboardBuilder::cancelFlow('admin:home')
            );
            return;
        }

        if ($data === 'admin:accounts') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listAccounts($userId, 15);
            $lines = ['<b>Connected Telegram Accounts (Latest 15)</b>', ''];
            if ($rows === []) {
                $lines[] = 'No Telegram accounts connected yet.';
            } else {
                foreach ($rows as $r) {
                    $owner = !empty($r['owner_username']) ? '@' . Validator::escapeHtml((string) $r['owner_username']) : (string) $r['user_telegram_id'];
                    $lines[] = sprintf(
                        '• <code>%s</code> | Owner: %s | Status: <b>%s</b>',
                        Validator::escapeHtml((string) $r['phone_masked']),
                        $owner,
                        Validator::escapeHtml((string) $r['status'])
                    );
                }
            }
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin());
            return;
        }

        if ($data === 'admin:conn_notices') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listConnectionNotices($userId, 15);
            $lines = ['<b>Account Connection Notifications</b>', ''];
            if ($rows === []) {
                $lines[] = 'No account connection notifications recorded yet.';
            } else {
                foreach ($rows as $r) {
                    $lines[] = sprintf(
                        '• <code>%s</code> [User <code>%d</code>]: %s',
                        Validator::escapeHtml((string) $r['created_at']),
                        (int) $r['user_telegram_id'],
                        Validator::escapeHtml((string) $r['message'])
                    );
                }
            }
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin());
            return;
        }

        if ($data === 'admin:activities') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listRecentActivities($userId, 15);
            $lines = ['<b>Recent Application Activities</b>', ''];
            if ($rows === []) {
                $lines[] = 'No activity logs recorded yet.';
            } else {
                foreach ($rows as $r) {
                    $uid = $r['user_telegram_id'] !== null ? (string) $r['user_telegram_id'] : 'system';
                    $lines[] = sprintf(
                        '• <code>%s</code> [%s] <b>%s</b> %s',
                        Validator::escapeHtml((string) $r['created_at']),
                        Validator::escapeHtml($uid),
                        Validator::escapeHtml((string) $r['action']),
                        Validator::escapeHtml((string) ($r['details'] ?? ''))
                    );
                }
            }
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin());
            return;
        }

        if ($data === 'admin:channels') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showChannelsMenu($userId, $chatId, $messageId);
            return;
        }

        if ($data === 'admin:ch_add') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_channel', []);
            $text = implode("\n", [
                '<b>Add Mandatory Subscription Channel</b>',
                '',
                'Send the channel details separated by <code>|</code>:',
                '<code>@channelusername | Channel Title</code>',
                'or for private channels:',
                '<code>-1001234567890 | Private Channel | https://t.me/+InviteCode</code>',
                '',
                '<i>Make sure the bot is an administrator in the target channel so it can verify member subscriptions.</i>',
            ]);
            $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::cancelFlow('admin:channels'));
            return;
        }

        if (preg_match('/^admin:ch_remove:(\d+)$/', $data, $m)) {
            $removed = $this->adminService->removeMandatoryChannel($userId, (int) $m[1]);
            $this->botApi->answerCallbackQuery($callbackId, $removed ? 'Channel removed.' : 'Channel not found.');
            $this->showChannelsMenu($userId, $chatId, $messageId);
            return;
        }

        if ($data === 'admin:settings') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showSettingsMenu($userId, $chatId, $messageId);
            return;
        }

        if (preg_match('/^admin:toggle:(maintenance_mode|allow_registrations|notify_admin_on_connect)$/', $data, $m)) {
            $this->adminService->toggleSetting($userId, $m[1]);
            $this->botApi->answerCallbackQuery($callbackId, 'Setting updated.');
            $this->showSettingsMenu($userId, $chatId, $messageId);
            return;
        }

        if ($data === 'admin:set_max_accounts') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_max_accounts', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                'Enter the new maximum number of connected Telegram accounts per user (1 to 50):',
                KeyboardBuilder::cancelFlow('admin:settings')
            );
            return;
        }

        if ($data === 'admin:announce') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_announcement', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                "<b>Broadcast Application Announcement</b>\n\nSend the announcement with the title on the first line and the message body on the following lines:",
                KeyboardBuilder::cancelFlow('admin:home')
            );
            return;
        }

        $this->botApi->answerCallbackQuery($callbackId, 'Unknown admin action.');
    }

    public function handleTextState(array $user, int $chatId, string $text): bool
    {
        $userId = (int) $user['telegram_id'];
        $state = (string) ($user['conversation_state'] ?? '');
        if (!str_starts_with($state, 'admin_')) {
            return false;
        }

        try {
            $this->adminService->assertAdmin($userId);
        } catch (\Throwable) {
            $this->users->clearConversationState($userId);
            $this->botApi->sendMessage($chatId, 'Access denied.');
            return true;
        }

        switch ($state) {
            case 'admin_awaiting_block_id':
                $parts = preg_split('/\s+/', trim($text), 2);
                $targetRaw = $parts[0] ?? '';
                if (!ctype_digit($targetRaw)) {
                    $this->botApi->sendMessage($chatId, 'Please enter a valid numeric Telegram User ID.', KeyboardBuilder::cancelFlow('admin:home'));
                    return true;
                }
                $reason = isset($parts[1]) && trim($parts[1]) !== '' ? trim($parts[1]) : null;
                $res = $this->adminService->blockUser($userId, (int) $targetRaw, $reason);
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage($chatId, (string) $res['message'], KeyboardBuilder::backToAdmin());
                return true;

            case 'admin_awaiting_unblock_id':
                $targetRaw = trim($text);
                if (!ctype_digit($targetRaw)) {
                    $this->botApi->sendMessage($chatId, 'Please enter a valid numeric Telegram User ID.', KeyboardBuilder::cancelFlow('admin:home'));
                    return true;
                }
                $res = $this->adminService->unblockUser($userId, (int) $targetRaw);
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage($chatId, (string) $res['message'], KeyboardBuilder::backToAdmin());
                return true;

            case 'admin_awaiting_channel':
                $parts = array_map('trim', explode('|', $text));
                if (count($parts) < 2) {
                    $this->botApi->sendMessage(
                        $chatId,
                        'Invalid format. Use: <code>@channelusername | Channel Title</code>',
                        KeyboardBuilder::cancelFlow('admin:channels')
                    );
                    return true;
                }
                $res = $this->adminService->addMandatoryChannel($userId, $parts[0], $parts[1], $parts[2] ?? null);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? 'Failed to add channel.')),
                        KeyboardBuilder::cancelFlow('admin:channels')
                    );
                    return true;
                }
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage($chatId, 'Mandatory channel added successfully.', KeyboardBuilder::backToAdmin());
                return true;

            case 'admin_awaiting_max_accounts':
                $raw = trim($text);
                if (!ctype_digit($raw)) {
                    $this->botApi->sendMessage($chatId, 'Please enter a number between 1 and 50.', KeyboardBuilder::cancelFlow('admin:settings'));
                    return true;
                }
                $res = $this->adminService->setMaxAccountsPerUser($userId, (int) $raw);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage($chatId, Validator::escapeHtml((string) $res['message']), KeyboardBuilder::cancelFlow('admin:settings'));
                    return true;
                }
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage($chatId, (string) $res['message'], KeyboardBuilder::backToAdmin());
                return true;

            case 'admin_awaiting_announcement':
                $lines = preg_split('/\R/', trim($text), 2);
                $title = trim((string) ($lines[0] ?? 'Announcement'));
                $body = trim((string) ($lines[1] ?? ''));
                if ($body === '') {
                    $body = $title;
                    $title = 'Bot Announcement';
                }
                $res = $this->adminService->broadcastAnnouncement($userId, $title, $body);
                $this->users->clearConversationState($userId);
                $msg = !empty($res['ok'])
                    ? sprintf('Announcement sent to <b>%d</b> user(s) (%d failed).', $res['sent'], $res['failed'])
                    : Validator::escapeHtml((string) ($res['message'] ?? 'Failed to broadcast.'));
                $this->botApi->sendMessage($chatId, $msg, KeyboardBuilder::backToAdmin());
                return true;
        }

        return false;
    }

    private function showDashboard(int $adminId, int $chatId, ?int $messageId = null): void
    {
        $stats = $this->adminService->getStatistics($adminId);
        $text = implode("\n", [
            '<b>Administrator Dashboard</b>',
            '',
            sprintf('Users: <b>%d</b> total | <b>%d</b> active', $stats['total_users'], $stats['active_users_30d']),
            sprintf('Connected Accounts: <b>%d</b> (%d authorized)', $stats['accounts']['total'], $stats['accounts']['authorized']),
            sprintf('Mandatory Channels: <b>%d</b>', $stats['mandatory_channels']),
            '',
            'Select a management section:',
        ]);
        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::adminMenu());
    }

    private function showChannelsMenu(int $adminId, int $chatId, ?int $messageId = null): void
    {
        $channels = $this->adminService->listMandatoryChannels($adminId);
        $lines = ['<b>Mandatory Subscription Channels</b>', ''];
        if ($channels === []) {
            $lines[] = 'No mandatory channels configured. All users can access the bot immediately.';
        } else {
            foreach ($channels as $ch) {
                $lines[] = sprintf(
                    '• <b>%s</b> (<code>%s</code>)',
                    Validator::escapeHtml((string) $ch['channel_title']),
                    Validator::escapeHtml((string) $ch['channel_identifier'])
                );
            }
        }
        $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::adminChannelsMenu($channels));
    }

    private function showSettingsMenu(int $adminId, int $chatId, ?int $messageId = null): void
    {
        $settings = $this->adminService->getSettings($adminId);
        $max = (string) ($settings['max_accounts_per_user'] ?? '5');
        $text = implode("\n", [
            '<b>Bot Configuration Settings</b>',
            '',
            '<b>Max Accounts Per User:</b> ' . Validator::escapeHtml($max),
            'Tap a setting below to toggle or edit:',
        ]);
        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::adminSettingsMenu($settings));
    }

    private function sendOrEdit(int $chatId, ?int $messageId, string $text, array $keyboard): void
    {
        if ($messageId !== null) {
            $res = $this->botApi->editMessageText($chatId, $messageId, $text, $keyboard);
            if (!empty($res['ok'])) {
                return;
            }
        }
        $this->botApi->sendMessage($chatId, $text, $keyboard);
    }
}
