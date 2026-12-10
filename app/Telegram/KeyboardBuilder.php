<?php
declare(strict_types=1);

namespace App\Telegram;

use App\I18n\Translator;

/**
 * Builds localized inline keyboards for user menus, language picker,
 * account management, group tools, and admin panels.
 */
final class KeyboardBuilder
{
    public static function mainMenu(Translator $t, string $lang, bool $isAdmin, int $unreadNotifications = 0): array
    {
        $notifLabel = $unreadNotifications > 0
            ? $t->t($lang, 'btn_notifications_unread', ['count' => $unreadNotifications])
            : $t->t($lang, 'btn_notifications');

        $rows = [
            [
                ['text' => $t->t($lang, 'btn_manage_accounts'), 'callback_data' => 'menu:accounts'],
                ['text' => $t->t($lang, 'btn_add_account'), 'callback_data' => 'acc:add'],
            ],
            [
                ['text' => $t->t($lang, 'btn_group_manager'), 'callback_data' => 'menu:groups'],
                ['text' => $notifLabel, 'callback_data' => 'menu:notifications'],
            ],
            [
                ['text' => $t->t($lang, 'btn_my_info'), 'callback_data' => 'menu:info'],
                ['text' => $t->t($lang, 'btn_verify_subscription'), 'callback_data' => 'sub:verify'],
            ],
            [
                ['text' => $t->t($lang, 'btn_help'), 'callback_data' => 'menu:help'],
                ['text' => $t->t($lang, 'btn_language', ['lang_name' => $t->getLanguageName($lang)]), 'callback_data' => 'menu:lang'],
            ],
        ];

        if ($isAdmin) {
            $rows[] = [
                ['text' => $t->t($lang, 'btn_admin_dashboard'), 'callback_data' => 'admin:home'],
            ];
        }

        return ['inline_keyboard' => $rows];
    }

    public static function languageMenu(Translator $t, string $currentLang, string $returnCallback = 'menu:home'): array
    {
        $normalized = Translator::normalizeLanguage($currentLang);
        $mark = static fn(string $code, string $label): string => $normalized === $code ? '• ' . $label : $label;

        return [
            'inline_keyboard' => [
                [
                    ['text' => $mark('en', 'English'), 'callback_data' => 'lang:set:en'],
                    ['text' => $mark('ar', 'العربية'), 'callback_data' => 'lang:set:ar'],
                ],
                [
                    ['text' => $mark('ru', 'Русский'), 'callback_data' => 'lang:set:ru'],
                    ['text' => $mark('zh', '中文'), 'callback_data' => 'lang:set:zh'],
                ],
                [
                    ['text' => $t->t($normalized, 'btn_back_main'), 'callback_data' => $returnCallback],
                ],
            ],
        ];
    }

    public static function subscriptionPrompt(Translator $t, string $lang, array $channels): array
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
                    ['text' => $t->t($lang, 'btn_join_channel', ['title' => $title]), 'url' => $url],
                ];
            }
        }

        $rows[] = [
            ['text' => $t->t($lang, 'btn_verify_subscription'), 'callback_data' => 'sub:verify'],
        ];
        $rows[] = [
            ['text' => $t->t($lang, 'btn_language', ['lang_name' => $t->getLanguageName($lang)]), 'callback_data' => 'menu:lang'],
        ];

        return ['inline_keyboard' => $rows];
    }

    public static function accountsMenu(Translator $t, string $lang, array $accounts): array
    {
        $rows = [];
        foreach ($accounts as $acc) {
            $id = (int) $acc['id'];
            $masked = (string) $acc['phone_masked'];
            $status = match ($acc['status'] ?? 'unknown') {
                'authorized' => $t->t($lang, 'status_authorized'),
                'reauth_required' => $t->t($lang, 'status_reauth_required'),
                'disconnected' => $t->t($lang, 'status_disconnected'),
                default => $t->t($lang, 'status_error'),
            };
            $rows[] = [
                ['text' => "{$masked} ({$status})", 'callback_data' => "acc:view:{$id}"],
            ];
        }

        $rows[] = [
            ['text' => $t->t($lang, 'btn_add_new_account'), 'callback_data' => 'acc:add'],
            ['text' => $t->t($lang, 'btn_check_all_statuses'), 'callback_data' => 'acc:check_all'],
        ];
        $rows[] = [
            ['text' => $t->t($lang, 'btn_back_main'), 'callback_data' => 'menu:home'],
        ];

        return ['inline_keyboard' => $rows];
    }

    public static function accountDetail(Translator $t, string $lang, int $accountId, string $status): array
    {
        $rows = [
            [
                ['text' => $t->t($lang, 'btn_check_connection'), 'callback_data' => "acc:check:{$accountId}"],
                ['text' => $t->t($lang, 'btn_group_manager'), 'callback_data' => "grp:select_acc:{$accountId}"],
            ],
        ];

        if ($status !== 'authorized') {
            $rows[] = [
                ['text' => $t->t($lang, 'btn_reconnect_account'), 'callback_data' => "acc:reconnect:{$accountId}"],
            ];
        }

        $rows[] = [
            ['text' => $t->t($lang, 'btn_remove_account'), 'callback_data' => "acc:remove_confirm:{$accountId}"],
        ];
        $rows[] = [
            ['text' => $t->t($lang, 'btn_back_accounts'), 'callback_data' => 'menu:accounts'],
            ['text' => $t->t($lang, 'btn_main_menu'), 'callback_data' => 'menu:home'],
        ];

        return ['inline_keyboard' => $rows];
    }

    public static function confirmAccountRemoval(Translator $t, string $lang, int $accountId): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_confirm_remove_account'), 'callback_data' => "acc:remove:{$accountId}"],
                    ['text' => $t->t($lang, 'btn_cancel'), 'callback_data' => "acc:view:{$accountId}"],
                ],
            ],
        ];
    }

    public static function groupSelectAccount(Translator $t, string $lang, array $authorizedAccounts): array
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
            ['text' => $t->t($lang, 'btn_back_main'), 'callback_data' => 'menu:home'],
        ];
        return ['inline_keyboard' => $rows];
    }

    public static function groupActionsMenu(Translator $t, string $lang, int $accountId): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_grp_announce'), 'callback_data' => "grp:op:announce:{$accountId}"],
                ],
                [
                    ['text' => $t->t($lang, 'btn_grp_ban'), 'callback_data' => "grp:op:ban:{$accountId}"],
                    ['text' => $t->t($lang, 'btn_grp_unban'), 'callback_data' => "grp:op:unban:{$accountId}"],
                ],
                [
                    ['text' => $t->t($lang, 'btn_grp_export_admins'), 'callback_data' => "grp:op:export_admins:{$accountId}"],
                ],
                [
                    ['text' => $t->t($lang, 'btn_grp_invite'), 'callback_data' => "grp:op:invite:{$accountId}"],
                ],
                [
                    ['text' => $t->t($lang, 'btn_switch_account'), 'callback_data' => 'menu:groups'],
                    ['text' => $t->t($lang, 'btn_main_menu'), 'callback_data' => 'menu:home'],
                ],
            ],
        ];
    }

    public static function confirmGroupOperation(Translator $t, string $lang): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_confirm'), 'callback_data' => 'grp:confirm'],
                    ['text' => $t->t($lang, 'btn_cancel'), 'callback_data' => 'grp:cancel'],
                ],
            ],
        ];
    }

    public static function cancelFlow(Translator $t, string $lang, string $returnCallback = 'menu:home'): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_cancel'), 'callback_data' => $returnCallback],
                ],
            ],
        ];
    }

    public static function backToMain(Translator $t, string $lang): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_back_main'), 'callback_data' => 'menu:home'],
                ],
            ],
        ];
    }

    public static function adminMenu(Translator $t, string $lang): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_admin_stats'), 'callback_data' => 'admin:stats'],
                    ['text' => $t->t($lang, 'btn_admin_health'), 'callback_data' => 'admin:health'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_users'), 'callback_data' => 'admin:users'],
                    ['text' => $t->t($lang, 'btn_admin_block_menu'), 'callback_data' => 'admin:user_block_menu'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_accounts'), 'callback_data' => 'admin:accounts'],
                    ['text' => $t->t($lang, 'btn_admin_conn_notices'), 'callback_data' => 'admin:conn_notices'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_activities'), 'callback_data' => 'admin:activities'],
                    ['text' => $t->t($lang, 'btn_admin_channels'), 'callback_data' => 'admin:channels'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_settings'), 'callback_data' => 'admin:settings'],
                    ['text' => $t->t($lang, 'btn_admin_announce'), 'callback_data' => 'admin:announce'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_main_user'), 'callback_data' => 'menu:home'],
                ],
            ],
        ];
    }

    public static function adminChannelsMenu(Translator $t, string $lang, array $channels): array
    {
        $rows = [];
        foreach ($channels as $ch) {
            $id = (int) $ch['id'];
            $title = (string) $ch['channel_title'];
            $ident = (string) $ch['channel_identifier'];
            $rows[] = [
                [
                    'text' => $t->t($lang, 'btn_admin_ch_remove', ['title' => $title, 'ident' => $ident]),
                    'callback_data' => "admin:ch_remove:{$id}",
                ],
            ];
        }
        $rows[] = [
            ['text' => $t->t($lang, 'btn_admin_ch_add'), 'callback_data' => 'admin:ch_add'],
        ];
        $rows[] = [
            ['text' => $t->t($lang, 'btn_admin_back'), 'callback_data' => 'admin:home'],
        ];
        return ['inline_keyboard' => $rows];
    }

    public static function adminSettingsMenu(Translator $t, string $lang, array $settings): array
    {
        $maint = ($settings['maintenance_mode'] ?? '0') === '1' ? 'ON' : 'OFF';
        $reg = ($settings['allow_registrations'] ?? '1') === '1' ? 'ON' : 'OFF';
        $notify = ($settings['notify_admin_on_connect'] ?? '1') === '1' ? 'ON' : 'OFF';

        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'setting_maint', ['state' => $maint]), 'callback_data' => 'admin:toggle:maintenance_mode'],
                ],
                [
                    ['text' => $t->t($lang, 'setting_reg', ['state' => $reg]), 'callback_data' => 'admin:toggle:allow_registrations'],
                ],
                [
                    ['text' => $t->t($lang, 'setting_notify', ['state' => $notify]), 'callback_data' => 'admin:toggle:notify_admin_on_connect'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_set_max_acc'), 'callback_data' => 'admin:set_max_accounts'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_back'), 'callback_data' => 'admin:home'],
                ],
            ],
        ];
    }

    public static function adminBlockMenu(Translator $t, string $lang): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_admin_block_user'), 'callback_data' => 'admin:block_user'],
                    ['text' => $t->t($lang, 'btn_admin_unblock_user'), 'callback_data' => 'admin:unblock_user'],
                ],
                [
                    ['text' => $t->t($lang, 'btn_admin_back'), 'callback_data' => 'admin:home'],
                ],
            ],
        ];
    }

    public static function backToAdmin(Translator $t, string $lang): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => $t->t($lang, 'btn_admin_back'), 'callback_data' => 'admin:home'],
                ],
            ],
        ];
    }
}
