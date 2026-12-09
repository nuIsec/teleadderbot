<?php
declare(strict_types=1);

/**
 * Optional long-polling runner for local/VPS execution without an HTTPS webhook.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

$app = createAppContainer(['autoMigrate' => true]);
/** @var \App\Telegram\BotApiClient $botApi */
$botApi = $app['botApi'];
/** @var \App\Bot\UpdateRouter $router */
$router = $app['router'];

fwrite(STDOUT, "Starting Telegram Bot long-polling loop (Ctrl+C to stop)...\n");
$offset = 0;

while (true) {
    $resp = $botApi->getUpdates($offset, 25);
    if (empty($resp['ok'])) {
        fwrite(STDERR, "Polling error: " . ($resp['description'] ?? 'Unknown error') . "\n");
        sleep(3);
        continue;
    }

    foreach ($resp['result'] ?? [] as $update) {
        if (!is_array($update)) {
            continue;
        }
        $updateId = (int) ($update['update_id'] ?? 0);
        if ($updateId >= $offset) {
            $offset = $updateId + 1;
        }
        $router->handleUpdate($update);
    }
}
