<?php
declare(strict_types=1);

/**
 * Telegram Bot Webhook Entry Point.
 * Never outputs internal server paths, stack traces, or configuration details.
 */

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

require_once __DIR__ . '/app/bootstrap.php';

try {
    $app = createAppContainer(['autoMigrate' => false]);
    /** @var \App\Config\Config $config */
    $config = $app['config'];

    // Validate Telegram webhook secret header if configured
    $expectedSecret = $config->getWebhookSecret();
    if ($expectedSecret !== '' && $expectedSecret !== 'CHANGE_THIS_WEBHOOK_SECRET') {
        $providedSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
        if (!hash_equals($expectedSecret, $providedSecret)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Forbidden']);
            exit;
        }
    }

    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || trim($rawBody) === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Empty request']);
        exit;
    }

    $update = json_decode($rawBody, true);
    if (!is_array($update)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    /** @var \App\Bot\UpdateRouter $router */
    $router = $app['router'];
    $router->handleUpdate($update);

    http_response_code(200);
    echo json_encode(['ok' => true]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Internal server error']);
}
