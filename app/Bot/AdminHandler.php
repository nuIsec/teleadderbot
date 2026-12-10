<?php
declare(strict_types=1);

namespace App\Bot;

use App\Config\Config;
use App\I18n\Translator;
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
    private Translator $translator;

    public function __construct(
        Config $config,
        BotApiInterface $botApi,
        UserRepository $users,
        AdminService $adminService,
        Translator $translator
    ) {
        $this->config = $config;
        $this->botApi = $botApi;
        $this->users = $users;
        $this->adminService = $adminService;
        $this->translator = $translator;
    }

    public function handleAdminCommand(array $user, int $chatId): void
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);

        try {
            $this->adminService->assertAdmin($userId);
        } catch (\Throwable) {
            $this->botApi->sendMessage($chatId, $this->translator->t($lang, 'admin_denied'));
            return;
        }

        $this->users->clearConversationState($userId);
        $this->showDashboard($userId, $chatId, null, $lang);
    }

    public function handleCallback(array $user, int $chatId, int $messageId, string $callbackId, string $data): void
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);

        try {
            $this->adminService->assertAdmin($userId);
        } catch (\Throwable) {
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'admin_unauth_cb'), true);
            return;
        }

        if ($data === 'admin:home') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showDashboard($userId, $chatId, $messageId, $lang);
            return;
        }

        if ($data === 'admin:stats') {
            $this->botApi->answerCallbackQuery($callbackId);
            $stats = $this->adminService->getStatistics($userId);
            $acc = $stats['accounts'];
            $text = $this->translator->t($lang, 'admin_stats_text', [
                'total_users' => $stats['total_users'],
                'active_users' => $stats['active_users_30d'],
                'blocked_users' => $stats['blocked_users'],
                'channels' => $stats['mandatory_channels'],
                'acc_total' => $acc['total'],
                'acc_auth' => $acc['authorized'],
                'acc_reauth' => $acc['reauth_required'],
                'acc_disc' => $acc['disconnected'],
                'acc_err' => $acc['error'],
            ]);
            $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::backToAdmin($this->translator, $lang));
            return;
        }

        if ($data === 'admin:health') {
            $this->botApi->answerCallbackQuery($callbackId);
            $h = $this->adminService->getSystemHealth($userId);
            $ext = $h['extensions'];
            $yes = $this->translator->t($lang, 'yes');
            $no = $this->translator->t($lang, 'no');
            $ok = $this->translator->t($lang, 'ok');
            $missing = $this->translator->t($lang, 'missing');

            $text = $this->translator->t($lang, 'admin_health_text', [
                'php_version' => Validator::escapeHtml($h['php_version']),
                'db_driver' => Validator::escapeHtml($h['database_driver']),
                'db_status' => $h['database_connected'] ? $this->translator->t($lang, 'health_healthy') : $this->translator->t($lang, 'health_unavailable'),
                'bot_token' => $h['bot_token_configured'] ? $yes : $no,
                'mtproto_cfg' => $h['mtproto_api_configured'] ? $yes : $no,
                'madeline' => $h['madeline_installed'] ? $this->translator->t($lang, 'health_installed') : $this->translator->t($lang, 'health_not_installed'),
                'pdo' => $ext['pdo'] ? $ok : $missing,
                'curl' => $ext['curl'] ? $ok : $missing,
                'openssl' => $ext['openssl'] ? $ok : $missing,
                'mbstring' => $ext['mbstring'] ? $ok : $missing,
                'time' => Validator::escapeHtml($h['server_time_utc']),
            ]);
            $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::backToAdmin($this->translator, $lang));
            return;
        }

        if ($data === 'admin:users') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listUsers($userId, 15);
            $lines = [$this->translator->t($lang, 'admin_users_title'), ''];
            foreach ($rows as $r) {
                $uname = !empty($r['username']) ? '@' . Validator::escapeHtml((string) $r['username']) : $this->translator->t($lang, 'na');
                $status = !empty($r['is_blocked']) ? $this->translator->t($lang, 'admin_user_blocked') : $this->translator->t($lang, 'admin_user_active');
                $lines[] = sprintf(
                    '• <code>%d</code> (%s) — %s',
                    (int) $r['telegram_id'],
                    $uname,
                    $status
                );
            }
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin($this->translator, $lang));
            return;
        }

        if ($data === 'admin:user_block_menu') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'admin_block_menu'),
                KeyboardBuilder::adminBlockMenu($this->translator, $lang)
            );
            return;
        }

        if ($data === 'admin:block_user') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_block_id', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'admin_enter_block_id'),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:home')
            );
            return;
        }

        if ($data === 'admin:unblock_user') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_unblock_id', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'admin_enter_unblock_id'),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:home')
            );
            return;
        }

        if ($data === 'admin:accounts') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listAccounts($userId, 15);
            $lines = [$this->translator->t($lang, 'admin_accounts_title'), ''];
            if ($rows === []) {
                $lines[] = $this->translator->t($lang, 'admin_accounts_empty');
            } else {
                foreach ($rows as $r) {
                    $owner = !empty($r['owner_username']) ? '@' . Validator::escapeHtml((string) $r['owner_username']) : (string) $r['user_telegram_id'];
                    $lines[] = sprintf(
                        '• <code>%s</code> | %s | <b>%s</b>',
                        Validator::escapeHtml((string) $r['phone_masked']),
                        $owner,
                        Validator::escapeHtml((string) $r['status'])
                    );
                }
            }
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin($this->translator, $lang));
            return;
        }

        if ($data === 'admin:conn_notices') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listConnectionNotices($userId, 15);
            $lines = [$this->translator->t($lang, 'admin_notices_title'), ''];
            if ($rows === []) {
                $lines[] = $this->translator->t($lang, 'admin_notices_empty');
            } else {
                foreach ($rows as $r) {
                    $lines[] = sprintf(
                        '• <code>%s</code> [<code>%d</code>]: %s',
                        Validator::escapeHtml((string) $r['created_at']),
                        (int) $r['user_telegram_id'],
                        Validator::escapeHtml((string) $r['message'])
                    );
                }
            }
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin($this->translator, $lang));
            return;
        }

        if ($data === 'admin:activities') {
            $this->botApi->answerCallbackQuery($callbackId);
            $rows = $this->adminService->listRecentActivities($userId, 15);
            $lines = [$this->translator->t($lang, 'admin_activities_title'), ''];
            if ($rows === []) {
                $lines[] = $this->translator->t($lang, 'admin_activities_empty');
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
            $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToAdmin($this->translator, $lang));
            return;
        }

        if ($data === 'admin:channels') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showChannelsMenu($userId, $chatId, $messageId, $lang);
            return;
        }

        if ($data === 'admin:ch_add') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_channel', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'admin_ch_add_prompt'),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:channels')
            );
            return;
        }

        if (preg_match('/^admin:ch_remove:(\d+)$/', $data, $m)) {
            $removed = $this->adminService->removeMandatoryChannel($userId, (int) $m[1]);
            $this->botApi->answerCallbackQuery(
                $callbackId,
                $this->translator->t($lang, $removed ? 'admin_ch_removed_toast' : 'admin_ch_not_found_toast')
            );
            $this->showChannelsMenu($userId, $chatId, $messageId, $lang);
            return;
        }

        if ($data === 'admin:settings') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showSettingsMenu($userId, $chatId, $messageId, $lang);
            return;
        }

        if (preg_match('/^admin:toggle:(maintenance_mode|allow_registrations|notify_admin_on_connect)$/', $data, $m)) {
            $this->adminService->toggleSetting($userId, $m[1]);
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'admin_setting_updated'));
            $this->showSettingsMenu($userId, $chatId, $messageId, $lang);
            return;
        }

        if ($data === 'admin:set_max_accounts') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_max_accounts', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'admin_enter_max_acc'),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:settings')
            );
            return;
        }

        if ($data === 'admin:announce') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'admin_awaiting_announcement', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'admin_enter_announce'),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:home')
            );
            return;
        }

        $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'unknown_action'));
    }

    public function handleTextState(array $user, int $chatId, string $text): bool
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);
        $state = (string) ($user['conversation_state'] ?? '');
        if (!str_starts_with($state, 'admin_')) {
            return false;
        }

        try {
            $this->adminService->assertAdmin($userId);
        } catch (\Throwable) {
            $this->users->clearConversationState($userId);
            $this->botApi->sendMessage($chatId, $this->translator->t($lang, 'admin_denied'));
            return true;
        }

        switch ($state) {
            case 'admin_awaiting_block_id':
                $parts = preg_split('/\s+/', trim($text), 2);
                $targetRaw = $parts[0] ?? '';
                if (!ctype_digit($targetRaw)) {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'admin_invalid_uid'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:home')
                    );
                    return true;
                }
                $reason = isset($parts[1]) && trim($parts[1]) !== '' ? trim($parts[1]) : null;
                $res = $this->adminService->blockUser($userId, (int) $targetRaw, $reason);
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage($chatId, (string) $res['message'], KeyboardBuilder::backToAdmin($this->translator, $lang));
                return true;

            case 'admin_awaiting_unblock_id':
                $targetRaw = trim($text);
                if (!ctype_digit($targetRaw)) {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'admin_invalid_uid'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:home')
                    );
                    return true;
                }
                $res = $this->adminService->unblockUser($userId, (int) $targetRaw);
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage($chatId, (string) $res['message'], KeyboardBuilder::backToAdmin($this->translator, $lang));
                return true;

            case 'admin_awaiting_channel':
                $parts = array_map('trim', explode('|', $text));
                if (count($parts) < 2) {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'admin_ch_invalid_format'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:channels')
                    );
                    return true;
                }
                $res = $this->adminService->addMandatoryChannel($userId, $parts[0], $parts[1], $parts[2] ?? null);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? '')),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:channels')
                    );
                    return true;
                }
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, 'admin_ch_added'),
                    KeyboardBuilder::backToAdmin($this->translator, $lang)
                );
                return true;

            case 'admin_awaiting_max_accounts':
                $raw = trim($text);
                if (!ctype_digit($raw)) {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'admin_invalid_max_acc'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:settings')
                    );
                    return true;
                }
                $res = $this->adminService->setMaxAccountsPerUser($userId, (int) $raw);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) $res['message']),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'admin:settings')
                    );
                    return true;
                }
                $this->users->clearConversationState($userId);
                $this->botApi->sendMessage($chatId, (string) $res['message'], KeyboardBuilder::backToAdmin($this->translator, $lang));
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
                    ? $this->translator->t($lang, 'admin_announce_sent', ['sent' => $res['sent'], 'failed' => $res['failed']])
                    : Validator::escapeHtml((string) ($res['message'] ?? 'Failed to broadcast.'));
                $this->botApi->sendMessage($chatId, $msg, KeyboardBuilder::backToAdmin($this->translator, $lang));
                return true;
        }

        return false;
    }

    private function showDashboard(int $adminId, int $chatId, ?int $messageId, string $lang): void
    {
        $stats = $this->adminService->getStatistics($adminId);
        $text = $this->translator->t($lang, 'admin_dashboard_text', [
            'total_users' => $stats['total_users'],
            'active_users' => $stats['active_users_30d'],
            'total_accounts' => $stats['accounts']['total'],
            'authorized_accounts' => $stats['accounts']['authorized'],
            'channels' => $stats['mandatory_channels'],
        ]);
        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::adminMenu($this->translator, $lang));
    }

    private function showChannelsMenu(int $adminId, int $chatId, ?int $messageId, string $lang): void
    {
        $channels = $this->adminService->listMandatoryChannels($adminId);
        $lines = [$this->translator->t($lang, 'admin_channels_title'), ''];
        if ($channels === []) {
            $lines[] = $this->translator->t($lang, 'admin_channels_empty');
        } else {
            foreach ($channels as $ch) {
                $lines[] = sprintf(
                    '• <b>%s</b> (<code>%s</code>)',
                    Validator::escapeHtml((string) $ch['channel_title']),
                    Validator::escapeHtml((string) $ch['channel_identifier'])
                );
            }
        }
        $this->sendOrEdit(
            $chatId,
            $messageId,
            implode("\n", $lines),
            KeyboardBuilder::adminChannelsMenu($this->translator, $lang, $channels)
        );
    }

    private function showSettingsMenu(int $adminId, int $chatId, ?int $messageId, string $lang): void
    {
        $settings = $this->adminService->getSettings($adminId);
        $max = (string) ($settings['max_accounts_per_user'] ?? '5');
        $text = $this->translator->t($lang, 'admin_settings_text', ['max' => Validator::escapeHtml($max)]);
        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::adminSettingsMenu($this->translator, $lang, $settings));
    }

    private function langOf(array $user): string
    {
        return Translator::normalizeLanguage($user['language'] ?? $this->config->getDefaultLanguage());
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
