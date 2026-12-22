<?php
declare(strict_types=1);
// CLI cron: php scripts/cron.php  (suggested daily)
// Runs the anomaly rules over the last 7 days and queues high-severity alerts.
// Email is NOT connected, so alerts stay 'queued_not_sent' — never 'sent'.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__) . '/app/lib.php';
$result = run_cron(db());
echo 'alerts_queued_not_sent=' . $result['alerts_queued_not_sent'] . PHP_EOL;
