<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Security\CryptoService;
use PDO;

final class AccountRepository
{
    private PDO $pdo;
    private CryptoService $crypto;

    public function __construct(PDO $pdo, CryptoService $crypto)
    {
        $this->pdo = $pdo;
        $this->crypto = $crypto;
    }

    public function createOrUpdateConnected(
        int $userTelegramId,
        string $phone,
        string $sessionRef,
        ?int $accountTelegramId,
        ?string $accountUsername,
        ?string $accountDisplayName,
        bool $has2fa
    ): array {
        $phoneHash = $this->crypto->blindHash($phone);
        $phoneEnc = $this->crypto->encrypt($phone);
        $phoneMasked = CryptoService::maskPhone($phone);
        $sessionKeyHash = $this->crypto->blindHash($sessionRef);
        $now = gmdate('Y-m-d H:i:s');

        $existing = $this->findByUserAndPhoneHash($userTelegramId, $phoneHash);

        if ($existing !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE telegram_accounts
                 SET phone_masked = :masked,
                     phone_enc = :enc,
                     account_telegram_id = :acc_id,
                     account_username = :acc_user,
                     account_display_name = :acc_name,
                     session_ref = :sref,
                     session_key_hash = :skhash,
                     status = :status,
                     has_2fa = :has2fa,
                     last_error_code = NULL,
                     last_checked_at = :checked,
                     connected_at = :connected,
                     updated_at = :updated
                 WHERE id = :id AND user_telegram_id = :uid'
            );
            $stmt->execute([
                ':masked' => $phoneMasked,
                ':enc' => $phoneEnc,
                ':acc_id' => $accountTelegramId,
                ':acc_user' => $accountUsername,
                ':acc_name' => $accountDisplayName,
                ':sref' => $sessionRef,
                ':skhash' => $sessionKeyHash,
                ':status' => 'authorized',
                ':has2fa' => $has2fa ? 1 : 0,
                ':checked' => $now,
                ':connected' => $now,
                ':updated' => $now,
                ':id' => (int) $existing['id'],
                ':uid' => $userTelegramId,
            ]);
            return $this->findOwnedById((int) $existing['id'], $userTelegramId) ?? [];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO telegram_accounts (
                user_telegram_id, phone_masked, phone_hash, phone_enc,
                account_telegram_id, account_username, account_display_name,
                session_ref, session_key_hash, status, has_2fa,
                last_error_code, last_checked_at, connected_at, updated_at
             ) VALUES (
                :uid, :masked, :phash, :penc,
                :acc_id, :acc_user, :acc_name,
                :sref, :skhash, :status, :has2fa,
                NULL, :checked, :connected, :updated
             )'
        );
        $stmt->execute([
            ':uid' => $userTelegramId,
            ':masked' => $phoneMasked,
            ':phash' => $phoneHash,
            ':penc' => $phoneEnc,
            ':acc_id' => $accountTelegramId,
            ':acc_user' => $accountUsername,
            ':acc_name' => $accountDisplayName,
            ':sref' => $sessionRef,
            ':skhash' => $sessionKeyHash,
            ':status' => 'authorized',
            ':has2fa' => $has2fa ? 1 : 0,
            ':checked' => $now,
            ':connected' => $now,
            ':updated' => $now,
        ]);

        $id = (int) $this->pdo->lastInsertId();
        return $this->findOwnedById($id, $userTelegramId) ?? [];
    }

    public function findByUserAndPhoneHash(int $userTelegramId, string $phoneHash): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM telegram_accounts WHERE user_telegram_id = :uid AND phone_hash = :phash LIMIT 1'
        );
        $stmt->execute([':uid' => $userTelegramId, ':phash' => $phoneHash]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function findOwnedById(int $accountId, int $userTelegramId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM telegram_accounts WHERE id = :id AND user_telegram_id = :uid LIMIT 1'
        );
        $stmt->execute([':id' => $accountId, ':uid' => $userTelegramId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return array[]
     */
    public function listByUser(int $userTelegramId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_telegram_id, phone_masked, account_telegram_id, account_username,
                    account_display_name, session_ref, status, has_2fa, last_error_code,
                    last_checked_at, connected_at, updated_at
             FROM telegram_accounts
             WHERE user_telegram_id = :uid
             ORDER BY id ASC'
        );
        $stmt->execute([':uid' => $userTelegramId]);
        return $stmt->fetchAll();
    }

    public function countByUser(int $userTelegramId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM telegram_accounts WHERE user_telegram_id = :uid');
        $stmt->execute([':uid' => $userTelegramId]);
        return (int) $stmt->fetchColumn();
    }

    public function decryptPhone(array $account): string
    {
        return $this->crypto->decrypt((string) ($account['phone_enc'] ?? ''));
    }

    public function updateStatus(
        int $accountId,
        int $userTelegramId,
        string $status,
        ?bool $has2fa = null,
        ?string $errorCode = null
    ): void {
        $now = gmdate('Y-m-d H:i:s');
        if ($has2fa !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE telegram_accounts
                 SET status = :status,
                     has_2fa = :has2fa,
                     last_error_code = :err,
                     last_checked_at = :checked,
                     updated_at = :updated
                 WHERE id = :id AND user_telegram_id = :uid'
            );
            $stmt->execute([
                ':status' => $status,
                ':has2fa' => $has2fa ? 1 : 0,
                ':err' => $errorCode,
                ':checked' => $now,
                ':updated' => $now,
                ':id' => $accountId,
                ':uid' => $userTelegramId,
            ]);
            return;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE telegram_accounts
             SET status = :status,
                 last_error_code = :err,
                 last_checked_at = :checked,
                 updated_at = :updated
             WHERE id = :id AND user_telegram_id = :uid'
        );
        $stmt->execute([
            ':status' => $status,
            ':err' => $errorCode,
            ':checked' => $now,
            ':updated' => $now,
            ':id' => $accountId,
            ':uid' => $userTelegramId,
        ]);
    }

    public function deleteOwned(int $accountId, int $userTelegramId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM telegram_accounts WHERE id = :id AND user_telegram_id = :uid');
        $stmt->execute([':id' => $accountId, ':uid' => $userTelegramId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return array[]
     */
    public function listAllForMonitoring(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, user_telegram_id, phone_masked, session_ref, status, has_2fa, last_checked_at
             FROM telegram_accounts
             ORDER BY id ASC'
        );
        return $stmt->fetchAll();
    }

    /**
     * @return array[]
     */
    public function listRecentForAdmin(int $limit = 15, int $offset = 0): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.user_telegram_id, u.username AS owner_username, a.phone_masked,
                    a.account_username, a.status, a.has_2fa, a.connected_at, a.last_checked_at
             FROM telegram_accounts a
             LEFT JOIN users u ON u.telegram_id = a.user_telegram_id
             ORDER BY a.connected_at DESC
             LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getStatusStatistics(): array
    {
        $stmt = $this->pdo->query(
            'SELECT status, COUNT(*) AS total FROM telegram_accounts GROUP BY status'
        );
        $stats = [
            'total' => 0,
            'authorized' => 0,
            'reauth_required' => 0,
            'disconnected' => 0,
            'error' => 0,
        ];
        foreach ($stmt->fetchAll() as $row) {
            $status = (string) $row['status'];
            $count = (int) $row['total'];
            $stats['total'] += $count;
            if (array_key_exists($status, $stats)) {
                $stats[$status] = $count;
            }
        }
        return $stats;
    }
}
