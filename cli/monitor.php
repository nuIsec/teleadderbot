<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once dirname(__DIR__) . '/app/bootstrap.php';

$app = createAppContainer(['autoMigrate' => true]);
/** @var \App\Services\AccountMonitorService $monitor */
$monitor = $app['accountMonitor'];

$summary = $monitor->monitorAll();
fwrite(STDOUT, sprintf(
    "Monitor run complete: checked=%d healthy=%d reauth_needed=%d errors=%d\n",
    $summary['checked'],
    $summary['healthy'],
    $summary['reauth_needed'],
    $summary['errors']
));
