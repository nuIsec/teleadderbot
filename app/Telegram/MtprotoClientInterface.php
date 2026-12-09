<?php
declare(strict_types=1);

namespace App\Telegram;

/**
 * Contract for official Telegram MTProto user-account authorization and group actions.
 * Implementations must support 2FA without requesting users to disable it and must
 * never read private messages or forward login codes/passwords.
 */
interface MtprotoClientInterface
{
    /**
     * @return array{status:string,phone_code_hash?:string,account_telegram_id?:int,username?:?string,display_name?:string,has_2fa?:bool}
     */
    public function beginPhoneLogin(string $sessionPath, string $phone): array;

    /**
     * @return array{status:string,account_telegram_id?:int,username?:?string,display_name?:string,has_2fa?:bool}
     */
    public function completeCodeLogin(string $sessionPath, string $phone, string $phoneCodeHash, string $code): array;

    /**
     * @return array{status:string,account_telegram_id?:int,username?:?string,display_name?:string,has_2fa?:bool}
     */
    public function complete2faLogin(string $sessionPath, string $password): array;

    /**
     * Checks session connectivity/authorization without inspecting private chats.
     *
     * @return array{status:string,account_telegram_id?:int,username?:?string,display_name?:string,has_2fa?:bool,error_code?:?string}
     */
    public function checkSession(string $sessionPath): array;

    public function logoutSession(string $sessionPath): bool;

    /**
     * @return array{title:string}
     */
    public function sendGroupAnnouncement(string $sessionPath, string $groupRef, string $message): array;

    /**
     * @return array{group_title:string,target_label:string}
     */
    public function banGroupMember(string $sessionPath, string $groupRef, string $memberRef): array;

    /**
     * @return array{group_title:string,target_label:string}
     */
    public function unbanGroupMember(string $sessionPath, string $groupRef, string $memberRef): array;

    /**
     * @return array{group:string,exported_at:string,scope:string,users:array<int,array<string,mixed>>}
     */
    public function exportGroupAdmins(string $sessionPath, string $groupRef): array;

    /**
     * @return array{group_title:string,link:string}
     */
    public function createInviteLink(string $sessionPath, string $groupRef): array;
}
