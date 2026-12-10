<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\I18n\Translator;
use App\Logging\Logger;
use App\Repositories\AccountRepository;
use App\Security\CryptoService;
use App\Security\Validator;
use App\Telegram\BotApiInterface;
use App\Telegram\MtprotoClientInterface;

/**
 * Implements the Group Manager workflows converted from the reference repository:
 * 1. Send a single group announcement
 * 2. Ban one member (with confirmation)
 * 3. Unban one member (with confirmation)
 * 4. Export group administrators roster to JSON
 * 5. Create an opt-in invitation link
 */
final class GroupManagerService
{
    private Config $config;
    private AccountRepository $accounts;
    private AccountManagerService $accountManager;
    private MtprotoClientInterface $mtproto;
    private BotApiInterface $botApi;
    private Logger $logger;
    private Translator $translator;

    public function __construct(
        Config $config,
        AccountRepository $accounts,
        AccountManagerService $accountManager,
        MtprotoClientInterface $mtproto,
        BotApiInterface $botApi,
        Logger $logger,
        Translator $translator
    ) {
        $this->config = $config;
        $this->accounts = $accounts;
        $this->accountManager = $accountManager;
        $this->mtproto = $mtproto;
        $this->botApi = $botApi;
        $this->logger = $logger;
        $this->translator = $translator;
    }

    public function executeConfirmedOperation(int $userTelegramId, array $payload, string $lang = 'en'): array
    {
        $accountId = (int) ($payload['account_id'] ?? 0);
        $op = (string) ($payload['operation'] ?? '');
        $groupRef = trim((string) ($payload['group_ref'] ?? ''));

        $account = $this->accounts->findOwnedById($accountId, $userTelegramId);
        if ($account === null) {
            return ['ok' => false, 'message' => $this->translator->t($lang, 'account_not_found')];
        }
        if (($account['status'] ?? '') !== 'authorized') {
            return ['ok' => false, 'message' => $this->translator->t($lang, 'grp_unavailable')];
        }
        if (!Validator::isValidGroupRef($groupRef)) {
            return ['ok' => false, 'message' => $this->translator->t($lang, 'grp_invalid_target')];
        }

        $sessionPath = $this->accountManager->getSessionPathForOwnedAccount($account);

        try {
            switch ($op) {
                case 'announce':
                    $message = trim((string) ($payload['message'] ?? ''));
                    if ($message === '') {
                        return ['ok' => false, 'message' => $this->translator->t($lang, 'grp_invalid_announcement')];
                    }
                    $res = $this->mtproto->sendGroupAnnouncement($sessionPath, $groupRef, $message);
                    $this->logger->logActivity($userTelegramId, 'group_announcement', $groupRef, 'success', 'Announcement sent.');
                    return [
                        'ok' => true,
                        'message' => $this->translator->t($lang, 'grp_res_announced', [
                            'title' => Validator::escapeHtml((string) ($res['title'] ?? $groupRef)),
                        ]),
                    ];

                case 'ban':
                    $memberRef = trim((string) ($payload['member_ref'] ?? ''));
                    if (!Validator::isValidMemberRef($memberRef)) {
                        return ['ok' => false, 'message' => $this->translator->t($lang, 'grp_invalid_member')];
                    }
                    $res = $this->mtproto->banGroupMember($sessionPath, $groupRef, $memberRef);
                    $this->logger->logActivity($userTelegramId, 'group_ban_member', $groupRef, 'success', 'Moderated single member (ban).');
                    return [
                        'ok' => true,
                        'message' => $this->translator->t($lang, 'grp_res_banned', [
                            'member' => Validator::escapeHtml((string) ($res['target_label'] ?? $memberRef)),
                            'title' => Validator::escapeHtml((string) ($res['group_title'] ?? $groupRef)),
                        ]),
                    ];

                case 'unban':
                    $memberRef = trim((string) ($payload['member_ref'] ?? ''));
                    if (!Validator::isValidMemberRef($memberRef)) {
                        return ['ok' => false, 'message' => $this->translator->t($lang, 'grp_invalid_member')];
                    }
                    $res = $this->mtproto->unbanGroupMember($sessionPath, $groupRef, $memberRef);
                    $this->logger->logActivity($userTelegramId, 'group_unban_member', $groupRef, 'success', 'Moderated single member (unban).');
                    return [
                        'ok' => true,
                        'message' => $this->translator->t($lang, 'grp_res_unbanned', [
                            'member' => Validator::escapeHtml((string) ($res['target_label'] ?? $memberRef)),
                            'title' => Validator::escapeHtml((string) ($res['group_title'] ?? $groupRef)),
                        ]),
                    ];

                case 'export_admins':
                    $export = $this->mtproto->exportGroupAdmins($sessionPath, $groupRef);
                    $exportsDir = $this->config->getStoragePath('exports_path');
                    if (!is_dir($exportsDir)) {
                        @mkdir($exportsDir, 0750, true);
                    }
                    $tempFile = $exportsDir . DIRECTORY_SEPARATOR . 'admins_' . $userTelegramId . '_' . bin2hex(random_bytes(6)) . '.json';
                    $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    file_put_contents($tempFile, ($json ?: '{}') . "\n");

                    $count = count($export['users'] ?? []);
                    $groupTitle = (string) ($export['group'] ?? $groupRef);
                    $this->botApi->sendDocument(
                        $userTelegramId,
                        $tempFile,
                        'group_admins.json',
                        "Administrator roster for {$groupTitle} ({$count} record(s), administrators only)."
                    );
                    @unlink($tempFile);

                    $this->logger->logActivity($userTelegramId, 'group_export_admins', $groupRef, 'success', "Exported {$count} administrator record(s).");
                    return [
                        'ok' => true,
                        'message' => $this->translator->t($lang, 'grp_res_exported', [
                            'count' => $count,
                            'title' => Validator::escapeHtml($groupTitle),
                        ]),
                    ];

                case 'invite':
                    $res = $this->mtproto->createInviteLink($sessionPath, $groupRef);
                    $this->logger->logActivity($userTelegramId, 'group_invite_created', $groupRef, 'success', 'Opt-in invite link generated.');
                    return [
                        'ok' => true,
                        'message' => $this->translator->t($lang, 'grp_res_invite', [
                            'title' => Validator::escapeHtml((string) ($res['group_title'] ?? $groupRef)),
                            'link' => Validator::escapeHtml((string) ($res['link'] ?? '')),
                        ]),
                    ];

                default:
                    return ['ok' => false, 'message' => $this->translator->t($lang, 'unknown_action')];
            }
        } catch (\Throwable $e) {
            $this->logger->logActivity($userTelegramId, 'group_action_failed', $groupRef, 'error', $e->getMessage());
            return ['ok' => false, 'message' => CryptoService::sanitizeError($e->getMessage())];
        }
    }
}
