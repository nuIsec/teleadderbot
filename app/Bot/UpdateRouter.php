<?php
declare(strict_types=1);

namespace App\Bot;

use App\Config\Config;
use App\Logging\Logger;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Services\SubscriptionService;
use App\Telegram\BotApiInterface;

/**
 * Central Telegram Bot update dispatcher.
 * Enforces user registration, block checks, maintenance mode, mandatory channel
 * subscription gates, and safe exception isolation.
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

    public function __construct(
        Config $config,
        BotApiInterface $botApi,
        UserRepository $users,
        SettingsRepository $settings,
        SubscriptionService $subscriptionService,
        UserHandler $userHandler,
        AdminHandler $adminHandler,
        Logger $logger
    ) {
        $this->config = $config;
        $this->botApi = $botApi;
        $this->users = $users;
        $this->settings = $settings;
        $this->subscriptionService = $subscriptionService;
        $this->userHandler = $userHandler;
        $this->adminHandler = $adminHandler;
        $this->logger = $logger;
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
        if (!empty($user['is_blocked'])) {
            $this->botApi->answerCallbackQuery($callbackId, 'Your access to this bot has been restricted.', true);
            return;
        }

        $isAdmin = $this->config->isAdmin($userId);

        if (!$isAdmin && $this->settings->get('maintenance_mode', '0') === '1') {
            $this->botApi->answerCallbackQuery($callbackId, 'The bot is currently undergoing maintenance. Please try again later.', true);
            return;
        }

        if (str_starts_with($data, 'admin:')) {
            $this->adminHandler->handleCallback($user, $chatId, $messageId, $callbackId, $data);
            return;
        }

        // Enforce mandatory channel subscription before regular features (except sub:verify itself)
        if (!$isAdmin && $data !== 'sub:verify') {
            $subCheck = $this->subscriptionService->verifyUserSubscription($userId);
            if (!$subCheck['subscribed']) {
                $this->botApi->answerCallbackQuery($callbackId, 'Please subscribe to all required channels first.', true);
                $this->userHandler->showSubscriptionRequired($chatId, $subCheck['missing'], $messageId);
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
        if (!empty($user['is_blocked'])) {
            $this->botApi->sendMessage($chatId, 'Your access to this bot has been restricted by an administrator.');
            return;
        }

        $isAdmin = $this->config->isAdmin($userId);
        if (!$isAdmin && $this->settings->get('maintenance_mode', '0') === '1') {
            $this->botApi->sendMessage($chatId, 'The bot is currently under maintenance. Please check back later.');
            return;
        }

        $command = $this->extractCommand($text);
        if ($command === '/admin') {
            $this->adminHandler->handleAdminCommand($user, $chatId);
            return;
        }

        // Enforce mandatory channel subscription for non-admin users
        if (!$isAdmin) {
            $subCheck = $this->subscriptionService->verifyUserSubscription($userId);
            if (!$subCheck['subscribed']) {
                $this->users->clearConversationState($userId);
                $this->userHandler->showSubscriptionRequired($chatId, $subCheck['missing']);
                return;
            }
        }

        if ($command !== null) {
            $this->userHandler->handleCommand($user, $chatId, $command);
            return;
        }

        // Handle active multi-step states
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

        return $this->users->upsertFromTelegram(
            $userId,
            isset($from['username']) ? (string) $from['username'] : null,
            isset($from['first_name']) ? (string) $from['first_name'] : null,
            isset($from['last_name']) ? (string) $from['last_name'] : null,
            $role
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
