<?php
declare(strict_types=1);

use App\Bot\AdminHandler;
use App\Bot\UpdateRouter;
use App\Bot\UserHandler;
use App\Config\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\I18n\Translator;
use App\Logging\Logger;
use App\Repositories\AccountRepository;
use App\Repositories\ChannelRepository;
use App\Repositories\LogRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\UserRepository;
use App\Security\CryptoService;
use App\Services\AccountManagerService;
use App\Services\AccountMonitorService;
use App\Services\AdminService;
use App\Services\GroupManagerService;
use App\Services\NotificationService;
use App\Services\SubscriptionService;
use App\Telegram\BotApiClient;
use App\Telegram\BotApiInterface;
use App\Telegram\MadelineProtoClient;
use App\Telegram\MtprotoClientInterface;

$rootDir = dirname(__DIR__);
$vendorAutoload = $rootDir . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

spl_autoload_register(static function (string $class) use ($rootDir): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = $rootDir . '/app/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

/**
 * Builds the application service graph from the single .env configuration.
 *
 * @param array{config?:Config,pdo?:PDO,botApi?:BotApiInterface,mtproto?:MtprotoClientInterface,autoMigrate?:bool} $overrides
 */
function createAppContainer(array $overrides = []): array
{
    $rootDir = dirname(__DIR__);
    $config = $overrides['config'] ?? Config::fromEnvFile($rootDir . '/.env', $rootDir);
    date_default_timezone_set($config->getTimezone());

    $pdo = $overrides['pdo'] ?? Connection::create($config);
    if (($overrides['autoMigrate'] ?? true) === true) {
        $migrator = new Migrator($pdo, $config->getDatabaseDriver(), $rootDir . '/database');
        $migrator->migrate();
    }

    $translator = new Translator($config->getDefaultLanguage());
    $crypto = new CryptoService($config->getEncryptionKey());
    $logger = new Logger($pdo, $config->getStoragePath('logs_path'));

    $users = new UserRepository($pdo, $crypto);
    $accounts = new AccountRepository($pdo, $crypto);
    $channels = new ChannelRepository($pdo);
    $settings = new SettingsRepository($pdo);
    $logs = new LogRepository($pdo);

    $botApi = $overrides['botApi'] ?? new BotApiClient($config);
    $mtproto = $overrides['mtproto'] ?? new MadelineProtoClient($config);

    $subscriptionService = new SubscriptionService($botApi, $channels, $logger);
    $notificationService = new NotificationService($config, $botApi, $logs, $settings, $users, $translator);
    $accountManager = new AccountManagerService(
        $config,
        $accounts,
        $users,
        $settings,
        $crypto,
        $mtproto,
        $notificationService,
        $logger,
        $translator
    );
    $accountMonitor = new AccountMonitorService($config, $accounts, $mtproto, $notificationService, $logger);
    $groupManager = new GroupManagerService($config, $accounts, $accountManager, $mtproto, $botApi, $logger, $translator);
    $adminService = new AdminService(
        $config,
        $pdo,
        $users,
        $accounts,
        $channels,
        $settings,
        $logs,
        $botApi,
        $logger
    );

    $userHandler = new UserHandler(
        $config,
        $botApi,
        $users,
        $accounts,
        $channels,
        $settings,
        $logs,
        $subscriptionService,
        $accountManager,
        $accountMonitor,
        $groupManager,
        $translator
    );
    $adminHandler = new AdminHandler($config, $botApi, $users, $adminService, $translator);

    $router = new UpdateRouter(
        $config,
        $botApi,
        $users,
        $settings,
        $subscriptionService,
        $userHandler,
        $adminHandler,
        $logger,
        $translator
    );

    return [
        'config' => $config,
        'translator' => $translator,
        'pdo' => $pdo,
        'crypto' => $crypto,
        'logger' => $logger,
        'users' => $users,
        'accounts' => $accounts,
        'channels' => $channels,
        'settings' => $settings,
        'logs' => $logs,
        'botApi' => $botApi,
        'mtproto' => $mtproto,
        'subscriptionService' => $subscriptionService,
        'notificationService' => $notificationService,
        'accountManager' => $accountManager,
        'accountMonitor' => $accountMonitor,
        'groupManager' => $groupManager,
        'adminService' => $adminService,
        'userHandler' => $userHandler,
        'adminHandler' => $adminHandler,
        'router' => $router,
    ];
}
