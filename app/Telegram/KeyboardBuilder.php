<?php
declare(strict_types=1);

namespace App\Telegram;

/**
 * Builds inline keyboards for user menus, account management, group tools, and admin panels.
 */
final class KeyboardBuilder
{
    public static function mainMenu(bool $isAdmin, int $unreadNotifications = 0): array
    {
        $notifLabel = $unreadNotifications > 0
            ? sprintf('Notifications (%d)', $unreadNotifications)
            : 'Notifications';

        $rows = [
            [
                ['text' => 'Manage Accounts', 'callback_data' => 'menu:accounts'],
                ['text' => 'Add Account', 'callback_data' => 'acc:add'],
            ],
            [
                ['text' => 'Group Manager', 'callback_data' => 'menu:groups'],
                ['text' => $notifLabel, 'callback_data' => 'menu:notifications'],
            ],
            [
                ['text' => 'My Info', 'callback_data' => 'menu:info'],
                ['text' => 'Verify Subscription', 'callback_data' => 'sub:verify'],
            ],
            [
                ['text' => 'Help & Instructions', 'callback_data' => 'menu:help'],
            ],
        ];

        if ($isAdmin) {
            $rows[] = [
                ['text' => 'Admin Dashboard', 'callback_data' => 'admin:home'],
            ];
        }

        return ['inline_keyboard' => $rows];
    }

    public static function subscriptionPrompt(array $channels): array
    {
        $rows = [];
        foreach ($channels as $channel) {
            $title = (string) ($channel['channel_title'] ?? $channel['channel_identifier'] ?? 'Channel');
            $url = trim((string) ($channel['invite_link'] ?? ''));
            if ($url === '') {
                $ident = (string) ($channel['channel_identifier'] ?? '');
                if (str_starts_with($ident, '@')) {
                    $url = 'https://t.me/' . ltrim($ident, '@');
                }
            }
            if ($url !== '') {
                $rows[] = [
                    ['text' => 'Join ' . $title, 'url' => $url],
                ];
            }
        }

        $rows[] = [
            ['text' => 'Verify Subscription', 'callback_data' => 'sub:verify'],
        ];

        return ['inline_keyboard' => $rows];
    }

    public static function accountsMenu(array $accounts): array
    {
        $rows = [];
        foreach ($accounts as $acc) {
            $id = (int) $acc['id'];
            $masked = (string) $acc['phone_masked'];
            $status = match ($acc['status'] ?? 'unknown') {
                'authorized' => 'Connected',
                'reauth_required' => 'Reauth Needed',
                'disconnected' => 'Disconnected',
                default => 'Error',
            };
            $rows[] = [
                ['text' => "{$masked} ({$status})", 'callback_data' => "acc:view:{$id}"],
            ];
        }

        $rows[] = [
            ['text' => 'Add New Account', 'callback_data' => 'acc:add'],
            ['text' => 'Check All Statuses', 'callback_data' => 'acc:check_all'],
        ];
        $rows[] = [
            ['text' => 'Back to Main Menu', 'callback_data' => 'menu:home'],
        ];

        return ['inline_keyboard' => $rows];
    }

    public static function accountDetail(int $accountId, string $status): array
    {
        $rows = [
            [
                ['text' => 'Check Connection', 'callback_data' => "acc:check:{$accountId}"],
                ['text' => 'Group Manager', 'callback_data' => "grp:select_acc:{$accountId}"],
            ],
        ];

        if ($status !== 'authorized') {
            $rows[] = [
                ['text' => 'Reconnect Account', 'callback_data' => "acc:reconnect:{$accountId}"],
            ];
        }

        $rows[] = [
            ['text' => 'Remove Account', 'callback_data' => "acc:remove_confirm:{$accountId}"],
        ];
        $rows[] = [
            ['text' => 'Back to Accounts', 'callback_data' => 'menu:accounts'],
            ['text' => 'Main Menu', 'callback_data' => 'menu:home'],
        ];

        return ['inline_keyboard' => $rows];
    }

    public static function confirmAccountRemoval(int $accountId): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => 'Confirm Disconnect & Remove', 'callback_data' => "acc:remove:{$accountId}"],
                    ['text' => 'Cancel', 'callback_data' => "acc:view:{$accountId}"],
                ],
            ],
        ];
    }

    public static function groupSelectAccount(array $authorizedAccounts): array
    {
        $rows = [];
        foreach ($authorizedAccounts as $acc) {
            $id = (int) $acc['id'];
            $label = (string) $acc['phone_masked'];
            if (!empty($acc['account_username'])) {
                $label .= ' (@' . $acc['account_username'] . ')';
            }
            $rows[] = [
                ['text' => $label, 'callback_data' => "grp:select_acc:{$id}"],
            ];
        }
        $rows[] = [
            ['text' => 'Back to Main Menu', 'callback_data' => 'menu:home'],
        ];
        return ['inline_keyboard' => $rows];
    }

    public static function groupActionsMenu(int $accountId): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '1. Send Group Announcement', 'callback_data' => "grp:op:announce:{$accountId}"],
                ],
                [
                    ['text' => '2. Ban One Member', 'callback_data' => "grp:op:ban:{$accountId}"],
                    ['text' => '3. Unban One Member', 'callback_data' => "grp:op:unban:{$accountId}"],
                ],
                [
                    ['text' => '4. Export Group Admins', 'callback_data' => "grp:op:export_admins:{$accountId}"],
                ],
                [
                    ['text' => '5. Create Invite Link', 'callback_data' => "grp:op:invite:{$accountId}"],
                ],
                [
                    ['text' => 'Switch Account', 'callback_data' => 'menu:groups'],
                    ['text' => 'Main Menu', 'callback_data' => 'menu:home'],
                ],
            ],
        ];
    }

    public static function confirmGroupOperation(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => 'CONFIRM Action', 'callback_data' => 'grp:confirm'],
                    ['text' => 'Cancel', 'callback_data' => 'grp:cancel'],
                ],
            ],
        ];
    }

    public static function cancelFlow(string $returnCallback = 'menu:home'): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => 'Cancel', 'callback_data' => $returnCallback],
                ],
            ],
        ];
    }

    public static function backToMain(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => 'Back to Main Menu', 'callback_data' => 'menu:home'],
                ],
            ],
        ];
    }

    public static function adminMenu(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => 'Statistics & Health', 'callback_data' => 'admin:stats'],
                    ['text' => 'System Health', 'callback_data' => 'admin:health'],
                ],
                [
                    ['text' => 'Users List', 'callback_data' => 'admin:users'],
                    ['text' => 'Block / Unblock User', 'callback_data' => 'admin:user_block_menu'],
                ],
                [
                    ['text' => 'Connected Accounts', 'callback_data' => 'admin:accounts'],
                    ['text' => 'Connection Notices', 'callback_data' => 'admin:conn_notices'],
                ],
                [
                    ['text' => 'Recent Activities', 'callback_data' => 'admin:activities'],
                    ['text' => 'Mandatory Channels', 'callback_data' => 'admin:channels'],
                ],
                [
                    ['text' => 'Bot Settings', 'callback_data' => 'admin:settings'],
                    ['text' => 'Send Announcement', 'callback_data' => 'admin:announce'],
                ],
                [
                    ['text' => 'Main User Menu', 'callback_data' => 'menu:home'],
                ],
            ],
        ];
    }

    public static function adminChannelsMenu(array $channels): array
    {
        $rows = [];
        foreach ($channels as $ch) {
            $id = (int) $ch['id'];
            $title = (string) $ch['channel_title'];
            $ident = (string) $ch['channel_identifier'];
            $rows[] = [
                ['text' => "Remove: {$title} ({$ident})", 'callback_data' => "admin:ch_remove:{$id}"],
            ];
        }
        $rows[] = [
            ['text' => 'Add Mandatory Channel', 'callback_data' => 'admin:ch_add'],
        ];
        $rows[] = [
            ['text' => 'Back to Admin Dashboard', 'callback_data' => 'admin:home'],
        ];
        return ['inline_keyboard' => $rows];
    }

    public static function adminSettingsMenu(array $settings): array
    {
        $maint = ($settings['maintenance_mode'] ?? '0') === '1' ? 'ON' : 'OFF';
        $reg = ($settings['allow_registrations'] ?? '1') === '1' ? 'ON' : 'OFF';
        $notify = ($settings['notify_admin_on_connect'] ?? '1') === '1' ? 'ON' : 'OFF';

        return [
            'inline_keyboard' => [
                [
                    ['text' => "Maintenance Mode: {$maint}", 'callback_data' => 'admin:toggle:maintenance_mode'],
                ],
                [
                    ['text' => "New Account Connections: {$reg}", 'callback_data' => 'admin:toggle:allow_registrations'],
                ],
                [
                    ['text' => "Admin Connect Alerts: {$notify}", 'callback_data' => 'admin:toggle:notify_admin_on_connect'],
                ],
                [
                    ['text' => 'Set Max Accounts/User', 'callback_data' => 'admin:set_max_accounts'],
                ],
                [
                    ['text' => 'Back to Admin Dashboard', 'callback_data' => 'admin:home'],
                ],
            ],
        ];
    }

    public static function adminBlockMenu(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => 'Block User by ID', 'callback_data' => 'admin:block_user'],
                    ['text' => 'Unblock User by ID', 'callback_data' => 'admin:unblock_user'],
                ],
                [
                    ['text' => 'Back to Admin Dashboard', 'callback_data' => 'admin:home'],
                ],
            ],
        ];
    }

    public static function backToAdmin(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => 'Back to Admin Dashboard', 'callback_data' => 'admin:home'],
                ],
            ],
        ];
    }
}
