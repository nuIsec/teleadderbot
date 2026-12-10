<?php
declare(strict_types=1);

namespace App\Bot;

use App\Config\Config;
use App\I18n\Translator;
use App\Logging\Logger;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Services\SubscriptionService;
use App\Telegram\BotApiInterface;

/**
 * Central Telegram Bot update dispatcher.
 * Enforces user registration, language preference, block checks, maintenance mode,
 * mandatory channel subscription gates, and safe exception isolation.
 */
final class UpdateRouter
{
    private Config $config;
    private BotApiInterface $botApi;
    private UserRepository $users;
    private SettingsRepository $settings;
    private SubscriptionService $subscriptionService;
    private UserHandler $userHandler;
    private AdminHandler $adminHandler;
    private Logger $logger;
    private Translator $translator;

    public function __construct(
        Config $config,
        BotApiInterface $botApi,
        UserRepository $users,
        SettingsRepository $settings,
        SubscriptionService $subscriptionService,
        UserHandler $userHandler,
        AdminHandler $adminHandler,
        Logger $logger,
        Translator $translator
    ) {
        $this->config = $config;
        $this->botApi = $botApi;
        $this->users = $users;
        $this->settings = $settings;
        $this->subscriptionService = $subscriptionService;
        $this->userHandler = $userHandler;
        $this->adminHandler = $adminHandler;
        $this->logger = $logger;
        $this->translator = $translator;
    }

    public function handleUpdate(array $update): void
    {
        try {
            if (isset($update['callback_query']) && is_array($update['callback_query'])) {
                $this->dispatchCallback($update['callback_query']);
                return;
            }

            if (isset($update['message']) && is_array($update['message'])) {
                $this->dispatchMessage($update['message']);
                return;
            }
        } catch (\Throwable $e) {
            $this->logger->writeToFile('error', 'Update handling failed: ' . $e->getMessage());
        }
    }

    private function dispatchCallback(array $cb): void
    {
        $from = $cb['from'] ?? null;
        $message = $cb['message'] ?? null;
        if (!is_array($from) || !is_array($message) || !isset($from['id'])) {
            return;
        }

        $chatType = (string) ($message['chat']['type'] ?? 'private');
        if ($chatType !== 'private') {
            return;
        }

        $userId = (int) $from['id'];
        $chatId = (int) $message['chat']['id'];
        $messageId = (int) ($message['message_id'] ?? 0);
        $callbackId = (string) ($cb['id'] ?? '');
        $data = trim((string) ($cb['data'] ?? ''));

        $user = $this->upsertUser($from);
        $lang = Translator::normalizeLanguage($user['language'] ?? $this->config->getDefaultLanguage());

        if (!empty($user['is_blocked'])) {
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'user_blocked_cb'), true);
            return;
        }

        $isAdmin = $this->config->isAdmin($userId);

        if (!$isAdmin && $this->settings->get('maintenance_mode', '0') === '1') {
            $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'maintenance_cb'), true);
            return;
        }

        if (str_starts_with($data, 'admin:')) {
            $this->adminHandler->handleCallback($user, $chatId, $messageId, $callbackId, $data);
            return;
        }

        // Allow language switching even before channel subscription is verified
        $isLanguageCallback = ($data === 'menu:lang' || str_starts_with($data, 'lang:set:'));

        if (!$isAdmin && $data !== 'sub:verify' && !$isLanguageCallback) {
            $subCheck = $this->subscriptionService->verifyUserSubscription($userId);
            if (!$subCheck['subscribed']) {
                $this->botApi->answerCallbackQuery($callbackId, $this->translator->t($lang, 'sub_missing_toast'), true);
                $this->userHandler->showSubscriptionRequired($chatId, $subCheck['missing'], $messageId, $lang);
                return;
            }
        }

        $this->userHandler->handleCallback($user, $chatId, $messageId, $callbackId, $data);
    }

    private function dispatchMessage(array $msg): void
    {
        $from = $msg['from'] ?? null;
        $chat = $msg['chat'] ?? null;
        if (!is_array($from) || !is_array($chat) || !isset($from['id'], $chat['id'])) {
            return;
        }

        if (($chat['type'] ?? '') !== 'private') {
            return;
        }

        $userId = (int) $from['id'];
        $chatId = (int) $chat['id'];
        $text = isset($msg['text']) ? trim((string) $msg['text']) : '';

        if ($text === '') {
            return;
        }

        $user = $this->upsertUser($from);
        $lang = Translator::normalizeLanguage($user['language'] ?? $this->config->getDefaultLanguage());

        if (!empty($user['is_blocked'])) {
            $this->botApi->sendMessage($chatId, $this->translator->t($lang, 'user_blocked_msg'));
            return;
        }

        $isAdmin = $this->config->isAdmin($userId);
        if (!$isAdmin && $this->settings->get('maintenance_mode', '0') === '1') {
            $this->botApi->sendMessage($chatId, $this->translator->t($lang, 'maintenance_msg'));
            return;
        }

        $command = $this->extractCommand($text);
        if ($command === '/admin') {
            $this->adminHandler->handleAdminCommand($user, $chatId);
            return;
        }

        if ($command === '/lang' || $command === '/language') {
            $this->userHandler->showLanguageSelector($user, $chatId);
            return;
        }

        if (!$isAdmin) {
            $subCheck = $this->subscriptionService->verifyUserSubscription($userId);
            if (!$subCheck['subscribed']) {
                $this->users->clearConversationState($userId);
                $this->userHandler->showSubscriptionRequired($chatId, $subCheck['missing'], null, $lang);
                return;
            }
        }

        if ($command !== null) {
            $this->userHandler->handleCommand($user, $chatId, $command);
            return;
        }

        if ($this->adminHandler->handleTextState($user, $chatId, $text)) {
            return;
        }

        if ($this->userHandler->handleTextState($user, $chatId, $text)) {
            return;
        }

        $this->userHandler->showMainMenu($user, $chatId);
    }

    private function upsertUser(array $from): array
    {
        $userId = (int) $from['id'];
        $role = $this->config->isAdmin($userId) ? 'admin' : 'user';
        // Default language is English ('en') per project configuration
        $defaultLang = $this->config->getDefaultLanguage();

        return $this->users->upsertFromTelegram(
            $userId,
            isset($from['username']) ? (string) $from['username'] : null,
            isset($from['first_name']) ? (string) $from['first_name'] : null,
            isset($from['last_name']) ? (string) $from['last_name'] : null,
            $role,
            $defaultLang
        );
    }

    private function extractCommand(string $text): ?string
    {
        if (!str_starts_with($text, '/')) {
            return null;
        }
        $firstToken = preg_split('/\s+/', $text, 2)[0] ?? '';
        $base = explode('@', $firstToken, 2)[0];
        return strtolower($base);
    }
}
