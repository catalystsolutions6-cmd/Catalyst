<?php
/* Run once a minute by the Hostinger cron job (or by any free web cron with ?key=...).
   Sends at most one email per run, only within the bot's rules. */
declare(strict_types=1);
require __DIR__ . '/lib/bot.php';

if (PHP_SAPI !== 'cli') {
    $s = settings();
    if (!hash_equals($s['secret'], (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('Forbidden'); }
    header('Content-Type: application/json');
}
@set_time_limit(120);
$r = tick();
echo json_encode($r), "\n";
