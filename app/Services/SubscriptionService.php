<?php
declare(strict_types=1);

namespace App\Services;

use App\Logging\Logger;
use App\Repositories\ChannelRepository;
use App\Telegram\BotApiInterface;

/**
 * Verifies mandatory Telegram channel subscriptions via Bot API getChatMember.
 */
final class SubscriptionService
{
    private BotApiInterface $botApi;
    private ChannelRepository $channels;
    private Logger $logger;

    public function __construct(BotApiInterface $botApi, ChannelRepository $channels, Logger $logger)
    {
        $this->botApi = $botApi;
        $this->channels = $channels;
        $this->logger = $logger;
    }

    /**
     * @return array{subscribed:bool,missing:array<int,array<string,mixed>>,all_channels:array<int,array<string,mixed>>}
     */
    public function verifyUserSubscription(int $userTelegramId): array
    {
        $activeChannels = $this->channels->listActive();
        if ($activeChannels === []) {
            $this->channels->recordSubscriptionCheck($userTelegramId, true);
            return [
                'subscribed' => true,
                'missing' => [],
                'all_channels' => [],
            ];
        }

        $missing = [];
        foreach ($activeChannels as $channel) {
            $ident = (string) $channel['channel_identifier'];
            if (!$this->isMemberOfChannel($ident, $userTelegramId)) {
                $missing[] = $channel;
            }
        }

        $allSubscribed = ($missing === []);
        $this->channels->recordSubscriptionCheck($userTelegramId, $allSubscribed);

        $this->logger->logActivity(
            $userTelegramId,
            'subscription_check',
            null,
            $allSubscribed ? 'success' : 'warning',
            $allSubscribed ? 'All mandatory channels verified.' : sprintf('%d mandatory channel(s) missing.', count($missing))
        );

        return [
            'subscribed' => $allSubscribed,
            'missing' => $missing,
            'all_channels' => $activeChannels,
        ];
    }

    private function isMemberOfChannel(string $channelIdentifier, int $userTelegramId): bool
    {
        $resp = $this->botApi->getChatMember($channelIdentifier, $userTelegramId);
        if (empty($resp['ok']) || !isset($resp['result']) || !is_array($resp['result'])) {
            return false;
        }

        $status = (string) ($resp['result']['status'] ?? '');
        if (in_array($status, ['creator', 'administrator', 'member'], true)) {
            return true;
        }

        if ($status === 'restricted' && !empty($resp['result']['is_member'])) {
            return true;
        }

        return false;
    }
}
