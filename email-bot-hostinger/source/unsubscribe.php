<?php
declare(strict_types=1);
require __DIR__ . '/lib/bot.php';

$email = strtolower(trim((string)($_REQUEST['e'] ?? '')));
$t = (string)($_REQUEST['t'] ?? '');
$s = settings();
$valid = $email !== '' && hash_equals(unsub_token($s['secret'], $email), $t);
$done = false;
if ($valid && $_SERVER['REQUEST_METHOD'] === 'POST') {
    db()->prepare('INSERT OR IGNORE INTO unsubscribes(email, created_at) VALUES(?, ?)')->execute([$email, time()]);
    db()->prepare('UPDATE recipients SET status = "skipped", error = "Unsubscribed", updated_at = ? WHERE email = ? AND status = "queued"')->execute([time(), $email]);
    $done = true;
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Unsubscribe</title>
<style>body{font-family:Arial,sans-serif;background:#f4f6fa;margin:0}.box{max-width:420px;margin:12vh auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:32px;text-align:center}button{background:#1559b3;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-size:15px;cursor:pointer}</style></head>
<body><div class="box">
<?php if ($done): ?>
  <h2>You are unsubscribed</h2><p>You will not get these emails again.</p>
<?php elseif (!$valid): ?>
  <h2>Link not valid</h2><p>Please use the unsubscribe link from the email.</p>
<?php else: ?>
  <h2>Unsubscribe</h2><p>Stop sending emails to <b><?= h($email) ?></b>?</p>
  <form method="post"><input type="hidden" name="e" value="<?= h($email) ?>"><input type="hidden" name="t" value="<?= h($t) ?>"><button>Yes, unsubscribe me</button></form>
<?php endif; ?>
</div></body></html>
