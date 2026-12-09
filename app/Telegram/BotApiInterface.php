<?php
declare(strict_types=1);

namespace App\Telegram;

interface BotApiInterface
{
    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array;

    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array;

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): array;

    public function getChatMember(int|string $chatId, int $userId): array;

    public function getChat(int|string $chatId): array;

    public function sendDocument(int|string $chatId, string $filePath, string $filename, ?string $caption = null): array;

    public function setWebhook(string $url, ?string $secretToken = null, array $allowedUpdates = ['message', 'callback_query']): array;

    public function deleteWebhook(bool $dropPendingUpdates = false): array;

    public function getWebhookInfo(): array;

    public function getUpdates(int $offset = 0, int $timeout = 25): array;
}
