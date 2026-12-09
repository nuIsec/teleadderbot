<?php
declare(strict_types=1);

namespace App\Telegram;

use App\Config\Config;
use App\Security\CryptoService;

/**
 * Telegram Bot API cURL client with secret-safe error handling.
 */
final class BotApiClient implements BotApiInterface
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
    {
        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        return $this->request('sendMessage', $payload);
    }

    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
    {
        $payload = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => true,
        ];
        if ($replyMarkup !== null) {
            $payload['reply_markup'] = $replyMarkup;
        }
        return $this->request('editMessageText', $payload);
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): array
    {
        $payload = [
            'callback_query_id' => $callbackQueryId,
            'show_alert' => $showAlert,
        ];
        if ($text !== null && $text !== '') {
            $payload['text'] = mb_substr($text, 0, 190);
        }
        return $this->request('answerCallbackQuery', $payload);
    }

    public function getChatMember(int|string $chatId, int $userId): array
    {
        return $this->request('getChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function getChat(int|string $chatId): array
    {
        return $this->request('getChat', [
            'chat_id' => $chatId,
        ]);
    }

    public function sendDocument(int|string $chatId, string $filePath, string $filename, ?string $caption = null): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return ['ok' => false, 'description' => 'Export file is unavailable.'];
        }

        $fields = [
            'chat_id' => (string) $chatId,
            'document' => new \CURLFile($filePath, 'application/json', $filename),
        ];
        if ($caption !== null && $caption !== '') {
            $fields['caption'] = $caption;
        }

        return $this->requestMultipart('sendDocument', $fields);
    }

    public function setWebhook(string $url, ?string $secretToken = null, array $allowedUpdates = ['message', 'callback_query']): array
    {
        $payload = [
            'url' => $url,
            'allowed_updates' => $allowedUpdates,
        ];
        if ($secretToken !== null && $secretToken !== '') {
            $payload['secret_token'] = $secretToken;
        }
        return $this->request('setWebhook', $payload);
    }

    public function deleteWebhook(bool $dropPendingUpdates = false): array
    {
        return $this->request('deleteWebhook', [
            'drop_pending_updates' => $dropPendingUpdates,
        ]);
    }

    public function getWebhookInfo(): array
    {
        return $this->request('getWebhookInfo', []);
    }

    public function getUpdates(int $offset = 0, int $timeout = 25): array
    {
        return $this->request('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => ['message', 'callback_query'],
        ], $timeout + 10);
    }

    private function endpoint(string $method): string
    {
        if (!$this->config->hasBotToken()) {
            throw new \RuntimeException('Telegram bot token is not configured.');
        }
        return $this->config->getApiBaseUrl() . '/bot' . $this->config->getBotToken() . '/' . $method;
    }

    private function request(string $method, array $payload, ?int $timeoutOverride = null): array
    {
        $ch = curl_init($this->endpoint($method));
        if ($ch === false) {
            return ['ok' => false, 'description' => 'Unable to initialize HTTP client.'];
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timeout = $timeoutOverride ?? $this->config->getRequestTimeout();

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $json !== false ? $json : '{}',
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return [
                'ok' => false,
                'description' => CryptoService::sanitizeError($curlErr ?: 'Telegram API request failed.'),
            ];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'description' => 'Invalid response from Telegram Bot API.'];
        }

        return $decoded;
    }

    private function requestMultipart(string $method, array $fields): array
    {
        $ch = curl_init($this->endpoint($method));
        if ($ch === false) {
            return ['ok' => false, 'description' => 'Unable to initialize HTTP client.'];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => max(30, $this->config->getRequestTimeout()),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return [
                'ok' => false,
                'description' => CryptoService::sanitizeError($curlErr ?: 'Telegram file upload failed.'),
            ];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : ['ok' => false, 'description' => 'Invalid response from Telegram Bot API.'];
    }
}
