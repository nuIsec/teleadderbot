<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

$app = createAppContainer(['autoMigrate' => true]);
/** @var \App\Config\Config $config */
$config = $app['config'];

foreach (['database_path', 'sessions_path', 'logs_path', 'exports_path'] as $dirKey) {
    $dir = $config->getStoragePath($dirKey);
    if ($dir !== '' && !is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
}

fwrite(STDOUT, "Database initialized successfully (driver: " . strtoupper($config->getDatabaseDriver()) . ").\n");
