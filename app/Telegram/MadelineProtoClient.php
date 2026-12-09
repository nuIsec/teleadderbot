<?php
declare(strict_types=1);

namespace App\Telegram;

use App\Config\Config;
use App\Security\CryptoService;

/**
 * Official MTProto client adapter powered by danog/madelineproto.
 * Handles authorized phone + OTP + 2FA login, session health monitoring,
 * and authorized Group Manager actions without exposing server paths or secrets.
 */
final class MadelineProtoClient implements MtprotoClientInterface
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function beginPhoneLogin(string $sessionPath, string $phone): array
    {
        $api = $this->createApi($sessionPath);

        try {
            $self = $api->getSelf();
            if (is_array($self) && isset($self['id'])) {
                return [
                    'status' => 'already_authorized',
                    'account_telegram_id' => (int) $self['id'],
                    'username' => isset($self['username']) ? (string) $self['username'] : null,
                    'display_name' => $this->formatName($self),
                    'has_2fa' => $this->detect2faEnabled($api),
                ];
            }

            $sent = $api->phoneLogin($phone);
            $codeHash = is_array($sent) && isset($sent['phone_code_hash'])
                ? (string) $sent['phone_code_hash']
                : '';

            return [
                'status' => 'code_sent',
                'phone_code_hash' => $codeHash,
            ];
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->safeExceptionMessage($e, 'Unable to initiate Telegram authorization.'));
        }
    }

    public function completeCodeLogin(string $sessionPath, string $phone, string $phoneCodeHash, string $code): array
    {
        $api = $this->createApi($sessionPath);

        try {
            $res = $api->completePhoneLogin($code);
            if (is_array($res) && (($res['_'] ?? '') === 'account.password')) {
                return [
                    'status' => '2fa_required',
                ];
            }

            $self = $api->getSelf();
            if (!is_array($self) || !isset($self['id'])) {
                throw new \RuntimeException('Authorization did not complete.');
            }

            return [
                'status' => 'authorized',
                'account_telegram_id' => (int) $self['id'],
                'username' => isset($self['username']) ? (string) $self['username'] : null,
                'display_name' => $this->formatName($self),
                'has_2fa' => $this->detect2faEnabled($api),
            ];
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'SESSION_PASSWORD_NEEDED') !== false) {
                return ['status' => '2fa_required'];
            }
            throw new \RuntimeException($this->safeExceptionMessage($e, 'Verification code was rejected or expired.'));
        }
    }

    public function complete2faLogin(string $sessionPath, string $password): array
    {
        $api = $this->createApi($sessionPath);

        try {
            $api->complete2faLogin($password);
            $self = $api->getSelf();
            if (!is_array($self) || !isset($self['id'])) {
                throw new \RuntimeException('Two-factor authentication did not complete.');
            }

            return [
                'status' => 'authorized',
                'account_telegram_id' => (int) $self['id'],
                'username' => isset($self['username']) ? (string) $self['username'] : null,
                'display_name' => $this->formatName($self),
                'has_2fa' => true,
            ];
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->safeExceptionMessage($e, 'Two-factor authentication password is invalid.'));
        }
    }

    public function checkSession(string $sessionPath): array
    {
        if (!file_exists($sessionPath) && !is_dir($sessionPath)) {
            return [
                'status' => 'disconnected',
                'error_code' => 'SESSION_NOT_FOUND',
            ];
        }

        try {
            $api = $this->createApi($sessionPath);
            $self = $api->getSelf();

            if (!is_array($self) || !isset($self['id'])) {
                return [
                    'status' => 'reauth_required',
                    'error_code' => 'AUTH_KEY_UNREGISTERED',
                ];
            }

            return [
                'status' => 'authorized',
                'account_telegram_id' => (int) $self['id'],
                'username' => isset($self['username']) ? (string) $self['username'] : null,
                'display_name' => $this->formatName($self),
                'has_2fa' => $this->detect2faEnabled($api),
                'error_code' => null,
            ];
        } catch (\Throwable $e) {
            $msg = strtoupper($e->getMessage());
            $reauth = str_contains($msg, 'AUTH_KEY') || str_contains($msg, 'SESSION_REVOKED') || str_contains($msg, 'UNAUTHORIZED');
            return [
                'status' => $reauth ? 'reauth_required' : 'error',
                'error_code' => $reauth ? 'SESSION_EXPIRED' : 'CHECK_FAILED',
            ];
        }
    }

    public function logoutSession(string $sessionPath): bool
    {
        try {
            if (class_exists('\danog\MadelineProto\API') && $this->config->hasMtprotoCredentials() && (file_exists($sessionPath) || is_dir($sessionPath))) {
                $api = $this->createApi($sessionPath);
                $api->logout();
            }
        } catch (\Throwable) {
            // Continue local cleanup even if remote session was already revoked
        }

        $this->deleteSessionArtifacts($sessionPath);
        return true;
    }

    public function sendGroupAnnouncement(string $sessionPath, string $groupRef, string $message): array
    {
        $api = $this->requireAuthorizedApi($sessionPath);
        try {
            $info = $api->getInfo($groupRef);
            $title = (string) ($info['Chat']['title'] ?? $groupRef);
            $api->messages->sendMessage([
                'peer' => $groupRef,
                'message' => $message,
            ]);
            return ['title' => $title];
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->safeExceptionMessage($e, 'Failed to send announcement to the target group.'));
        }
    }

    public function banGroupMember(string $sessionPath, string $groupRef, string $memberRef): array
    {
        return $this->moderateMember($sessionPath, $groupRef, $memberRef, false);
    }

    public function unbanGroupMember(string $sessionPath, string $groupRef, string $memberRef): array
    {
        return $this->moderateMember($sessionPath, $groupRef, $memberRef, true);
    }

    public function exportGroupAdmins(string $sessionPath, string $groupRef): array
    {
        $api = $this->requireAuthorizedApi($sessionPath);
        try {
            $info = $api->getInfo($groupRef);
            $title = (string) ($info['Chat']['title'] ?? $groupRef);
            $response = $api->channels->getParticipants([
                'channel' => $groupRef,
                'filter' => ['_' => 'channelParticipantsAdmins'],
                'offset' => 0,
                'limit' => 200,
                'hash' => 0,
            ]);

            $records = [];
            foreach ($response['users'] ?? [] as $u) {
                if (!is_array($u) || !isset($u['id'])) {
                    continue;
                }
                $records[] = [
                    'user_id' => (int) $u['id'],
                    'username' => $u['username'] ?? null,
                    'first_name' => $u['first_name'] ?? null,
                    'last_name' => $u['last_name'] ?? null,
                    'is_bot' => !empty($u['bot']),
                ];
            }

            return [
                'group' => $title,
                'exported_at' => gmdate('c'),
                'scope' => 'administrators_only',
                'users' => $records,
            ];
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->safeExceptionMessage($e, 'Failed to export group administrators.'));
        }
    }

    public function createInviteLink(string $sessionPath, string $groupRef): array
    {
        $api = $this->requireAuthorizedApi($sessionPath);
        try {
            $info = $api->getInfo($groupRef);
            $title = (string) ($info['Chat']['title'] ?? $groupRef);
            $invite = $api->messages->exportChatInvite(['peer' => $groupRef]);
            $link = (string) ($invite['link'] ?? '');
            if ($link === '') {
                throw new \RuntimeException('No invite link returned by Telegram.');
            }
            return [
                'group_title' => $title,
                'link' => $link,
            ];
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->safeExceptionMessage($e, 'Failed to create an invitation link for this group.'));
        }
    }

    private function moderateMember(string $sessionPath, string $groupRef, string $memberRef, bool $unban): array
    {
        $api = $this->requireAuthorizedApi($sessionPath);
        try {
            $groupInfo = $api->getInfo($groupRef);
            $groupTitle = (string) ($groupInfo['Chat']['title'] ?? $groupRef);
            $targetPeer = ctype_digit($memberRef) ? (int) $memberRef : $memberRef;
            $userInfo = $api->getInfo($targetPeer);
            $u = $userInfo['User'] ?? [];
            $targetLabel = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
            if (!empty($u['username'])) {
                $targetLabel .= ($targetLabel !== '' ? ' ' : '') . '(@' . $u['username'] . ')';
            }
            if ($targetLabel === '') {
                $targetLabel = (string) $memberRef;
            }

            $rights = [
                '_' => 'chatBannedRights',
                'view_messages' => !$unban,
                'send_messages' => !$unban,
                'send_media' => !$unban,
                'send_stickers' => !$unban,
                'send_gifs' => !$unban,
                'send_games' => !$unban,
                'send_inline' => !$unban,
                'embed_links' => !$unban,
                'until_date' => 0,
            ];

            $api->channels->editBanned([
                'channel' => $groupRef,
                'participant' => $targetPeer,
                'banned_rights' => $rights,
            ]);

            return [
                'group_title' => $groupTitle,
                'target_label' => $targetLabel,
            ];
        } catch (\Throwable $e) {
            throw new \RuntimeException($this->safeExceptionMessage(
                $e,
                $unban ? 'Failed to unban the selected member.' : 'Failed to ban the selected member.'
            ));
        }
    }

    private function requireAuthorizedApi(string $sessionPath): object
    {
        $api = $this->createApi($sessionPath);
        $self = $api->getSelf();
        if (!is_array($self) || !isset($self['id'])) {
            throw new \RuntimeException('This Telegram account session requires reauthentication.');
        }
        return $api;
    }

    private function createApi(string $sessionPath): object
    {
        if (!class_exists('\danog\MadelineProto\API')) {
            throw new \RuntimeException('MTProto client library is not installed on the server.');
        }
        if (!$this->config->hasMtprotoCredentials()) {
            throw new \RuntimeException('Telegram API ID and API Hash are not configured.');
        }

        $dir = dirname($sessionPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $settings = new \danog\MadelineProto\Settings();
        $appInfo = new \danog\MadelineProto\Settings\AppInfo();
        $appInfo->setApiId((int) $this->config->getTelegramApiId());
        $appInfo->setApiHash($this->config->getTelegramApiHash());
        $settings->setAppInfo($appInfo);

        return new \danog\MadelineProto\API($sessionPath, $settings);
    }

    private function detect2faEnabled(object $api): bool
    {
        try {
            $pw = $api->account->getPassword();
            return is_array($pw) && !empty($pw['has_password']);
        } catch (\Throwable) {
            return false;
        }
    }

    private function formatName(array $self): string
    {
        $name = trim((string) ($self['first_name'] ?? '') . ' ' . (string) ($self['last_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        return !empty($self['username']) ? '@' . (string) $self['username'] : 'Telegram User';
    }

    private function deleteSessionArtifacts(string $sessionPath): void
    {
        if (is_file($sessionPath)) {
            @unlink($sessionPath);
        }
        if (is_dir($sessionPath)) {
            $items = @scandir($sessionPath);
            if (is_array($items)) {
                foreach ($items as $item) {
                    if ($item === '.' || $item === '..') {
                        continue;
                    }
                    $full = $sessionPath . DIRECTORY_SEPARATOR . $item;
                    if (is_dir($full)) {
                        $this->deleteSessionArtifacts($full);
                    } else {
                        @unlink($full);
                    }
                }
            }
            @rmdir($sessionPath);
        }
        foreach (['.lock', '.ipc', '.ipcState', '.safe.php'] as $suffix) {
            if (is_file($sessionPath . $suffix)) {
                @unlink($sessionPath . $suffix);
            }
        }
    }

    private function safeExceptionMessage(\Throwable $e, string $fallback): string
    {
        $msg = CryptoService::sanitizeError($e->getMessage());
        if ($msg === '' || str_contains($msg, '[INTERNAL_PATH]')) {
            return $fallback;
        }
        return mb_substr($msg, 0, 180);
    }
}
