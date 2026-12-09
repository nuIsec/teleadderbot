<?php
declare(strict_types=1);

namespace App\Bot;

use App\Config\Config;
use App\Repositories\AccountRepository;
use App\Repositories\ChannelRepository;
use App\Repositories\LogRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Security\Validator;
use App\Services\AccountManagerService;
use App\Services\AccountMonitorService;
use App\Services\GroupManagerService;
use App\Services\SubscriptionService;
use App\Telegram\BotApiInterface;
use App\Telegram\KeyboardBuilder;

/**
 * Handles all user-facing commands, inline callbacks, and multi-step flows.
 */
final class UserHandler
{
    private Config $config;
    private BotApiInterface $botApi;
    private UserRepository $users;
    private AccountRepository $accounts;
    private ChannelRepository $channels;
    private SettingsRepository $settings;
    private LogRepository $logs;
    private SubscriptionService $subscriptionService;
    private AccountManagerService $accountManager;
    private AccountMonitorService $accountMonitor;
    private GroupManagerService $groupManager;

    public function __construct(
        Config $config,
        BotApiInterface $botApi,
        UserRepository $users,
        AccountRepository $accounts,
        ChannelRepository $channels,
        SettingsRepository $settings,
        LogRepository $logs,
        SubscriptionService $subscriptionService,
        AccountManagerService $accountManager,
        AccountMonitorService $accountMonitor,
        GroupManagerService $groupManager
    ) {
        $this->config = $config;
        $this->botApi = $botApi;
        $this->users = $users;
        $this->accounts = $accounts;
        $this->channels = $channels;
        $this->settings = $settings;
        $this->logs = $logs;
        $this->subscriptionService = $subscriptionService;
        $this->accountManager = $accountManager;
        $this->accountMonitor = $accountMonitor;
        $this->groupManager = $groupManager;
    }

    public function handleCommand(array $user, int $chatId, string $command): void
    {
        $userId = (int) $user['telegram_id'];
        $this->users->clearConversationState($userId);

        switch ($command) {
            case '/start':
            case '/menu':
                $this->showMainMenu($user, $chatId);
                return;

            case '/cancel':
                $this->botApi->sendMessage($chatId, 'Current operation cancelled.', KeyboardBuilder::backToMain());
                return;

            case '/accounts':
                $this->showAccountsMenu($userId, $chatId);
                return;

            case '/groups':
                $this->showGroupAccountPicker($userId, $chatId);
                return;

            case '/info':
                $this->showUserInfo($user, $chatId);
                return;

            case '/help':
                $this->showHelp($chatId);
                return;

            default:
                $this->showMainMenu($user, $chatId);
        }
    }

    public function handleCallback(array $user, int $chatId, int $messageId, string $callbackId, string $data): void
    {
        $userId = (int) $user['telegram_id'];

        if ($data === 'sub:verify') {
            $check = $this->subscriptionService->verifyUserSubscription($userId);
            if ($check['subscribed']) {
                $this->botApi->answerCallbackQuery($callbackId, 'Subscription verified!');
                $this->showMainMenu($user, $chatId, $messageId);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, 'Please join all required channels first.', true);
            $this->showSubscriptionRequired($chatId, $check['missing'], $messageId);
            return;
        }

        if ($data === 'menu:home') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showMainMenu($user, $chatId, $messageId);
            return;
        }

        if ($data === 'menu:accounts') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showAccountsMenu($userId, $chatId, $messageId);
            return;
        }

        if ($data === 'menu:groups') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showGroupAccountPicker($userId, $chatId, $messageId);
            return;
        }

        if ($data === 'menu:notifications') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showUserNotifications($userId, $chatId, $messageId);
            return;
        }

        if ($data === 'menu:info') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showUserInfo($user, $chatId, $messageId);
            return;
        }

        if ($data === 'menu:help') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showHelp($chatId, $messageId);
            return;
        }

        if ($data === 'acc:add') {
            $check = $this->accountManager->canAddAnotherAccount($userId, false);
            if (!$check['allowed']) {
                $this->botApi->answerCallbackQuery($callbackId, (string) $check['reason'], true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'acc_awaiting_phone', []);
            $text = implode("\n", [
                '<b>Connect Telegram Account</b>',
                '',
                'Enter your Telegram phone number in international format (including <code>+</code> and country code).',
                'Example: <code>+201012345678</code>',
                '',
                '<i>Your account will be connected via official Telegram authorization. Two-factor authentication (2FA) is fully supported if enabled on your account.</i>',
            ]);
            $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::cancelFlow('menu:accounts'));
            return;
        }

        if ($data === 'acc:check_all') {
            $this->botApi->answerCallbackQuery($callbackId, 'Checking account connections...');
            $this->accountMonitor->monitorUserAccounts($userId);
            $this->showAccountsMenu($userId, $chatId, $messageId);
            return;
        }

        if (preg_match('/^acc:view:(\d+)$/', $data, $m)) {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showAccountDetail($userId, (int) $m[1], $chatId, $messageId);
            return;
        }

        if (preg_match('/^acc:check:(\d+)$/', $data, $m)) {
            $updated = $this->accountManager->checkSingleAccount($userId, (int) $m[1]);
            if ($updated === null) {
                $this->botApi->answerCallbackQuery($callbackId, 'Account not found.', true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, 'Status: ' . (string) $updated['status']);
            $this->showAccountDetail($userId, (int) $m[1], $chatId, $messageId);
            return;
        }

        if (preg_match('/^acc:reconnect:(\d+)$/', $data, $m)) {
            $res = $this->accountManager->startReconnect($userId, (int) $m[1]);
            if (empty($res['ok'])) {
                $this->botApi->answerCallbackQuery($callbackId, (string) ($res['message'] ?? 'Unable to reconnect.'), true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            if (($res['status'] ?? '') === 'authorized') {
                $this->sendOrEdit($chatId, $messageId, 'Account reconnected successfully.', KeyboardBuilder::backToMain());
                return;
            }
            $masked = Validator::escapeHtml((string) ($res['phone_masked'] ?? ''));
            $this->sendOrEdit(
                $chatId,
                $messageId,
                "Official login code sent for <code>{$masked}</code>.\n\nPlease enter the verification code sent by Telegram:",
                KeyboardBuilder::cancelFlow('menu:accounts')
            );
            return;
        }

        if (preg_match('/^acc:remove_confirm:(\d+)$/', $data, $m)) {
            $acc = $this->accounts->findOwnedById((int) $m[1], $userId);
            if ($acc === null) {
                $this->botApi->answerCallbackQuery($callbackId, 'Account not found.', true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            $masked = Validator::escapeHtml((string) $acc['phone_masked']);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                "Are you sure you want to disconnect and remove account <code>{$masked}</code>?",
                KeyboardBuilder::confirmAccountRemoval((int) $acc['id'])
            );
            return;
        }

        if (preg_match('/^acc:remove:(\d+)$/', $data, $m)) {
            $res = $this->accountManager->removeOwnedAccount($userId, (int) $m[1]);
            if (empty($res['ok'])) {
                $this->botApi->answerCallbackQuery($callbackId, (string) ($res['message'] ?? 'Error'), true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, 'Account removed.');
            $this->showAccountsMenu($userId, $chatId, $messageId);
            return;
        }

        if (preg_match('/^grp:select_acc:(\d+)$/', $data, $m)) {
            $acc = $this->accounts->findOwnedById((int) $m[1], $userId);
            if ($acc === null) {
                $this->botApi->answerCallbackQuery($callbackId, 'Account not found.', true);
                return;
            }
            if (($acc['status'] ?? '') !== 'authorized') {
                $this->botApi->answerCallbackQuery($callbackId, 'Account must be connected first.', true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            $masked = Validator::escapeHtml((string) $acc['phone_masked']);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                "<b>Group Manager</b>\nActive account: <code>{$masked}</code>\n\nChoose an action:",
                KeyboardBuilder::groupActionsMenu((int) $acc['id'])
            );
            return;
        }

        if (preg_match('/^grp:op:(announce|ban|unban|export_admins|invite):(\d+)$/', $data, $m)) {
            $op = $m[1];
            $accountId = (int) $m[2];
            $acc = $this->accounts->findOwnedById($accountId, $userId);
            if ($acc === null || ($acc['status'] ?? '') !== 'authorized') {
                $this->botApi->answerCallbackQuery($callbackId, 'Account is unavailable or disconnected.', true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'grp_awaiting_group', [
                'account_id' => $accountId,
                'operation' => $op,
            ]);

            $this->sendOrEdit(
                $chatId,
                $messageId,
                "Enter the target group/channel <b>@username</b>, <b>t.me link</b>, or <b>numeric ID</b>:",
                KeyboardBuilder::cancelFlow('menu:groups')
            );
            return;
        }

        if ($data === 'grp:confirm') {
            $state = (string) ($user['conversation_state'] ?? '');
            $payload = $this->users->getStatePayload($user, $this->config->getAuthFlowTtl());
            if ($state !== 'grp_awaiting_confirm' || $payload === null) {
                $this->botApi->answerCallbackQuery($callbackId, 'No pending group action.', true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, 'Executing...');
            $this->users->clearConversationState($userId);
            $res = $this->groupManager->executeConfirmedOperation($userId, $payload);
            $msg = !empty($res['ok'])
                ? (string) $res['message']
                : '<b>Error:</b> ' . Validator::escapeHtml((string) ($res['message'] ?? 'Operation failed.'));
            $this->sendOrEdit($chatId, $messageId, $msg, KeyboardBuilder::backToMain());
            return;
        }

        if ($data === 'grp:cancel') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId, 'Cancelled.');
            $this->showGroupAccountPicker($userId, $chatId, $messageId);
            return;
        }

        $this->botApi->answerCallbackQuery($callbackId, 'Unknown action.');
    }

    public function handleTextState(array $user, int $chatId, string $text): bool
    {
        $userId = (int) $user['telegram_id'];
        $state = (string) ($user['conversation_state'] ?? '');
        if ($state === '') {
            return false;
        }

        $payload = $this->users->getStatePayload($user, $this->config->getAuthFlowTtl());
        if ($payload === null) {
            $this->users->clearConversationState($userId);
            $this->botApi->sendMessage($chatId, 'Your previous session timed out. Please start again.', KeyboardBuilder::backToMain());
            return true;
        }

        switch ($state) {
            case 'acc_awaiting_phone':
                $res = $this->accountManager->startPhoneLogin($userId, $text);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? 'Invalid phone number.')),
                        KeyboardBuilder::cancelFlow('menu:accounts')
                    );
                    return true;
                }
                if (($res['status'] ?? '') === 'authorized') {
                    $acc = $res['account'] ?? [];
                    $masked = Validator::escapeHtml((string) ($acc['phone_masked'] ?? ''));
                    $this->botApi->sendMessage(
                        $chatId,
                        "Account <code>{$masked}</code> connected successfully!",
                        KeyboardBuilder::backToMain()
                    );
                    return true;
                }
                $masked = Validator::escapeHtml((string) ($res['phone_masked'] ?? ''));
                $this->botApi->sendMessage(
                    $chatId,
                    "A verification code has been requested from Telegram for <code>{$masked}</code>.\n\nPlease enter the code you received:",
                    KeyboardBuilder::cancelFlow('menu:accounts')
                );
                return true;

            case 'acc_awaiting_code':
                $res = $this->accountManager->submitVerificationCode($userId, $payload, $text);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? 'Verification failed.')),
                        KeyboardBuilder::cancelFlow('menu:accounts')
                    );
                    return true;
                }
                if (($res['status'] ?? '') === '2fa_required') {
                    $this->botApi->sendMessage(
                        $chatId,
                        "This account has <b>Two-Factor Authentication (2FA)</b> enabled.\n\nPlease enter your 2FA password to complete authorization (your 2FA stays enabled and your password is never stored):",
                        KeyboardBuilder::cancelFlow('menu:accounts')
                    );
                    return true;
                }
                $acc = $res['account'] ?? [];
                $masked = Validator::escapeHtml((string) ($acc['phone_masked'] ?? ''));
                $this->botApi->sendMessage(
                    $chatId,
                    "Account <code>{$masked}</code> is now connected and ready!",
                    KeyboardBuilder::backToMain()
                );
                return true;

            case 'acc_awaiting_2fa':
                $res = $this->accountManager->submitTwoFactorPassword($userId, $payload, $text);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? 'Invalid 2FA password.')),
                        KeyboardBuilder::cancelFlow('menu:accounts')
                    );
                    return true;
                }
                $acc = $res['account'] ?? [];
                $masked = Validator::escapeHtml((string) ($acc['phone_masked'] ?? ''));
                $this->botApi->sendMessage(
                    $chatId,
                    "Account <code>{$masked}</code> authorized with 2FA and connected!",
                    KeyboardBuilder::backToMain()
                );
                return true;

            case 'grp_awaiting_group':
                $groupRef = trim($text);
                if (!Validator::isValidGroupRef($groupRef)) {
                    $this->botApi->sendMessage(
                        $chatId,
                        'Invalid group/channel reference. Enter a @username, t.me link, or numeric ID.',
                        KeyboardBuilder::cancelFlow('menu:groups')
                    );
                    return true;
                }
                $payload['group_ref'] = $groupRef;
                $op = (string) ($payload['operation'] ?? '');

                if ($op === 'announce') {
                    $this->users->setConversationState($userId, 'grp_awaiting_message', $payload);
                    $this->botApi->sendMessage(
                        $chatId,
                        "Enter the <b>single group announcement</b> message to post in <code>" . Validator::escapeHtml($groupRef) . "</code>:\n<i>(This posts once in the group and does not DM members.)</i>",
                        KeyboardBuilder::cancelFlow('menu:groups')
                    );
                    return true;
                }

                if ($op === 'ban' || $op === 'unban') {
                    $this->users->setConversationState($userId, 'grp_awaiting_member', $payload);
                    $verb = $op === 'ban' ? 'ban' : 'unban';
                    $this->botApi->sendMessage(
                        $chatId,
                        "Enter the target member's <b>@username</b> or <b>numeric user ID</b> to {$verb}:",
                        KeyboardBuilder::cancelFlow('menu:groups')
                    );
                    return true;
                }

                $this->users->setConversationState($userId, 'grp_awaiting_confirm', $payload);
                $summary = $op === 'export_admins'
                    ? 'Export administrator roster (administrators only) for <code>' . Validator::escapeHtml($groupRef) . '</code>'
                    : 'Create an opt-in invitation link for <code>' . Validator::escapeHtml($groupRef) . '</code>';
                $this->botApi->sendMessage(
                    $chatId,
                    "<b>Confirm Action</b>\n\n{$summary}",
                    KeyboardBuilder::confirmGroupOperation()
                );
                return true;

            case 'grp_awaiting_message':
                $msg = trim($text);
                if ($msg === '' || mb_strlen($msg) > 4000) {
                    $this->botApi->sendMessage(
                        $chatId,
                        'Announcement text must be between 1 and 4000 characters.',
                        KeyboardBuilder::cancelFlow('menu:groups')
                    );
                    return true;
                }
                $payload['message'] = $msg;
                $this->users->setConversationState($userId, 'grp_awaiting_confirm', $payload);
                $this->botApi->sendMessage(
                    $chatId,
                    sprintf(
                        "<b>Confirm Group Announcement</b>\n\nTarget: <code>%s</code>\nMessage:\n%s",
                        Validator::escapeHtml((string) $payload['group_ref']),
                        Validator::escapeHtml($msg)
                    ),
                    KeyboardBuilder::confirmGroupOperation()
                );
                return true;

            case 'grp_awaiting_member':
                $memberRef = trim($text);
                if (!Validator::isValidMemberRef($memberRef)) {
                    $this->botApi->sendMessage(
                        $chatId,
                        'Invalid member username or numeric user ID. Please try again.',
                        KeyboardBuilder::cancelFlow('menu:groups')
                    );
                    return true;
                }
                $payload['member_ref'] = $memberRef;
                $this->users->setConversationState($userId, 'grp_awaiting_confirm', $payload);
                $verb = ($payload['operation'] ?? 'ban') === 'unban' ? 'Unban' : 'Ban';
                $this->botApi->sendMessage(
                    $chatId,
                    sprintf(
                        "<b>Confirm Member %s</b>\n\nGroup: <code>%s</code>\nMember: <code>%s</code>",
                        $verb,
                        Validator::escapeHtml((string) $payload['group_ref']),
                        Validator::escapeHtml($memberRef)
                    ),
                    KeyboardBuilder::confirmGroupOperation()
                );
                return true;
        }

        return false;
    }

    public function showSubscriptionRequired(int $chatId, array $missingChannels, ?int $messageId = null): void
    {
        $lines = [
            '<b>Mandatory Channel Subscription Required</b>',
            '',
            'Before accessing the bot features, please join all required Telegram channels below and tap <b>Verify Subscription</b>:',
            '',
        ];

        foreach ($missingChannels as $ch) {
            $title = Validator::escapeHtml((string) ($ch['channel_title'] ?? $ch['channel_identifier'] ?? 'Channel'));
            $ident = Validator::escapeHtml((string) ($ch['channel_identifier'] ?? ''));
            $lines[] = "• <b>{$title}</b> ({$ident})";
        }

        $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::subscriptionPrompt($missingChannels));
    }

    public function showMainMenu(array $user, int $chatId, ?int $messageId = null): void
    {
        $userId = (int) $user['telegram_id'];
        $isAdmin = $this->config->isAdmin($userId);
        $unread = $this->logs->countUnreadForUser($userId);
        $accountCount = $this->accounts->countByUser($userId);
        $limit = $this->accountManager->getMaxAccountsLimit();
        $welcome = trim($this->settings->get('welcome_note', 'Authorized Telegram Account & Group Management Bot.'));

        $name = trim((string) ($user['first_name'] ?? ''));
        if ($name === '') {
            $name = !empty($user['username']) ? '@' . (string) $user['username'] : 'User';
        }

        $text = implode("\n", [
            '<b>' . Validator::escapeHtml($this->config->getAppName()) . '</b>',
            '',
            'Welcome, <b>' . Validator::escapeHtml($name) . '</b>!',
            Validator::escapeHtml($welcome),
            '',
            sprintf('Connected Accounts: <b>%d / %d</b>', $accountCount, $limit),
            'Select an option below:',
        ]);

        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::mainMenu($isAdmin, $unread));
    }

    private function showAccountsMenu(int $userId, int $chatId, ?int $messageId = null): void
    {
        $list = $this->accounts->listByUser($userId);
        $limit = $this->accountManager->getMaxAccountsLimit();

        $lines = [
            '<b>My Telegram Accounts</b>',
            sprintf('Connected: <b>%d / %d</b>', count($list), $limit),
            '',
        ];

        if ($list === []) {
            $lines[] = 'You have not connected any Telegram accounts yet. Tap <b>Add New Account</b> to authorize your account.';
        } else {
            $lines[] = 'Select an account to inspect status, reconnect, open Group Manager, or remove it:';
        }

        $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::accountsMenu($list));
    }

    private function showAccountDetail(int $userId, int $accountId, int $chatId, ?int $messageId = null): void
    {
        $acc = $this->accounts->findOwnedById($accountId, $userId);
        if ($acc === null) {
            $this->sendOrEdit($chatId, $messageId, 'Account not found or access denied.', KeyboardBuilder::backToMain());
            return;
        }

        $statusLabel = match ($acc['status'] ?? 'unknown') {
            'authorized' => 'Connected (Authorized)',
            'reauth_required' => 'Reauthentication Required',
            'disconnected' => 'Disconnected',
            default => 'Connection Error',
        };

        $lines = [
            '<b>Account Details</b>',
            '',
            '<b>Phone:</b> <code>' . Validator::escapeHtml((string) $acc['phone_masked']) . '</code>',
            '<b>Display Name:</b> ' . Validator::escapeHtml((string) ($acc['account_display_name'] ?: 'N/A')),
            '<b>Username:</b> ' . (!empty($acc['account_username']) ? '@' . Validator::escapeHtml((string) $acc['account_username']) : 'N/A'),
            '<b>Status:</b> ' . $statusLabel,
            '<b>2FA Enabled:</b> ' . (!empty($acc['has_2fa']) ? 'Yes (Protected)' : 'No'),
            '<b>Connected At:</b> <code>' . Validator::escapeHtml((string) $acc['connected_at']) . ' UTC</code>',
            '<b>Last Checked:</b> <code>' . Validator::escapeHtml((string) ($acc['last_checked_at'] ?: 'Never')) . '</code>',
        ];

        $this->sendOrEdit(
            $chatId,
            $messageId,
            implode("\n", $lines),
            KeyboardBuilder::accountDetail($accountId, (string) $acc['status'])
        );
    }

    private function showGroupAccountPicker(int $userId, int $chatId, ?int $messageId = null): void
    {
        $all = $this->accounts->listByUser($userId);
        $authorized = array_values(array_filter(
            $all,
            static fn(array $a): bool => ($a['status'] ?? '') === 'authorized'
        ));

        if ($authorized === []) {
            $this->sendOrEdit(
                $chatId,
                $messageId,
                "<b>Group Manager</b>\n\nYou need at least one connected, authorized Telegram account to use Group Manager.",
                KeyboardBuilder::accountsMenu($all)
            );
            return;
        }

        $this->sendOrEdit(
            $chatId,
            $messageId,
            "<b>Group Manager</b>\n\nSelect which of your authorized Telegram accounts to use:",
            KeyboardBuilder::groupSelectAccount($authorized)
        );
    }

    private function showUserNotifications(int $userId, int $chatId, ?int $messageId = null): void
    {
        $items = $this->logs->listUserNotifications($userId, 10);
        $this->logs->markUserNotificationsRead($userId);

        $lines = ['<b>Account Notifications</b>', ''];
        if ($items === []) {
            $lines[] = 'No notifications yet.';
        } else {
            foreach ($items as $item) {
                $lines[] = sprintf(
                    '• <code>%s</code> — %s',
                    Validator::escapeHtml((string) $item['created_at']),
                    Validator::escapeHtml((string) $item['message'])
                );
            }
        }

        $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToMain());
    }

    private function showUserInfo(array $user, int $chatId, ?int $messageId = null): void
    {
        $userId = (int) $user['telegram_id'];
        $accountCount = $this->accounts->countByUser($userId);
        $limit = $this->accountManager->getMaxAccountsLimit();
        $subCheck = $this->channels->getLastSubscriptionCheck($userId);
        $subText = $subCheck === null
            ? 'Not checked yet'
            : (!empty($subCheck['all_subscribed']) ? 'Verified' : 'Pending');

        $lines = [
            '<b>My Profile & Info</b>',
            '',
            '<b>User ID:</b> <code>' . $userId . '</code>',
            '<b>Username:</b> ' . (!empty($user['username']) ? '@' . Validator::escapeHtml((string) $user['username']) : 'N/A'),
            '<b>Role:</b> ' . ($this->config->isAdmin($userId) ? 'Administrator' : 'Member'),
            sprintf('<b>Connected Accounts:</b> %d / %d', $accountCount, $limit),
            '<b>Subscription Status:</b> ' . $subText,
            '<b>Registered At:</b> <code>' . Validator::escapeHtml((string) $user['created_at']) . ' UTC</code>',
        ];

        $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToMain());
    }

    private function showHelp(int $chatId, ?int $messageId = null): void
    {
        $lines = [
            '<b>Help & Instructions</b>',
            '',
            '<b>1. Connect Telegram Accounts</b>',
            'Use <b>Add Account</b> to authorize your Telegram account via official Telegram verification. If your account uses Two-Factor Authentication (2FA), you can verify directly without disabling 2FA.',
            '',
            '<b>2. Manage & Monitor Accounts</b>',
            'View connected accounts, check session health, reconnect expired sessions, or disconnect accounts at any time.',
            '',
            '<b>3. Group Manager Tools</b>',
            'With an authorized account, you can:',
            '• Send a single announcement to a group/channel',
            '• Ban or unban one selected member (requires admin rights)',
            '• Export the group administrator roster to JSON',
            '• Create an opt-in group invitation link',
            '',
            '<b>Commands:</b> /start, /accounts, /groups, /info, /help, /cancel',
        ];

        $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToMain());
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
