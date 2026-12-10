<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\I18n\Translator;
use App\Logging\Logger;
use App\Repositories\AccountRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Security\CryptoService;
use App\Security\Validator;
use App\Telegram\MtprotoClientInterface;

/**
 * Manages authorized user Telegram account connections, multi-account limits,
 * 2FA-compatible login completion, and strict per-user ownership isolation.
 */
final class AccountManagerService
{
    private Config $config;
    private AccountRepository $accounts;
    private UserRepository $users;
    private SettingsRepository $settings;
    private CryptoService $crypto;
    private MtprotoClientInterface $mtproto;
    private NotificationService $notifications;
    private Logger $logger;
    private Translator $translator;

    public function __construct(
        Config $config,
        AccountRepository $accounts,
        UserRepository $users,
        SettingsRepository $settings,
        CryptoService $crypto,
        MtprotoClientInterface $mtproto,
        NotificationService $notifications,
        Logger $logger,
        Translator $translator
    ) {
        $this->config = $config;
        $this->accounts = $accounts;
        $this->users = $users;
        $this->settings = $settings;
        $this->crypto = $crypto;
        $this->mtproto = $mtproto;
        $this->notifications = $notifications;
        $this->logger = $logger;
        $this->translator = $translator;
    }

    public function getMaxAccountsLimit(): int
    {
        $configured = (int) $this->settings->get('max_accounts_per_user', (string) $this->config->getMaxAccountsPerUser());
        return max(1, $configured);
    }

    public function canAddAnotherAccount(int $userTelegramId, bool $isReconnect = false, string $lang = 'en'): array
    {
        if ($this->settings->get('allow_registrations', '1') !== '1' && !$isReconnect) {
            return ['allowed' => false, 'reason' => $this->translator->t($lang, 'err_registrations_paused')];
        }

        if ($isReconnect) {
            return ['allowed' => true, 'reason' => null];
        }

        $count = $this->accounts->countByUser($userTelegramId);
        $limit = $this->getMaxAccountsLimit();
        if ($count >= $limit) {
            return [
                'allowed' => false,
                'reason' => $this->translator->t($lang, 'err_max_accounts_reached', ['limit' => $limit]),
            ];
        }

        return ['allowed' => true, 'reason' => null];
    }

    public function startPhoneLogin(int $userTelegramId, string $rawPhone, ?int $reconnectAccountId = null, string $lang = 'en'): array
    {
        $phone = Validator::normalizePhone($rawPhone);
        if (!Validator::isValidPhone($phone)) {
            return [
                'ok' => false,
                'message' => $this->translator->t($lang, 'err_invalid_phone'),
            ];
        }

        $isReconnect = $reconnectAccountId !== null;
        $check = $this->canAddAnotherAccount($userTelegramId, $isReconnect, $lang);
        if (!$check['allowed']) {
            return ['ok' => false, 'message' => (string) $check['reason']];
        }

        $sessionRef = $this->crypto->generateSessionRef();
        if ($reconnectAccountId !== null) {
            $existing = $this->accounts->findOwnedById($reconnectAccountId, $userTelegramId);
            if ($existing === null) {
                return ['ok' => false, 'message' => $this->translator->t($lang, 'account_not_found_short')];
            }
            $sessionRef = (string) $existing['session_ref'];
        }

        $sessionPath = $this->buildSessionPath($sessionRef);

        try {
            $result = $this->mtproto->beginPhoneLogin($sessionPath, $phone);

            if (($result['status'] ?? '') === 'already_authorized') {
                $saved = $this->finalizeAccountRecord($userTelegramId, $phone, $sessionRef, $result);
                $this->users->clearConversationState($userTelegramId);
                return [
                    'ok' => true,
                    'status' => 'authorized',
                    'account' => $saved,
                ];
            }

            $this->users->setConversationState($userTelegramId, 'acc_awaiting_code', [
                'phone' => $phone,
                'session_ref' => $sessionRef,
                'phone_code_hash' => (string) ($result['phone_code_hash'] ?? ''),
            ]);

            $this->logger->logActivity($userTelegramId, 'account_auth_started', CryptoService::maskPhone($phone), 'info', 'Official login code requested.');

            return [
                'ok' => true,
                'status' => 'code_sent',
                'phone_masked' => CryptoService::maskPhone($phone),
            ];
        } catch (\Throwable $e) {
            $this->logger->logActivity($userTelegramId, 'account_auth_failed', CryptoService::maskPhone($phone), 'error', $e->getMessage());
            return [
                'ok' => false,
                'message' => CryptoService::sanitizeError($e->getMessage()),
            ];
        }
    }

    public function startReconnect(int $userTelegramId, int $accountId, string $lang = 'en'): array
    {
        $account = $this->accounts->findOwnedById($accountId, $userTelegramId);
        if ($account === null) {
            return ['ok' => false, 'message' => $this->translator->t($lang, 'account_not_found')];
        }

        $phone = $this->accounts->decryptPhone($account);
        return $this->startPhoneLogin($userTelegramId, $phone, $accountId, $lang);
    }

    public function submitVerificationCode(int $userTelegramId, array $statePayload, string $rawCode, string $lang = 'en'): array
    {
        $code = Validator::normalizeVerificationCode($rawCode);
        if (!Validator::isValidVerificationCode($code)) {
            return [
                'ok' => false,
                'message' => $this->translator->t($lang, 'err_invalid_code'),
            ];
        }

        $phone = (string) ($statePayload['phone'] ?? '');
        $sessionRef = (string) ($statePayload['session_ref'] ?? '');
        $phoneCodeHash = (string) ($statePayload['phone_code_hash'] ?? '');

        if ($phone === '' || $sessionRef === '') {
            $this->users->clearConversationState($userTelegramId);
            return ['ok' => false, 'message' => $this->translator->t($lang, 'err_auth_expired')];
        }

        $sessionPath = $this->buildSessionPath($sessionRef);

        try {
            $result = $this->mtproto->completeCodeLogin($sessionPath, $phone, $phoneCodeHash, $code);

            if (($result['status'] ?? '') === '2fa_required') {
                $this->users->setConversationState($userTelegramId, 'acc_awaiting_2fa', [
                    'phone' => $phone,
                    'session_ref' => $sessionRef,
                ]);
                return [
                    'ok' => true,
                    'status' => '2fa_required',
                    'phone_masked' => CryptoService::maskPhone($phone),
                ];
            }

            $saved = $this->finalizeAccountRecord($userTelegramId, $phone, $sessionRef, $result);
            $this->users->clearConversationState($userTelegramId);

            return [
                'ok' => true,
                'status' => 'authorized',
                'account' => $saved,
            ];
        } catch (\Throwable $e) {
            $this->logger->logActivity($userTelegramId, 'account_code_rejected', CryptoService::maskPhone($phone), 'warning', 'Verification code failed.');
            return [
                'ok' => false,
                'message' => CryptoService::sanitizeError($e->getMessage()),
            ];
        }
    }

    public function submitTwoFactorPassword(int $userTelegramId, array $statePayload, string $password, string $lang = 'en'): array
    {
        if (trim($password) === '') {
            return ['ok' => false, 'message' => $this->translator->t($lang, 'err_empty_2fa')];
        }

        $phone = (string) ($statePayload['phone'] ?? '');
        $sessionRef = (string) ($statePayload['session_ref'] ?? '');

        if ($phone === '' || $sessionRef === '') {
            $this->users->clearConversationState($userTelegramId);
            return ['ok' => false, 'message' => $this->translator->t($lang, 'err_auth_expired')];
        }

        $sessionPath = $this->buildSessionPath($sessionRef);

        try {
            $result = $this->mtproto->complete2faLogin($sessionPath, $password);
            $saved = $this->finalizeAccountRecord($userTelegramId, $phone, $sessionRef, $result);
            $this->users->clearConversationState($userTelegramId);

            return [
                'ok' => true,
                'status' => 'authorized',
                'account' => $saved,
            ];
        } catch (\Throwable $e) {
            $this->logger->logActivity($userTelegramId, 'account_2fa_rejected', CryptoService::maskPhone($phone), 'warning', '2FA verification failed.');
            return [
                'ok' => false,
                'message' => CryptoService::sanitizeError($e->getMessage()),
            ];
        }
    }

    public function checkSingleAccount(int $userTelegramId, int $accountId): ?array
    {
        $account = $this->accounts->findOwnedById($accountId, $userTelegramId);
        if ($account === null) {
            return null;
        }

        $sessionPath = $this->buildSessionPath((string) $account['session_ref']);
        $check = $this->mtproto->checkSession($sessionPath);
        $newStatus = (string) ($check['status'] ?? 'error');
        $has2fa = isset($check['has_2fa']) ? (bool) $check['has_2fa'] : null;
        $errCode = $check['error_code'] ?? null;

        $this->accounts->updateStatus($accountId, $userTelegramId, $newStatus, $has2fa, $errCode);
        $this->logger->logActivity($userTelegramId, 'account_status_checked', (string) $account['phone_masked'], 'info', "Status: {$newStatus}");

        return $this->accounts->findOwnedById($accountId, $userTelegramId);
    }

    public function removeOwnedAccount(int $userTelegramId, int $accountId, string $lang = 'en'): array
    {
        $account = $this->accounts->findOwnedById($accountId, $userTelegramId);
        if ($account === null) {
            return ['ok' => false, 'message' => $this->translator->t($lang, 'account_not_found')];
        }

        $sessionPath = $this->buildSessionPath((string) $account['session_ref']);
        $this->mtproto->logoutSession($sessionPath);
        $this->accounts->deleteOwned($accountId, $userTelegramId);

        $masked = (string) $account['phone_masked'];
        $this->notifications->notifyUserAccountRemoved($userTelegramId, $masked);
        $this->logger->logActivity($userTelegramId, 'account_removed', $masked, 'info', 'Account disconnected and removed by owner.');

        return ['ok' => true, 'phone_masked' => $masked];
    }

    public function getSessionPathForOwnedAccount(array $account): string
    {
        return $this->buildSessionPath((string) $account['session_ref']);
    }

    private function finalizeAccountRecord(int $userTelegramId, string $phone, string $sessionRef, array $authResult): array
    {
        $saved = $this->accounts->createOrUpdateConnected(
            $userTelegramId,
            $phone,
            $sessionRef,
            isset($authResult['account_telegram_id']) ? (int) $authResult['account_telegram_id'] : null,
            $authResult['username'] ?? null,
            $authResult['display_name'] ?? null,
            !empty($authResult['has_2fa'])
        );

        $user = $this->users->findByTelegramId($userTelegramId);
        $ownerUsername = $user['username'] ?? null;
        $masked = (string) $saved['phone_masked'];

        $this->notifications->notifyAccountConnected(
            $userTelegramId,
            is_string($ownerUsername) ? $ownerUsername : null,
            $masked,
            (int) $saved['id']
        );

        $this->logger->logActivity($userTelegramId, 'account_connected', $masked, 'success', 'Authorized Telegram account connected.');

        return $saved;
    }

    private function buildSessionPath(string $sessionRef): string
    {
        $safeRef = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionRef) ?: 'default';
        $base = $this->config->getStoragePath('sessions_path');
        return $base . DIRECTORY_SEPARATOR . $safeRef . '.madeline';
    }
}
