<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$rootDir = dirname(__DIR__);
require_once $rootDir . '/app/bootstrap.php';

use App\Config\Config;
use App\Security\CryptoService;
use App\Security\Validator;
use App\Telegram\BotApiInterface;
use App\Telegram\MtprotoClientInterface;

final class FakeBotApi implements BotApiInterface
{
    public array $sentMessages = [];
    public array $editedMessages = [];
    public array $timeline = [];
    public array $callbackAnswers = [];
    public array $sentDocuments = [];
    /** @var array<string,array<int,string>> */
    public array $channelMembers = [];

    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
    {
        $msgId = count($this->sentMessages) + 100;
        $entry = [
            'chat_id' => $chatId,
            'message_id' => $msgId,
            'text' => $text,
            'reply_markup' => $replyMarkup,
            'parse_mode' => $parseMode,
        ];
        $this->sentMessages[] = $entry;
        $this->timeline[] = $entry;
        return ['ok' => true, 'result' => $entry];
    }

    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $replyMarkup = null, string $parseMode = 'HTML'): array
    {
        $entry = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'reply_markup' => $replyMarkup,
            'parse_mode' => $parseMode,
        ];
        $this->editedMessages[] = $entry;
        $this->timeline[] = $entry;
        return ['ok' => true, 'result' => $entry];
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $showAlert = false): array
    {
        $this->callbackAnswers[] = [
            'callback_query_id' => $callbackQueryId,
            'text' => $text,
            'show_alert' => $showAlert,
        ];
        return ['ok' => true];
    }

    public function getChatMember(int|string $chatId, int $userId): array
    {
        $status = $this->channelMembers[(string) $chatId][$userId] ?? 'left';
        return [
            'ok' => true,
            'result' => [
                'status' => $status,
                'is_member' => $status === 'member',
            ],
        ];
    }

    public function getChat(int|string $chatId): array
    {
        return ['ok' => true, 'result' => ['id' => $chatId, 'title' => (string) $chatId]];
    }

    public function sendDocument(int|string $chatId, string $filePath, string $filename, ?string $caption = null): array
    {
        $content = is_file($filePath) ? file_get_contents($filePath) : '';
        $this->sentDocuments[] = [
            'chat_id' => $chatId,
            'filename' => $filename,
            'caption' => $caption,
            'content' => $content,
        ];
        return ['ok' => true, 'result' => ['document' => ['file_name' => $filename]]];
    }

    public function setWebhook(string $url, ?string $secretToken = null, array $allowedUpdates = ['message', 'callback_query']): array
    {
        return ['ok' => true];
    }

    public function deleteWebhook(bool $dropPendingUpdates = false): array
    {
        return ['ok' => true];
    }

    public function getWebhookInfo(): array
    {
        return ['ok' => true, 'result' => ['url' => '']];
    }

    public function getUpdates(int $offset = 0, int $timeout = 25): array
    {
        return ['ok' => true, 'result' => []];
    }

    public function lastMessageFor(int $chatId): ?array
    {
        for ($i = count($this->timeline) - 1; $i >= 0; $i--) {
            if ((int) $this->timeline[$i]['chat_id'] === $chatId) {
                return $this->timeline[$i];
            }
        }
        return null;
    }
}

final class FakeMtprotoClient implements MtprotoClientInterface
{
    /** @var array<string,array<string,mixed>> */
    public array $sessions = [];
    public array $groupActions = [];
    public bool $require2faOnNext = false;

    public function beginPhoneLogin(string $sessionPath, string $phone): array
    {
        return [
            'status' => 'code_sent',
            'phone_code_hash' => 'hash_' . md5($phone),
        ];
    }

    public function completeCodeLogin(string $sessionPath, string $phone, string $phoneCodeHash, string $code): array
    {
        if ($code !== '12345') {
            throw new \RuntimeException('PHONE_CODE_INVALID');
        }
        if ($this->require2faOnNext) {
            return ['status' => '2fa_required'];
        }

        $this->sessions[$sessionPath] = [
            'status' => 'authorized',
            'account_telegram_id' => 700100,
            'username' => 'connected_one',
            'display_name' => 'Connected One',
            'has_2fa' => false,
        ];
        return $this->sessions[$sessionPath];
    }

    public function complete2faLogin(string $sessionPath, string $password): array
    {
        if ($password !== 'Strong2FA#Pass') {
            throw new \RuntimeException('PASSWORD_HASH_INVALID');
        }

        $this->sessions[$sessionPath] = [
            'status' => 'authorized',
            'account_telegram_id' => 700200,
            'username' => 'connected_twofa',
            'display_name' => 'Connected 2FA',
            'has_2fa' => true,
        ];
        return $this->sessions[$sessionPath];
    }

    public function checkSession(string $sessionPath): array
    {
        return $this->sessions[$sessionPath] ?? [
            'status' => 'disconnected',
            'error_code' => 'SESSION_NOT_FOUND',
        ];
    }

    public function logoutSession(string $sessionPath): bool
    {
        unset($this->sessions[$sessionPath]);
        return true;
    }

    public function sendGroupAnnouncement(string $sessionPath, string $groupRef, string $message): array
    {
        $this->groupActions[] = ['op' => 'announce', 'group' => $groupRef, 'message' => $message];
        return ['title' => 'Community Group'];
    }

    public function banGroupMember(string $sessionPath, string $groupRef, string $memberRef): array
    {
        $this->groupActions[] = ['op' => 'ban', 'group' => $groupRef, 'member' => $memberRef];
        return ['group_title' => 'Community Group', 'target_label' => $memberRef];
    }

    public function unbanGroupMember(string $sessionPath, string $groupRef, string $memberRef): array
    {
        $this->groupActions[] = ['op' => 'unban', 'group' => $groupRef, 'member' => $memberRef];
        return ['group_title' => 'Community Group', 'target_label' => $memberRef];
    }

    public function exportGroupAdmins(string $sessionPath, string $groupRef): array
    {
        $this->groupActions[] = ['op' => 'export_admins', 'group' => $groupRef];
        return [
            'group' => 'Community Group',
            'exported_at' => gmdate('c'),
            'scope' => 'administrators_only',
            'users' => [
                ['user_id' => 111, 'username' => 'owner_admin', 'first_name' => 'Owner', 'last_name' => null, 'is_bot' => false],
                ['user_id' => 222, 'username' => 'mod_helper', 'first_name' => 'Mod', 'last_name' => 'Two', 'is_bot' => false],
            ],
        ];
    }

    public function createInviteLink(string $sessionPath, string $groupRef): array
    {
        $this->groupActions[] = ['op' => 'invite', 'group' => $groupRef];
        return ['group_title' => 'Community Group', 'link' => 'https://t.me/+OptInInvite123'];
    }
}

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        fwrite(STDOUT, "[PASS] {$label}\n");
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

function makeMessageUpdate(int $userId, string $username, string $firstName, string $text): array
{
    return [
        'update_id' => random_int(1, 999999),
        'message' => [
            'message_id' => random_int(1, 999999),
            'from' => [
                'id' => $userId,
                'is_bot' => false,
                'first_name' => $firstName,
                'username' => $username,
            ],
            'chat' => [
                'id' => $userId,
                'type' => 'private',
            ],
            'text' => $text,
        ],
    ];
}

function makeCallbackUpdate(int $userId, string $username, string $firstName, string $data, int $messageId = 100): array
{
    return [
        'update_id' => random_int(1, 999999),
        'callback_query' => [
            'id' => 'cb_' . random_int(1000, 9999),
            'from' => [
                'id' => $userId,
                'is_bot' => false,
                'first_name' => $firstName,
                'username' => $username,
            ],
            'message' => [
                'message_id' => $messageId,
                'chat' => [
                    'id' => $userId,
                    'type' => 'private',
                ],
            ],
            'data' => $data,
        ],
    ];
}

// 0. MySQL-only & .env configuration checks
assertTrue(is_file($rootDir . '/.env'), '.env file exists at project root');
assertTrue(is_file($rootDir . '/.env.example'), '.env.example template file exists at project root');
assertTrue(!file_exists($rootDir . '/config.php'), 'config.php has been removed');

$rootConfig = Config::fromEnvFile($rootDir . '/.env', $rootDir);
assertTrue($rootConfig->getDatabaseDriver() === 'mysql', 'Project .env configures MySQL database driver exclusively');

$dbHost = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('TEST_DB_PORT') ?: '3306');
$dbName = getenv('TEST_DB_NAME') ?: 'telegram_manager_bot_test';
$dbUser = getenv('TEST_DB_USER') ?: 'tg_test_user';
$dbPass = getenv('TEST_DB_PASS') ?: 'tg_test_pass';

// Reset test MySQL database cleanly before running suite
$adminPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $dbHost, $dbPort),
    $dbUser,
    $dbPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$safeDbName = preg_replace('/[^A-Za-z0-9_]/', '', $dbName) ?: 'telegram_manager_bot_test';
$adminPdo->exec("DROP DATABASE IF EXISTS `{$safeDbName}`");
$adminPdo->exec("CREATE DATABASE `{$safeDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$adminPdo = null;

$tempBase = sys_get_temp_dir() . '/tg_bot_test_' . bin2hex(random_bytes(4));
mkdir($tempBase . '/sessions', 0750, true);
mkdir($tempBase . '/logs', 0750, true);
mkdir($tempBase . '/exports', 0750, true);

$testEnvPath = $tempBase . '/.env';
file_put_contents($testEnvPath, <<<ENV
TELEGRAM_API_ID=123456
TELEGRAM_API_HASH=abcdef1234567890abcdef1234567890
TELEGRAM_BOT_TOKEN=999999:TEST_BOT_TOKEN_SECRET_VALUE
TELEGRAM_WEBHOOK_SECRET=test_webhook_secret_token
ADMIN_TELEGRAM_IDS=1001
APP_ENCRYPTION_KEY=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef
APP_NAME="Telegram Group & Account Manager Bot"
APP_VERSION=1.0.0
APP_TIMEZONE=UTC
DEFAULT_LANGUAGE=en
MAX_ACCOUNTS_PER_USER=5
SESSION_CHECK_INTERVAL=3600
AUTH_FLOW_TTL=600
REQUEST_TIMEOUT=10
DB_DRIVER=mysql
DB_HOST={$dbHost}
DB_PORT={$dbPort}
DB_NAME={$safeDbName}
DB_USER={$dbUser}
DB_PASS={$dbPass}
DB_CHARSET=utf8mb4
STORAGE_BASE_PATH={$tempBase}
STORAGE_SESSIONS_PATH={$tempBase}/sessions
STORAGE_LOGS_PATH={$tempBase}/logs
STORAGE_EXPORTS_PATH={$tempBase}/exports
ENV);

$testConfig = Config::fromEnvFile($testEnvPath, $tempBase);
assertTrue($testConfig->getTelegramApiId() === '123456', 'Config loads TELEGRAM_API_ID from .env');
assertTrue($testConfig->getDefaultLanguage() === 'en', 'Config defaults language to English (en)');
assertTrue($testConfig->isAdmin(1001) && !$testConfig->isAdmin(2001), 'Config parses ADMIN_TELEGRAM_IDS from .env');

$fakeBot = new FakeBotApi();
$fakeMtproto = new FakeMtprotoClient();
$app = createAppContainer([
    'config' => $testConfig,
    'botApi' => $fakeBot,
    'mtproto' => $fakeMtproto,
    'autoMigrate' => true,
]);

/** @var \App\Bot\UpdateRouter $router */
$router = $app['router'];
/** @var PDO $pdo */
$pdo = $app['pdo'];
/** @var CryptoService $crypto */
$crypto = $app['crypto'];
/** @var \App\Services\AccountMonitorService $monitor */
$monitor = $app['accountMonitor'];

// 1. Crypto & Validator tests
$enc = $crypto->encrypt('+201012345678');
assertTrue($enc !== '+201012345678' && $crypto->decrypt($enc) === '+201012345678', 'CryptoService AES-256-GCM roundtrip');
assertTrue(CryptoService::maskPhone('+201012345678') === '+20*******678', 'Phone number masking hides middle digits');
$sanitized = CryptoService::sanitizeError('Failed at /var/www/html/.env with token 123456789:ABCDEFabcdef1234567890');
assertTrue(!str_contains($sanitized, '/var/www') && !str_contains($sanitized, 'ABCDEFabcdef'), 'Error sanitizer strips internal paths and bot tokens');
assertTrue(Validator::isValidPhone('+201012345678') && !Validator::isValidPhone('010123'), 'Validator enforces E.164 phone numbers');

// 2. Non-admin authorization check
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '/admin'));
$last = $fakeBot->lastMessageFor(2001);
assertTrue($last !== null && str_contains($last['text'], 'Access denied'), 'Non-admin rejected from /admin');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'admin:stats'));
$lastCb = $fakeBot->callbackAnswers[count($fakeBot->callbackAnswers) - 1] ?? null;
assertTrue($lastCb !== null && str_contains((string) $lastCb['text'], 'Unauthorized'), 'Non-admin rejected from admin callbacks');

// 3. Admin adds mandatory channel and verifies dashboard
$router->handleUpdate(makeMessageUpdate(1001, 'rootadmin', 'Root', '/admin'));
$adminMsg = $fakeBot->lastMessageFor(1001);
assertTrue($adminMsg !== null && str_contains($adminMsg['text'], 'Administrator Dashboard'), 'Admin opens dashboard via /admin');

$router->handleUpdate(makeCallbackUpdate(1001, 'rootadmin', 'Root', 'admin:ch_add'));
$router->handleUpdate(makeMessageUpdate(1001, 'rootadmin', 'Root', '@official_updates | Official Updates'));
$chMsg = $fakeBot->lastMessageFor(1001);
assertTrue($chMsg !== null && str_contains($chMsg['text'], 'Mandatory channel added'), 'Admin adds mandatory subscription channel');

// 4. Mandatory channel subscription gate + pre-subscription language switching
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '/start'));
$subMsg = $fakeBot->lastMessageFor(2001);
assertTrue($subMsg !== null && str_contains($subMsg['text'], 'Mandatory Channel Subscription Required'), 'Unsubscribed user blocked by mandatory channel gate (default English)');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'lang:set:ar'));
$subArMsg = $fakeBot->lastMessageFor(2001);
assertTrue($subArMsg !== null && str_contains($subArMsg['text'], 'الاشتراك الإجباري في القنوات مطلوب'), 'Unsubscribed user can switch language to Arabic');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'lang:set:en'));
$fakeBot->channelMembers['@official_updates'][2001] = 'member';
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'sub:verify'));
$unlockedMsg = $fakeBot->lastMessageFor(2001);
assertTrue($unlockedMsg !== null && str_contains($unlockedMsg['text'], 'Welcome, <b>Alice</b>'), 'User unlocked after joining mandatory channel and verifying');

// 5. Multi-language switching across all 4 languages (en, ar, ru, zh)
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '/lang'));
$langMenu = $fakeBot->lastMessageFor(2001);
assertTrue($langMenu !== null && str_contains($langMenu['text'], 'Select Bot Language'), '/lang opens language selection menu');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'lang:set:ar'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(2001)['text'] ?? ''), 'مرحباً، <b>Alice</b>'), 'Bot switches to Arabic');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'lang:set:ru'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(2001)['text'] ?? ''), 'Добро пожаловать, <b>Alice</b>'), 'Bot switches to Russian');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'lang:set:zh'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(2001)['text'] ?? ''), '欢迎，<b>Alice</b>'), 'Bot switches to Chinese');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'lang:set:en'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(2001)['text'] ?? ''), 'Welcome, <b>Alice</b>'), 'Bot switches back to default English');

// 6. Connect Account 1 (OTP flow) and verify admin notification contains NO codes/passwords
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'acc:add'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '+201012345678'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '12345'));

$userAccMsg = $fakeBot->lastMessageFor(2001);
assertTrue($userAccMsg !== null && str_contains($userAccMsg['text'], '+20*******678'), 'Account 1 connected and masked phone shown to user');

$adminNotice = $fakeBot->lastMessageFor(1001);
assertTrue(
    $adminNotice !== null
    && str_contains($adminNotice['text'], 'New Telegram Account Connected')
    && str_contains($adminNotice['text'], '2001')
    && str_contains($adminNotice['text'], '@alice')
    && str_contains($adminNotice['text'], '+20*******678')
    && !str_contains($adminNotice['text'], '12345'),
    'Admin notification includes User ID, username, masked phone, status, and zero OTP codes'
);

// 7. Connect Account 2 (with 2FA enabled — never asked to disable 2FA!)
$fakeMtproto->require2faOnNext = true;
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'acc:add'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '+919876543210'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '12345'));
$prompt2fa = $fakeBot->lastMessageFor(2001);
assertTrue(
    $prompt2fa !== null
    && str_contains($prompt2fa['text'], 'Two-Factor Authentication (2FA)')
    && str_contains($prompt2fa['text'], 'your 2FA stays enabled'),
    '2FA prompt supports 2FA natively without asking user to disable it'
);

$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', 'Strong2FA#Pass'));
$acc2Done = $fakeBot->lastMessageFor(2001);
assertTrue($acc2Done !== null && str_contains($acc2Done['text'], '+91*******210'), 'Account 2 with 2FA connected successfully');

// Verify OTP and 2FA password are NOT stored anywhere in MySQL or logs
$dbDump = var_export($pdo->query('SELECT * FROM telegram_accounts')->fetchAll(), true)
    . var_export($pdo->query('SELECT * FROM activity_logs')->fetchAll(), true)
    . var_export($pdo->query('SELECT * FROM users')->fetchAll(), true);
assertTrue(!str_contains($dbDump, 'Strong2FA#Pass') && !str_contains($dbDump, '12345'), 'MySQL database contains zero verification codes or 2FA passwords');

// 8. Strict ownership isolation: User B (3001) cannot access User A (2001) accounts
$fakeBot->channelMembers['@official_updates'][3001] = 'member';
$router->handleUpdate(makeMessageUpdate(3001, 'bob', 'Bob', '/start'));
$router->handleUpdate(makeCallbackUpdate(3001, 'bob', 'Bob', 'acc:view:1'));
$bobMsg = $fakeBot->lastMessageFor(3001);
assertTrue($bobMsg !== null && str_contains($bobMsg['text'], 'not found or access denied'), 'User B cannot view User A account');

$router->handleUpdate(makeCallbackUpdate(3001, 'bob', 'Bob', 'acc:remove:1'));
$bobCb = $fakeBot->callbackAnswers[count($fakeBot->callbackAnswers) - 1] ?? null;
assertTrue($bobCb !== null && str_contains((string) $bobCb['text'], 'not found'), 'User B cannot remove User A account');

// 9. Group Manager workflows (all 5 operations from source repository)
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:op:announce:1'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '@community_grp'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', 'Good morning everyone!'));
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:confirm'));
$grpMsg = $fakeBot->lastMessageFor(2001);
assertTrue($grpMsg !== null && str_contains($grpMsg['text'], 'Announcement sent'), 'Group Manager sends single group announcement after confirmation');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:op:ban:1'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '@community_grp'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '@bad_actor'));
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:confirm'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(2001)['text'] ?? ''), 'has been banned'), 'Group Manager bans single member after confirmation');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:op:unban:1'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '@community_grp'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '@bad_actor'));
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:confirm'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(2001)['text'] ?? ''), 'has been unbanned'), 'Group Manager unbans single member after confirmation');

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:op:export_admins:1'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '@community_grp'));
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:confirm'));
assertTrue(
    count($fakeBot->sentDocuments) === 1
    && $fakeBot->sentDocuments[0]['filename'] === 'group_admins.json'
    && str_contains((string) $fakeBot->sentDocuments[0]['content'], 'administrators_only'),
    'Group Manager exports administrators roster JSON via Telegram document'
);

$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:op:invite:1'));
$router->handleUpdate(makeMessageUpdate(2001, 'alice', 'Alice', '@community_grp'));
$router->handleUpdate(makeCallbackUpdate(2001, 'alice', 'Alice', 'grp:confirm'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(2001)['text'] ?? ''), 'https://t.me/+OptInInvite123'), 'Group Manager creates opt-in invite link');

// 10. Account Monitor detects expired session & notifies owner
foreach ($fakeMtproto->sessions as $sPath => &$sData) {
    $sData = ['status' => 'reauth_required', 'error_code' => 'SESSION_REVOKED'];
    break;
}
unset($sData);
$monSummary = $monitor->monitorAll();
assertTrue($monSummary['reauth_needed'] === 1 && $monSummary['healthy'] === 1, 'AccountMonitor detects reauth_required session');
$reauthAlert = $fakeBot->lastMessageFor(2001);
assertTrue($reauthAlert !== null && str_contains($reauthAlert['text'], 'Reauthentication Required'), 'Owner notified when session requires reauthentication');

// 11. Admin Dashboard: stats, health (no internal paths!), localized admin view, block user, broadcast announcement
$router->handleUpdate(makeCallbackUpdate(1001, 'rootadmin', 'Root', 'admin:health'));
$healthMsg = $fakeBot->lastMessageFor(1001);
assertTrue(
    $healthMsg !== null
    && str_contains($healthMsg['text'], 'System Health')
    && str_contains($healthMsg['text'], 'MYSQL')
    && !str_contains($healthMsg['text'], $tempBase)
    && !str_contains($healthMsg['text'], 'TEST_BOT_TOKEN_SECRET_VALUE'),
    'System health reports MYSQL and hides internal paths and bot tokens'
);

$router->handleUpdate(makeCallbackUpdate(1001, 'rootadmin', 'Root', 'admin:conn_notices'));
$noticesMsg = $fakeBot->lastMessageFor(1001);
assertTrue($noticesMsg !== null && str_contains($noticesMsg['text'], 'Account Connection Notifications'), 'Admin connection notices query executes cleanly on MySQL');

$router->handleUpdate(makeCallbackUpdate(1001, 'rootadmin', 'Root', 'lang:set:zh'));
$router->handleUpdate(makeMessageUpdate(1001, 'rootadmin', 'Root', '/admin'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(1001)['text'] ?? ''), '管理员控制台'), 'Admin Dashboard renders in Chinese when admin selects Chinese');
$router->handleUpdate(makeCallbackUpdate(1001, 'rootadmin', 'Root', 'lang:set:en'));

$router->handleUpdate(makeCallbackUpdate(1001, 'rootadmin', 'Root', 'admin:block_user'));
$router->handleUpdate(makeMessageUpdate(1001, 'rootadmin', 'Root', '3001 Abuse'));
$router->handleUpdate(makeMessageUpdate(3001, 'bob', 'Bob', '/start'));
assertTrue(str_contains((string) ($fakeBot->lastMessageFor(3001)['text'] ?? ''), 'restricted'), 'Blocked user cannot use the bot');

$router->handleUpdate(makeCallbackUpdate(1001, 'rootadmin', 'Root', 'admin:announce'));
$router->handleUpdate(makeMessageUpdate(1001, 'rootadmin', 'Root', "System Update\nMaintenance completed successfully."));
$announceSentToAlice = $fakeBot->lastMessageFor(2001);
assertTrue($announceSentToAlice !== null && str_contains($announceSentToAlice['text'], 'System Update'), 'Admin announcement delivered to active users');

// Cleanup temp test database and files
$pdo = null;
$cleanupPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $dbHost, $dbPort),
    $dbUser,
    $dbPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$cleanupPdo->exec("DROP DATABASE IF EXISTS `{$safeDbName}`");

$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tempBase, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
}
rmdir($tempBase);

fwrite(STDOUT, "\nTest Summary: {$passed} passed, {$failed} failed.\n");
exit($failed === 0 ? 0 : 1);
