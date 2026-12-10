<?php
declare(strict_types=1);

namespace App\Bot;

use App\Config\Config;
use App\I18n\Translator;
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
 * Handles all user-facing commands, inline callbacks, language switching, and multi-step flows.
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
    private Translator $translator;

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
        GroupManagerService $groupManager,
        Translator $translator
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
        $this->translator = $translator;
    }

    public function handleCommand(array $user, int $chatId, string $command): void
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);
        $this->users->clearConversationState($userId);

        switch ($command) {
            case '/start':
            case '/menu':
                $this->showMainMenu($user, $chatId);
                return;

            case '/cancel':
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, 'operation_cancelled'),
                    KeyboardBuilder::backToMain($this->translator, $lang)
                );
                return;

            case '/accounts':
                $this->showAccountsMenu($userId, $chatId, null, $lang);
                return;

            case '/groups':
                $this->showGroupAccountPicker($userId, $chatId, null, $lang);
                return;

            case '/info':
                $this->showUserInfo($user, $chatId);
                return;

            case '/lang':
            case '/language':
                $this->showLanguageSelector($user, $chatId);
                return;

            case '/help':
                $this->showHelp($chatId, null, $lang);
                return;

            default:
                $this->showMainMenu($user, $chatId);
        }
    }

    public function handleCallback(array $user, int $chatId, int $messageId, string $callbackId, string $data): void
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);

        if ($data === 'menu:lang') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showLanguageSelector($user, $chatId, $messageId);
            return;
        }

        if (preg_match('/^lang:set:(en|ar|ru|zh)$/', $data, $m)) {
            $newLang = Translator::normalizeLanguage($m[1]);
            $updatedUser = $this->users->setLanguage($userId, $newLang);
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($newLang, 'lang_updated_toast'));

            $isAdmin = $this->config->isAdmin($userId);
            if (!$isAdmin) {
                $check = $this->subscriptionService->verifyUserSubscription($userId);
                if (!$check['subscribed']) {
                    $this->showSubscriptionRequired($chatId, $check['missing'], $messageId, $newLang);
                    return;
                }
            }

            $this->showMainMenu($updatedUser, $chatId, $messageId);
            return;
        }

        if ($data === 'sub:verify') {
            $check = $this->subscriptionService->verifyUserSubscription($userId);
            if ($check['subscribed']) {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'sub_verified_toast'));
                $this->showMainMenu($user, $chatId, $messageId);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'sub_missing_toast'), true);
            $this->showSubscriptionRequired($chatId, $check['missing'], $messageId, $lang);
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
            $this->showAccountsMenu($userId, $chatId, $messageId, $lang);
            return;
        }

        if ($data === 'menu:groups') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showGroupAccountPicker($userId, $chatId, $messageId, $lang);
            return;
        }

        if ($data === 'menu:notifications') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showUserNotifications($userId, $chatId, $messageId, $lang);
            return;
        }

        if ($data === 'menu:info') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showUserInfo($user, $chatId, $messageId);
            return;
        }

        if ($data === 'menu:help') {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showHelp($chatId, $messageId, $lang);
            return;
        }

        if ($data === 'acc:add') {
            $check = $this->accountManager->canAddAnotherAccount($userId, false, $lang);
            if (!$check['allowed']) {
                $this->botApi->answerCallbackQuery($callbackId, (string) $check['reason'], true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            $this->users->setConversationState($userId, 'acc_awaiting_phone', []);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'acc_add_title'),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:accounts')
            );
            return;
        }

        if ($data === 'acc:check_all') {
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'checking_connections'));
            $this->accountMonitor->monitorUserAccounts($userId);
            $this->showAccountsMenu($userId, $chatId, $messageId, $lang);
            return;
        }

        if (preg_match('/^acc:view:(\d+)$/', $data, $m)) {
            $this->botApi->answerCallbackQuery($callbackId);
            $this->showAccountDetail($userId, (int) $m[1], $chatId, $messageId, $lang);
            return;
        }

        if (preg_match('/^acc:check:(\d+)$/', $data, $m)) {
            $updated = $this->accountManager->checkSingleAccount($userId, (int) $m[1]);
            if ($updated === null) {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'account_not_found_short'), true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, $this->translateStatus((string) $updated['status'], $lang));
            $this->showAccountDetail($userId, (int) $m[1], $chatId, $messageId, $lang);
            return;
        }

        if (preg_match('/^acc:reconnect:(\d+)$/', $data, $m)) {
            $res = $this->accountManager->startReconnect($userId, (int) $m[1], $lang);
            if (empty($res['ok'])) {
                $this->botApi->answerCallbackQuery(
                    $callbackId,
                    (string) ($res['message'] ?? $this->translator->t($lang, 'err_unable_reconnect')),
                    true
                );
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            if (($res['status'] ?? '') === 'authorized') {
                $this->sendOrEdit(
                    $chatId,
                    $messageId,
                    $this->translator->t($lang, 'acc_reconnected'),
                    KeyboardBuilder::backToMain($this->translator, $lang)
                );
                return;
            }
            $masked = Validator::escapeHtml((string) ($res['phone_masked'] ?? ''));
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'acc_reconnect_code_sent', ['phone' => $masked]),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:accounts')
            );
            return;
        }

        if (preg_match('/^acc:remove_confirm:(\d+)$/', $data, $m)) {
            $acc = $this->accounts->findOwnedById((int) $m[1], $userId);
            if ($acc === null) {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'account_not_found_short'), true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            $masked = Validator::escapeHtml((string) $acc['phone_masked']);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'acc_remove_confirm_text', ['phone' => $masked]),
                KeyboardBuilder::confirmAccountRemoval($this->translator, $lang, (int) $acc['id'])
            );
            return;
        }

        if (preg_match('/^acc:remove:(\d+)$/', $data, $m)) {
            $res = $this->accountManager->removeOwnedAccount($userId, (int) $m[1], $lang);
            if (empty($res['ok'])) {
                $this->botApi->answerCallbackQuery($callbackId, (string) ($res['message'] ?? 'Error'), true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'account_removed_toast'));
            $this->showAccountsMenu($userId, $chatId, $messageId, $lang);
            return;
        }

        if (preg_match('/^grp:select_acc:(\d+)$/', $data, $m)) {
            $acc = $this->accounts->findOwnedById((int) $m[1], $userId);
            if ($acc === null) {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'account_not_found_short'), true);
                return;
            }
            if (($acc['status'] ?? '') !== 'authorized') {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'grp_need_connected'), true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId);
            $masked = Validator::escapeHtml((string) $acc['phone_masked']);
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'grp_menu_title', ['phone' => $masked]),
                KeyboardBuilder::groupActionsMenu($this->translator, $lang, (int) $acc['id'])
            );
            return;
        }

        if (preg_match('/^grp:op:(announce|ban|unban|export_admins|invite):(\d+)$/', $data, $m)) {
            $op = $m[1];
            $accountId = (int) $m[2];
            $acc = $this->accounts->findOwnedById($accountId, $userId);
            if ($acc === null || ($acc['status'] ?? '') !== 'authorized') {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'grp_unavailable'), true);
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
                $this->translator->t($lang, 'grp_enter_target'),
                KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:groups')
            );
            return;
        }

        if ($data === 'grp:confirm') {
            $state = (string) ($user['conversation_state'] ?? '');
            $payload = $this->users->getStatePayload($user, $this->config->getAuthFlowTtl());
            if ($state !== 'grp_awaiting_confirm' || $payload === null) {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'grp_no_pending'), true);
                return;
            }
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'grp_executing'));
            $this->users->clearConversationState($userId);
            $res = $this->groupManager->executeConfirmedOperation($userId, $payload, $lang);
            $msg = !empty($res['ok'])
                ? (string) $res['message']
                : $this->translator->t($lang, 'grp_error_prefix', [
                    'message' => Validator::escapeHtml((string) ($res['message'] ?? '')),
                ]);
            $this->sendOrEdit($chatId, $messageId, $msg, KeyboardBuilder::backToMain($this->translator, $lang));
            return;
        }

        if ($data === 'grp:cancel') {
            $this->users->clearConversationState($userId);
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'grp_cancelled'));
            $this->showGroupAccountPicker($userId, $chatId, $messageId, $lang);
            return;
        }

        $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'unknown_action'));
    }

    public function handleTextState(array $user, int $chatId, string $text): bool
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);
        $state = (string) ($user['conversation_state'] ?? '');
        if ($state === '') {
            return false;
        }

        $payload = $this->users->getStatePayload($user, $this->config->getAuthFlowTtl());
        if ($payload === null) {
            $this->users->clearConversationState($userId);
            $this->botApi->sendMessage(
                $chatId,
                $this->translator->t($lang, 'session_expired'),
                KeyboardBuilder::backToMain($this->translator, $lang)
            );
            return true;
        }

        switch ($state) {
            case 'acc_awaiting_phone':
                $res = $this->accountManager->startPhoneLogin($userId, $text, null, $lang);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? $this->translator->t($lang, 'err_invalid_phone'))),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:accounts')
                    );
                    return true;
                }
                if (($res['status'] ?? '') === 'authorized') {
                    $acc = $res['account'] ?? [];
                    $masked = Validator::escapeHtml((string) ($acc['phone_masked'] ?? ''));
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'acc_connected', ['phone' => $masked]),
                        KeyboardBuilder::backToMain($this->translator, $lang)
                    );
                    return true;
                }
                $masked = Validator::escapeHtml((string) ($res['phone_masked'] ?? ''));
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, 'acc_code_sent', ['phone' => $masked]),
                    KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:accounts')
                );
                return true;

            case 'acc_awaiting_code':
                $res = $this->accountManager->submitVerificationCode($userId, $payload, $text, $lang);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? $this->translator->t($lang, 'err_invalid_code'))),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:accounts')
                    );
                    return true;
                }
                if (($res['status'] ?? '') === '2fa_required') {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'acc_2fa_prompt'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:accounts')
                    );
                    return true;
                }
                $acc = $res['account'] ?? [];
                $masked = Validator::escapeHtml((string) ($acc['phone_masked'] ?? ''));
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, 'acc_connected_ready', ['phone' => $masked]),
                    KeyboardBuilder::backToMain($this->translator, $lang)
                );
                return true;

            case 'acc_awaiting_2fa':
                $res = $this->accountManager->submitTwoFactorPassword($userId, $payload, $text, $lang);
                if (empty($res['ok'])) {
                    $this->botApi->sendMessage(
                        $chatId,
                        Validator::escapeHtml((string) ($res['message'] ?? $this->translator->t($lang, 'err_empty_2fa'))),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:accounts')
                    );
                    return true;
                }
                $acc = $res['account'] ?? [];
                $masked = Validator::escapeHtml((string) ($acc['phone_masked'] ?? ''));
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, 'acc_2fa_connected', ['phone' => $masked]),
                    KeyboardBuilder::backToMain($this->translator, $lang)
                );
                return true;

            case 'grp_awaiting_group':
                $groupRef = trim($text);
                if (!Validator::isValidGroupRef($groupRef)) {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'grp_invalid_target'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:groups')
                    );
                    return true;
                }
                $payload['group_ref'] = $groupRef;
                $op = (string) ($payload['operation'] ?? '');

                if ($op === 'announce') {
                    $this->users->setConversationState($userId, 'grp_awaiting_message', $payload);
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'grp_enter_announcement', ['group' => Validator::escapeHtml($groupRef)]),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:groups')
                    );
                    return true;
                }

                if ($op === 'ban' || $op === 'unban') {
                    $this->users->setConversationState($userId, 'grp_awaiting_member', $payload);
                    $key = $op === 'ban' ? 'grp_enter_member_ban' : 'grp_enter_member_unban';
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, $key),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:groups')
                    );
                    return true;
                }

                $this->users->setConversationState($userId, 'grp_awaiting_confirm', $payload);
                $summaryKey = $op === 'export_admins' ? 'grp_confirm_export' : 'grp_confirm_invite';
                $summary = $this->translator->t($lang, $summaryKey, ['group' => Validator::escapeHtml($groupRef)]);
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, 'grp_confirm_title', ['summary' => $summary]),
                    KeyboardBuilder::confirmGroupOperation($this->translator, $lang)
                );
                return true;

            case 'grp_awaiting_message':
                $msg = trim($text);
                if ($msg === '' || mb_strlen($msg) > 4000) {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'grp_invalid_announcement'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:groups')
                    );
                    return true;
                }
                $payload['message'] = $msg;
                $this->users->setConversationState($userId, 'grp_awaiting_confirm', $payload);
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, 'grp_confirm_announce', [
                        'group' => Validator::escapeHtml((string) $payload['group_ref']),
                        'message' => Validator::escapeHtml($msg),
                    ]),
                    KeyboardBuilder::confirmGroupOperation($this->translator, $lang)
                );
                return true;

            case 'grp_awaiting_member':
                $memberRef = trim($text);
                if (!Validator::isValidMemberRef($memberRef)) {
                    $this->botApi->sendMessage(
                        $chatId,
                        $this->translator->t($lang, 'grp_invalid_member'),
                        KeyboardBuilder::cancelFlow($this->translator, $lang, 'menu:groups')
                    );
                    return true;
                }
                $payload['member_ref'] = $memberRef;
                $this->users->setConversationState($userId, 'grp_awaiting_confirm', $payload);
                $confirmKey = ($payload['operation'] ?? 'ban') === 'unban' ? 'grp_confirm_unban' : 'grp_confirm_ban';
                $this->botApi->sendMessage(
                    $chatId,
                    $this->translator->t($lang, $confirmKey, [
                        'group' => Validator::escapeHtml((string) $payload['group_ref']),
                        'member' => Validator::escapeHtml($memberRef),
                    ]),
                    KeyboardBuilder::confirmGroupOperation($this->translator, $lang)
                );
                return true;
        }

        return false;
    }

    public function showLanguageSelector(array $user, int $chatId, ?int $messageId = null): void
    {
        $lang = $this->langOf($user);
        $text = $this->translator->t($lang, 'lang_select_title', [
            'current' => $this->translator->getLanguageName($lang),
        ]);
        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::languageMenu($this->translator, $lang));
    }

    public function showSubscriptionRequired(int $chatId, array $missingChannels, ?int $messageId = null, string $lang = 'en'): void
    {
        $lines = [
            $this->translator->t($lang, 'sub_required_title'),
            '',
            $this->translator->t($lang, 'sub_required_body'),
            '',
        ];

        foreach ($missingChannels as $ch) {
            $title = Validator::escapeHtml((string) ($ch['channel_title'] ?? $ch['channel_identifier'] ?? 'Channel'));
            $ident = Validator::escapeHtml((string) ($ch['channel_identifier'] ?? ''));
            $lines[] = "• <b>{$title}</b> ({$ident})";
        }

        $this->sendOrEdit(
            $chatId,
            $messageId,
            implode("\n", $lines),
            KeyboardBuilder::subscriptionPrompt($this->translator, $lang, $missingChannels)
        );
    }

    public function showMainMenu(array $user, int $chatId, ?int $messageId = null): void
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);
        $isAdmin = $this->config->isAdmin($userId);
        $unread = $this->logs->countUnreadForUser($userId);
        $accountCount = $this->accounts->countByUser($userId);
        $limit = $this->accountManager->getMaxAccountsLimit();

        $welcome = trim($this->settings->get('welcome_note', ''));
        if ($welcome === '' || $welcome === 'Authorized Telegram Account & Group Management Bot.') {
            $welcome = $this->translator->t($lang, 'default_welcome_note');
        }

        $name = trim((string) ($user['first_name'] ?? ''));
        if ($name === '') {
            $name = !empty($user['username']) ? '@' . (string) $user['username'] : 'User';
        }

        $text = $this->translator->t($lang, 'main_welcome', [
            'app_name' => Validator::escapeHtml($this->config->getAppName()),
            'name' => Validator::escapeHtml($name),
            'welcome_note' => Validator::escapeHtml($welcome),
            'count' => $accountCount,
            'limit' => $limit,
        ]);

        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::mainMenu($this->translator, $lang, $isAdmin, $unread));
    }

    private function showAccountsMenu(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $list = $this->accounts->listByUser($userId);
        $limit = $this->accountManager->getMaxAccountsLimit();

        $lines = [
            $this->translator->t($lang, 'accounts_title'),
            $this->translator->t($lang, 'accounts_count_line', ['count' => count($list), 'limit' => $limit]),
            '',
            $list === [] ? $this->translator->t($lang, 'accounts_empty') : $this->translator->t($lang, 'accounts_pick'),
        ];

        $this->sendOrEdit(
            $chatId,
            $messageId,
            implode("\n", $lines),
            KeyboardBuilder::accountsMenu($this->translator, $lang, $list)
        );
    }

    private function showAccountDetail(int $userId, int $accountId, int $chatId, ?int $messageId, string $lang): void
    {
        $acc = $this->accounts->findOwnedById($accountId, $userId);
        if ($acc === null) {
            $this->sendOrEdit(
                $chatId,
                $messageId,
                $this->translator->t($lang, 'account_not_found'),
                KeyboardBuilder::backToMain($this->translator, $lang)
            );
            return;
        }

        $statusLabel = $this->translateStatus((string) ($acc['status'] ?? 'unknown'), $lang);
        $na = $this->translator->t($lang, 'na');

        $text = $this->translator->t($lang, 'acc_detail_text', [
            'phone' => Validator::escapeHtml((string) $acc['phone_masked']),
            'display_name' => Validator::escapeHtml((string) ($acc['account_display_name'] ?: $na)),
            'username' => !empty($acc['account_username']) ? '@' . Validator::escapeHtml((string) $acc['account_username']) : $na,
            'status' => $statusLabel,
            'has_2fa' => !empty($acc['has_2fa']) ? $this->translator->t($lang, 'has_2fa_yes') : $this->translator->t($lang, 'has_2fa_no'),
            'connected_at' => Validator::escapeHtml((string) $acc['connected_at']),
            'last_checked' => Validator::escapeHtml((string) ($acc['last_checked_at'] ?: $this->translator->t($lang, 'never'))),
        ]);

        $this->sendOrEdit(
            $chatId,
            $messageId,
            $text,
            KeyboardBuilder::accountDetail($this->translator, $lang, $accountId, (string) $acc['status'])
        );
    }

    private function showGroupAccountPicker(int $userId, int $chatId, ?int $messageId, string $lang): void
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
                $this->translator->t($lang, 'grp_need_account'),
                KeyboardBuilder::accountsMenu($this->translator, $lang, $all)
            );
            return;
        }

        $this->sendOrEdit(
            $chatId,
            $messageId,
            $this->translator->t($lang, 'grp_select_account'),
            KeyboardBuilder::groupSelectAccount($this->translator, $lang, $authorized)
        );
    }

    private function showUserNotifications(int $userId, int $chatId, ?int $messageId, string $lang): void
    {
        $items = $this->logs->listUserNotifications($userId, 10);
        $this->logs->markUserNotificationsRead($userId);

        $lines = [$this->translator->t($lang, 'notifications_title'), ''];
        if ($items === []) {
            $lines[] = $this->translator->t($lang, 'notifications_empty');
        } else {
            foreach ($items as $item) {
                $lines[] = sprintf(
                    '• <code>%s</code> — %s',
                    Validator::escapeHtml((string) $item['created_at']),
                    Validator::escapeHtml((string) $item['message'])
                );
            }
        }

        $this->sendOrEdit($chatId, $messageId, implode("\n", $lines), KeyboardBuilder::backToMain($this->translator, $lang));
    }

    private function showUserInfo(array $user, int $chatId, ?int $messageId = null): void
    {
        $userId = (int) $user['telegram_id'];
        $lang = $this->langOf($user);
        $accountCount = $this->accounts->countByUser($userId);
        $limit = $this->accountManager->getMaxAccountsLimit();
        $subCheck = $this->channels->getLastSubscriptionCheck($userId);
        $subText = $subCheck === null
            ? $this->translator->t($lang, 'sub_status_not_checked')
            : (!empty($subCheck['all_subscribed'])
                ? $this->translator->t($lang, 'sub_status_verified')
                : $this->translator->t($lang, 'sub_status_pending'));

        $text = $this->translator->t($lang, 'profile_title', [
            'user_id' => $userId,
            'username' => !empty($user['username']) ? '@' . Validator::escapeHtml((string) $user['username']) : $this->translator->t($lang, 'na'),
            'role' => $this->config->isAdmin($userId) ? $this->translator->t($lang, 'role_admin') : $this->translator->t($lang, 'role_member'),
            'lang_name' => $this->translator->getLanguageName($lang),
            'count' => $accountCount,
            'limit' => $limit,
            'sub_status' => $subText,
            'created_at' => Validator::escapeHtml((string) $user['created_at']),
        ]);

        $this->sendOrEdit($chatId, $messageId, $text, KeyboardBuilder::backToMain($this->translator, $lang));
    }

    private function showHelp(int $chatId, ?int $messageId, string $lang): void
    {
        $this->sendOrEdit(
            $chatId,
            $messageId,
            $this->translator->t($lang, 'help_text'),
            KeyboardBuilder::backToMain($this->translator, $lang)
        );
    }

    private function translateStatus(string $status, string $lang): string
    {
        return match ($status) {
            'authorized' => $this->translator->t($lang, 'status_authorized_full'),
            'reauth_required' => $this->translator->t($lang, 'status_reauth_full'),
            'disconnected' => $this->translator->t($lang, 'status_disconnected_full'),
            default => $this->translator->t($lang, 'status_error_full'),
        };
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
