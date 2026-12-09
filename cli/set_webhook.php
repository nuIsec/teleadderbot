<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

$app = createAppContainer(['autoMigrate' => false]);
/** @var \App\Config\Config $config */
$config = $app['config'];
/** @var \App\Telegram\BotApiClient $botApi */
$botApi = $app['botApi'];

$action = $argv[1] ?? 'info';

if ($action === 'set') {
    $url = $argv[2] ?? '';
    if (!preg_match('#^https://#i', $url)) {
        fwrite(STDERR, "Usage: php cli/set_webhook.php set https://your-domain.com/webhook.php\n");
        exit(1);
    }
    $secret = $config->getWebhookSecret();
    $secretParam = ($secret !== '' && $secret !== 'CHANGE_THIS_WEBHOOK_SECRET') ? $secret : null;
    $res = $botApi->setWebhook($url, $secretParam);
    fwrite(STDOUT, json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(!empty($res['ok']) ? 0 : 1);
}

if ($action === 'delete') {
    $res = $botApi->deleteWebhook(false);
    fwrite(STDOUT, json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(!empty($res['ok']) ? 0 : 1);
}

$res = $botApi->getWebhookInfo();
fwrite(STDOUT, json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
