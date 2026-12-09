<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Logging\Logger;
use App\Repositories\AccountRepository;
use App\Telegram\MtprotoClientInterface;

/**
 * Monitors authorized account connection health and notifies owners when
 * sessions disconnect or expire. Never reads private conversations or auth codes.
 */
final class AccountMonitorService
{
    private Config $config;
    private AccountRepository $accounts;
    private MtprotoClientInterface $mtproto;
    private NotificationService $notifications;
    private Logger $logger;

    public function __construct(
        Config $config,
        AccountRepository $accounts,
        MtprotoClientInterface $mtproto,
        NotificationService $notifications,
        Logger $logger
    ) {
        $this->config = $config;
        $this->accounts = $accounts;
        $this->mtproto = $mtproto;
        $this->notifications = $notifications;
        $this->logger = $logger;
    }

    /**
     * @return array{checked:int,healthy:int,reauth_needed:int,errors:int}
     */
    public function monitorAll(): array
    {
        $all = $this->accounts->listAllForMonitoring();
        $summary = [
            'checked' => 0,
            'healthy' => 0,
            'reauth_needed' => 0,
            'errors' => 0,
        ];

        $base = $this->config->getStoragePath('sessions_path');

        foreach ($all as $acc) {
            $summary['checked']++;
            $accountId = (int) $acc['id'];
            $userId = (int) $acc['user_telegram_id'];
            $previousStatus = (string) $acc['status'];
            $masked = (string) $acc['phone_masked'];
            $safeRef = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $acc['session_ref']) ?: 'default';
            $sessionPath = $base . DIRECTORY_SEPARATOR . $safeRef . '.madeline';

            $result = $this->mtproto->checkSession($sessionPath);
            $newStatus = (string) ($result['status'] ?? 'error');
            $has2fa = isset($result['has_2fa']) ? (bool) $result['has_2fa'] : null;
            $errorCode = $result['error_code'] ?? null;

            $this->accounts->updateStatus($accountId, $userId, $newStatus, $has2fa, $errorCode);

            if ($newStatus === 'authorized') {
                $summary['healthy']++;
            } elseif (in_array($newStatus, ['reauth_required', 'disconnected'], true)) {
                $summary['reauth_needed']++;
                if ($previousStatus === 'authorized') {
                    $reason = $newStatus === 'disconnected'
                        ? 'Session disconnected'
                        : 'Authorization expired or revoked';
                    $this->notifications->notifyUserReauthRequired($userId, $accountId, $masked, $reason);
                    $this->logger->logActivity($userId, 'session_monitor_alert', $masked, 'warning', $reason);
                }
            } else {
                $summary['errors']++;
            }
        }

        $this->logger->logActivity(
            null,
            'monitor_run',
            null,
            'info',
            sprintf(
                'Checked %d accounts: %d healthy, %d reauth_needed, %d errors.',
                $summary['checked'],
                $summary['healthy'],
                $summary['reauth_needed'],
                $summary['errors']
            )
        );

        return $summary;
    }

    /**
     * Checks all accounts belonging to a single user.
     *
     * @return array[]
     */
    public function monitorUserAccounts(int $userTelegramId): array
    {
        $userAccounts = $this->accounts->listByUser($userTelegramId);
        $base = $this->config->getStoragePath('sessions_path');

        foreach ($userAccounts as $acc) {
            $accountId = (int) $acc['id'];
            $previousStatus = (string) $acc['status'];
            $safeRef = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $acc['session_ref']) ?: 'default';
            $sessionPath = $base . DIRECTORY_SEPARATOR . $safeRef . '.madeline';

            $result = $this->mtproto->checkSession($sessionPath);
            $newStatus = (string) ($result['status'] ?? 'error');
            $has2fa = isset($result['has_2fa']) ? (bool) $result['has_2fa'] : null;
            $errorCode = $result['error_code'] ?? null;

            $this->accounts->updateStatus($accountId, $userTelegramId, $newStatus, $has2fa, $errorCode);

            if ($previousStatus === 'authorized' && in_array($newStatus, ['reauth_required', 'disconnected'], true)) {
                $this->notifications->notifyUserReauthRequired(
                    $userTelegramId,
                    $accountId,
                    (string) $acc['phone_masked'],
                    'Session requires reauthentication'
                );
            }
        }

        return $this->accounts->listByUser($userTelegramId);
    }
}
