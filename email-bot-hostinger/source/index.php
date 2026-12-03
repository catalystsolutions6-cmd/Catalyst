<?php
declare(strict_types=1);
require __DIR__ . '/lib/bot.php';

ini_set('session.cookie_httponly', '1');
session_name('emailbot');
session_start();

$s = settings();
$self = strtok($_SERVER['REQUEST_URI'] ?? 'index.php', '?');
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$base = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
if ($s['base_url'] !== $base) { save_settings(['base_url' => $base]); $s['base_url'] = $base; }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

function flash(string $type, string $msg, array $values = []): void { $_SESSION['flash'] = [$type, $msg, $values]; }
function back(string $to): void { header('Location: ' . $to); exit; }

$loggedIn = !empty($_SESSION['admin']) && $s['admin_hash'] !== '';

// ---------- actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) back($self);
    $a = (string)($_POST['action'] ?? '');
    $p = fn(string $k) => trim((string)($_POST[$k] ?? ''));

    if ($a === 'setup' && $s['admin_hash'] === '') {
        if (strlen($p('password')) < 6) { flash('error', 'Choose a password of at least 6 characters'); back($self); }
        save_settings(['admin_hash' => password_hash($p('password'), PASSWORD_DEFAULT)]);
        session_regenerate_id(true); $_SESSION['admin'] = 1; back($self);
    }
    if ($a === 'login') {
        usleep(300000);
        if ($s['admin_hash'] !== '' && password_verify($p('password'), $s['admin_hash'])) { session_regenerate_id(true); $_SESSION['admin'] = 1; }
        else flash('error', 'Wrong password');
        back($self);
    }
    if (!$loggedIn) back($self);

    switch ($a) {
        case 'logout':
            $_SESSION = []; session_destroy(); back($self);
        case 'connect':
            $provider = $p('provider') === 'brevo' ? 'brevo' : 'zoho';
            $email = strtolower($p('from_email'));
            $login = $p('smtp_user');
            $typed = preg_replace('/\s+/', '', (string)($_POST['smtp_pass'] ?? ''));
            $same = $provider === $s['provider'] && $email === $s['from_email'] && ($provider === 'zoho' || $login === $s['smtp_user'] || $s['smtp_host'] === BREVO_API);
            $pass = $typed !== '' ? $typed : ($same ? $s['smtp_pass'] : '');
            $vals = ['from_email' => $email, 'from_name' => $p('from_name'), 'smtp_user' => $login, 'provider' => $provider];
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('error', 'Enter your email address (the one people will see and reply to)', $vals); back($self . '#zoho'); }
            if ($provider === 'brevo') {
                if ($pass === '') { flash('error', 'Paste the Brevo API key (starts with xkeysib-)', $vals); back($self . '#zoho'); }
                $api = is_brevo_api_key($pass);
                if (!$api && $login === '') { flash('error', 'That looks like an SMTP key, which also needs the SMTP login. Easier: paste a Brevo API key (starts with xkeysib-) instead.', $vals); back($self . '#zoho'); }
                if ($err = check_brevo($login, $pass)) { flash('error', $err, $vals); back($self . '#zoho'); }
                save_settings(['provider' => 'brevo', 'from_email' => $email, 'from_name' => $p('from_name'), 'smtp_user' => $api ? '' : $login, 'smtp_pass' => $pass, 'smtp_host' => $api ? BREVO_API : BREVO_HOST]);
                flash('ok', 'Connected to Brevo. Now press "Send test email now" to check that Brevo accepts your sender address.'); back($self . '#zoho');
            }
            if ($pass === '') { flash('error', 'Paste the Zoho app password', $vals); back($self . '#zoho'); }
            [$host, $err] = find_working_host($email, $pass);
            if (!$host) { flash('error', $err, $vals); back($self . '#zoho'); }
            save_settings(['provider' => 'zoho', 'from_email' => $email, 'from_name' => $p('from_name'), 'smtp_user' => '', 'smtp_pass' => $pass, 'smtp_host' => $host]);
            flash('ok', "Connected to Zoho ($host)."); back($self . '#zoho');
        case 'template':
            $subject = $p('subject');
            $html = sanitize_html((string)($_POST['body_html'] ?? ''));
            $body = html_to_text($html);
            if ($subject === '' || $body === '') { flash('error', 'Write both the subject and the message', ['subject' => $subject, 'body_html' => $html]); back($self . '#template'); }
            save_settings(['subject' => $subject, 'body' => $body, 'body_html' => $html, 'add_unsub' => isset($_POST['add_unsub']) ? '1' : '0', 'personal' => ($_POST['style'] ?? '') === 'personal' ? '1' : '0']);
            $pErr = update_poster(settings(), isset($_POST['remove_poster']), (string)($_POST['poster_link'] ?? ''));
            [$added, $errs] = update_attachments(settings(), array_map('strval', (array)($_POST['remove_files'] ?? [])));
            if ($pErr) $errs[] = $pErr;
            $cnt = count(attachments(settings()));
            $msgT = 'Template saved' . ($added ? ' with ' . implode(', ', $added) : '') . '. Every automatic email will use it' . ($cnt ? " with $cnt attachment" . ($cnt > 1 ? 's' : '') : '') . '.';
            flash($errs ? 'error' : 'ok', $msgT . ($errs ? ' Problem: ' . implode('. ', $errs) : '')); back($self . '#template');
        case 'test':
            $s = settings();
            if ($nr = not_ready($s)) { flash('error', $nr); back($self . '#template'); }
            $to = strtolower($p('to')) ?: $s['from_email'];
            try { send_template($s, $to, 'Test Name'); flash('ok', "Test email sent to $to. Check that inbox (and Spam)."); }
            catch (Throwable $e) { flash('error', friendly_error($e->getMessage())); }
            back($self . '#template');
        case 'add':
            $day = $p('day');
            [$ok, $bad] = parse_list((string)($_POST['list'] ?? ''));
            $vals = ['list' => (string)($_POST['list'] ?? ''), 'day' => $day];
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) { flash('error', 'Pick the send date', $vals); back($self . '#add'); }
            if (!$ok) { flash('error', 'No email addresses found. Paste one per line.', $vals); back($self . '#add'); }
            $pdo = db();
            $isUnsub = $pdo->prepare('SELECT 1 FROM unsubscribes WHERE email = ?');
            $isDup = $pdo->prepare('SELECT 1 FROM recipients WHERE day = ? AND email = ? AND status IN ("queued","sending","sent")');
            $pos = $pdo->prepare('SELECT COALESCE(MAX(position), 0) FROM recipients WHERE day = ?');
            $pos->execute([$day]); $n = (int)$pos->fetchColumn();
            $ins = $pdo->prepare('INSERT INTO recipients(email, name, day, position, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?)');
            $added = 0; $unsub = 0; $dup = 0;
            $pdo->beginTransaction();
            foreach ($ok as $r) {
                $isUnsub->execute([$r['email']]); if ($isUnsub->fetchColumn()) { $unsub++; continue; }
                $isDup->execute([$day, $r['email']]); if ($isDup->fetchColumn()) { $dup++; continue; }
                $ins->execute([$r['email'], $r['name'], $day, ++$n, time(), time()]); $added++;
            }
            $pdo->commit();
            $notes = array_filter([
                $unsub ? "$unsub skipped (unsubscribed)" : '',
                $dup ? "$dup already in that day's list" : '',
                $bad ? count($bad) . ' line(s) had no email: ' . implode(' | ', array_slice($bad, 0, 3)) : '',
            ]);
            flash('ok', "Added $added people for $day." . ($notes ? ' ' . implode('. ', $notes) . '.' : '')); back($self . '#add');
        case 'remove':
            db()->prepare('DELETE FROM recipients WHERE id = ? AND status IN ("queued","failed","skipped")')->execute([(int)$_POST['id']]); back($self . '#lists');
        case 'clear':
            db()->prepare('DELETE FROM recipients WHERE day = ? AND status = "queued"')->execute([$p('day')]); back($self . '#lists');
        case 'retry':
            db()->prepare('UPDATE recipients SET status = "queued", error = NULL WHERE day = ? AND status = "failed"')->execute([$p('day')]); back($self . '#lists');
        case 'pause':
            save_settings(['paused' => $p('paused') === '1' ? '1' : '0']); back($self);
        case 'attach':
            [$added, $errs] = update_attachments($s);
            if ($errs) flash('error', ($added ? 'Added ' . implode(', ', $added) . '. ' : '') . implode('. ', $errs));
            elseif ($added) flash('ok', 'Attached ' . implode(', ', $added) . '. Every email will include it.');
            else flash('error', 'Choose a file first');
            back($self . '#template');
        case 'detach':
            $keep = [];
            foreach (attachments($s) as $a) {
                if ($a['file'] === basename($p('file'))) @unlink($a['path']);
                else $keep[] = ['file' => $a['file'], 'name' => $a['name'], 'size' => $a['size']];
            }
            save_settings(['attachments' => json_encode($keep)]);
            flash('ok', 'Attachment removed.'); back($self . '#template');
        case 'selfupdate':
            [$okU, $msgU] = self_update();
            flash($okU ? 'ok' : 'error', $msgU); back($self . '#settings');
        case 'blocklist':
            [$ok] = parse_list((string)($_POST['blocked'] ?? ''));
            $pdo = db(); $pdo->beginTransaction();
            $pdo->exec('DELETE FROM unsubscribes');
            $ins = $pdo->prepare('INSERT OR IGNORE INTO unsubscribes(email, created_at) VALUES(?, ?)');
            foreach ($ok as $r) $ins->execute([$r['email'], time()]);
            $pdo->exec('UPDATE recipients SET status = "skipped", error = "On the do-not-email list" WHERE status = "queued" AND email IN (SELECT email FROM unsubscribes)');
            $pdo->commit();
            flash('ok', 'Do-not-email list saved (' . count($ok) . ' addresses).'); back($self . '#settings');
        case 'password':
            if (strlen($p('new_password')) < 6) { flash('error', 'Choose a password of at least 6 characters'); back($self . '#settings'); }
            save_settings(['admin_hash' => password_hash($p('new_password'), PASSWORD_DEFAULT)]);
            flash('ok', 'Admin password changed.'); back($self . '#settings');
    }
    back($self);
}

[$fType, $fMsg, $fVals] = $_SESSION['flash'] ?? [null, null, []];
unset($_SESSION['flash']);
$v = fn(string $k, string $def = '') => h($fVals[$k] ?? $def);
$csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
$note = $fMsg ? '<div class="note ' . ($fType === 'ok' ? 'ok' : 'err') . '">' . ($fType === 'ok' ? '✓ ' : '') . h($fMsg) . '</div>' : '';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Email bot</title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f4f6fa;color:#0f172a;font-size:14px}
header{background:#0b2a57;color:#fff;padding:14px 20px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
header b{font-size:18px}main{max-width:1150px;margin:0 auto;padding:20px 16px 60px}
.card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:20px;margin-bottom:20px}
.grid{display:grid;gap:20px;grid-template-columns:1fr 1fr}.grid .card{margin:0}@media(max-width:860px){.grid{grid-template-columns:1fr}}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:20px}.stat{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px}
.stat small{color:#64748b;text-transform:uppercase;font-size:11px}.stat div{font-size:22px;font-weight:700;margin-top:4px}@media(max-width:600px){.stats{grid-template-columns:1fr}}
h2{margin:0 0 4px;font-size:18px}.sub{color:#64748b;margin:0 0 14px}
label{display:block;font-weight:600;margin:10px 0 4px}input[type=text],input[type=email],input[type=password],input[type=date],textarea{width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:10px;font:inherit;background:#fff}
textarea{min-height:150px}.mono{font-family:ui-monospace,Consolas,monospace}
button,.btn{display:inline-block;border:0;border-radius:8px;padding:10px 16px;font:inherit;font-weight:600;cursor:pointer;background:#1559b3;color:#fff;margin-top:12px}
.btn-o{background:#f39a1e}.btn-g{background:#fff;color:#0f172a;border:1px solid #cbd5e1}.btn-s{padding:6px 10px;margin:0}.link{background:none;color:#dc2626;padding:0;margin:0;font-weight:400;font-size:12px}
.note{border-radius:8px;padding:12px;margin:12px 0}.ok{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}.err{background:#fef2f2;color:#b91c1c;border:1px solid #fecaca}.warn{background:#fffbeb;color:#92400e;border:1px solid #fde68a}
.hint{color:#64748b;font-size:12px;margin-top:4px}table{width:100%;border-collapse:collapse}td{padding:10px;border-top:1px solid #f1f5f9;vertical-align:top}
.badge{border-radius:99px;padding:2px 10px;font-size:12px;font-weight:700}.queued{background:#fef3c7;color:#92400e}.sending{background:#e0f2fe;color:#075985}.sent{background:#dcfce7;color:#166534}.failed{background:#fee2e2;color:#b91c1c}.skipped{background:#e2e8f0;color:#334155}
.dayhead{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:6px}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end}
.tb{display:flex;flex-wrap:wrap;gap:4px;border:1px solid #cbd5e1;border-bottom:0;border-radius:8px 8px 0 0;padding:6px;background:#f8fafc}
.tb button,.tbc{margin:0;padding:5px 10px;background:#fff;color:#0f172a;border:1px solid #cbd5e1;border-radius:6px;font-weight:400;cursor:pointer;display:inline-flex;align-items:center;gap:4px;font-size:13px}
.tbc input{width:22px;height:18px;border:0;padding:0;background:none}
.editor{min-height:200px;border:1px solid #cbd5e1;border-radius:0 0 8px 8px;padding:10px;background:#fff;line-height:1.6;outline:none;overflow-wrap:anywhere}
.editor:focus{border-color:#1559b3}.editor:empty:before{content:attr(data-ph);color:#94a3b8}.editor a{color:#1559b3}
.atts{border:1px solid #e2e8f0;border-radius:8px;padding:6px 10px;background:#f8fafc}.att{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:4px 0}
code.cmd{display:block;background:#0f172a;color:#e2e8f0;padding:10px;border-radius:8px;word-break:break-all;margin-top:6px}
.login{max-width:380px;margin:12vh auto}
</style></head><body>
<?php if (!$loggedIn): ?>
<div class="card login">
  <?php if ($s['admin_hash'] === ''): ?>
    <h2>Set up the Email bot</h2><p class="sub">Choose a password for this page. You'll use it every time you open the bot.</p>
    <form method="post"><?= $csrf ?><input type="hidden" name="action" value="setup">
      <label>New password</label><input type="password" name="password" required minlength="6" autofocus>
      <button>Save password</button></form>
  <?php else: ?>
    <h2>Email bot</h2><p class="sub">Enter your Email bot password.</p>
    <form method="post"><?= $csrf ?><input type="hidden" name="action" value="login">
      <label>Password</label><input type="password" name="password" required autofocus>
      <button>Log in</button></form>
  <?php endif; ?>
  <?= $note ?>
</div>
<?php else:
    $now = time(); $today = today_pk($now); $hour = (int)now_pk($now)->format('G');
    $start = (int)$s['start_hour']; $end = (int)$s['end_hour']; $gap = (int)$s['gap'];
    $weekAgo = (new DateTimeImmutable($today))->modify('-7 days')->format('Y-m-d');
    $q = db()->prepare('SELECT * FROM recipients WHERE day >= ? OR status = "queued" ORDER BY day DESC, position LIMIT 1000');
    $q->execute([$weekAgo]); $rows = $q->fetchAll();
    $waitingNow = count(array_filter($rows, fn($r) => $r['status'] === 'queued' && $r['day'] <= $today));
    $sentToday = count(array_filter($rows, fn($r) => $r['status'] === 'sent' && $r['sent_at'] && today_pk((int)$r['sent_at']) === $today));
    $nr = not_ready($s); $paused = $s['paused'] === '1';
    $cronOk = (int)$s['last_tick_at'] > $now - 180;
    $defaultDay = $hour < $start ? $today : day_after($today);
    if ($paused) $status = 'Paused: nothing will be sent until you resume.';
    elseif ($nr) $status = "Not ready: $nr.";
    elseif ($waitingNow === 0) $status = "Ready. Add emails and they go out from $start:00 AM on their date, one every $gap minutes.";
    elseif ($hour < $start) $status = "$waitingNow waiting. Sending starts today at $start:00 AM (Pakistan time).";
    elseif ($hour >= $end) $status = "$waitingNow waiting. Sending hours are over; they go out tomorrow from $start:00 AM.";
    else {
        $next = max($now, (int)$s['last_send_at'] + $gap * 60);
        $status = "Sending now: $waitingNow waiting, next email around " . time_pk($next) . '. All done around ' . time_pk($next + ($waitingNow - 1) * $gap * 60) . '.';
    }
    $days = array_values(array_unique(array_column($rows, 'day')));
    $cronCmd = '/usr/bin/php ' . __DIR__ . '/tick.php';
?>
<header><b>✉️ Email bot</b>
  <div class="row">
    <form method="post"><?= $csrf ?><input type="hidden" name="action" value="pause"><input type="hidden" name="paused" value="<?= $paused ? '0' : '1' ?>"><button class="btn-s <?= $paused ? 'btn-o' : 'btn-g' ?>"><?= $paused ? '▶ Resume bot' : '⏸ Pause bot' ?></button></form>
    <form method="post"><?= $csrf ?><input type="hidden" name="action" value="logout"><button class="btn-s btn-g">Log out</button></form>
  </div>
</header>
<main>
  <?= $note ?>
  <div class="note <?= $paused || $nr ? 'warn' : 'ok' ?>"><b><?= h($status) ?></b>
    <div class="hint">Every day at <?= $start ?>:00 AM Pakistan time the bot sends your template to that day's list, one person every <?= $gap ?> minutes, <?= $s['provider'] === 'brevo' ? 'through Brevo with your address as the sender. Replies come to your Zoho inbox; sent emails are listed below (and in Brevo), not in Zoho "Sent".' : 'from your Zoho Mail. Sent emails appear in your Zoho "Sent" folder and replies come to your Zoho inbox.' ?> <?php $sa = attachments($s); if ($sa) echo '📎 Each email includes ' . count($sa) . ' attachment' . (count($sa) > 1 ? 's' : '') . ': ' . h(implode(', ', array_column($sa, 'name'))) . '.'; ?></div></div>
  <?php if (!$cronOk): ?>
  <div class="note warn"><b>The timer (cron job) is not running yet<?= (int)$s['last_tick_at'] ? ': last run ' . h(time_pk((int)$s['last_tick_at'])) : '' ?>.</b>
    In Hostinger hPanel go to <b>Advanced → Cron Jobs</b>, choose <b>Custom</b>, paste the command below, set it to run <b>every minute</b> (all five boxes <code>*</code>) and save.
    <code class="cmd"><?= h($cronCmd) ?></code></div>
  <?php endif; ?>

  <div class="stats">
    <div class="stat"><small>Sent today</small><div><?= $sentToday ?></div></div>
    <div class="stat"><small>Waiting (today)</small><div><?= $waitingNow ?></div></div>
    <div class="stat"><small>Sending through</small><div><?= $s['smtp_host'] ? ($s['provider'] === 'brevo' ? 'Brevo' : 'Zoho') : 'Not connected' ?></div><span class="hint"><?= h($s['from_email']) ?></span></div>
  </div>

  <div class="grid">
    <div class="card" id="add">
      <h2>1. Add today's emails</h2><p class="sub">Paste the list each day. Each address gets the template once.</p>
      <form method="post"><?= $csrf ?><input type="hidden" name="action" value="add">
        <label>Emails, one per line</label>
        <textarea name="list" class="mono" required placeholder="ahmed@company.com&#10;Sara Khan, sara@shop.pk&#10;Bilal <bilal@gmail.com>"><?= $v('list') ?></textarea>
        <div class="hint">Paste straight from Excel or WhatsApp. A name next to the email is optional.</div>
        <div class="row"><div><label>Send on</label><input type="date" name="day" required min="<?= h($today) ?>" value="<?= $v('day', $defaultDay) ?>"></div><button class="btn-o">Add to list</button></div>
      </form>
    </div>
    <div class="card" id="template">
      <h2>2. Email template</h2><p class="sub">Write it once. Change it any time.</p>
      <form method="post" id="tplform" enctype="multipart/form-data"><?= $csrf ?><input type="hidden" name="action" value="template">
        <label>Subject</label><input type="text" name="subject" required value="<?= $v('subject', $s['subject']) ?>" placeholder="e.g. Quick question, {first_name}">
        <?php $pers = $s['personal'] === '1'; ?>
        <label>Email style</label>
        <div class="atts">
          <label style="font-weight:400;margin:2px 0"><input type="radio" name="style" value="designed" <?= $pers ? '' : 'checked' ?>> <b>Designed</b>: poster on top + unsubscribe link (looks like a newsletter; Gmail usually puts these in <i>Promotions</i>)</label>
          <label style="font-weight:400;margin:2px 0"><input type="radio" name="style" value="personal" <?= $pers ? 'checked' : '' ?>> <b>Personal</b>: looks like a normal email typed by you, no poster (best chance of reaching the <i>Primary</i> inbox)</label>
        </div>
        <?php $pu = poster_url($s); ?>
        <label>🖼️ Poster / banner (shown at the top of every email)</label>
        <div class="atts">
          <?php if ($pu): ?><img src="<?= h($pu) ?>" alt="" style="display:block;max-width:100%;max-height:220px;border-radius:6px;margin:4px 0">
            <label class="hint" style="margin:4px 0;font-weight:400;color:#dc2626"><input type="checkbox" name="remove_poster"> remove poster</label>
          <?php else: ?><div class="hint">No poster yet.</div><?php endif; ?>
          <label style="font-weight:400;margin-top:6px"><?= $pu ? 'Change' : 'Add' ?> poster: <input type="file" name="poster" accept=".jpg,.jpeg,.png,.gif"></label>
          <label style="font-weight:400">When someone clicks the poster, open (optional): <input type="text" name="poster_link" value="<?= h($s['poster_link']) ?>" placeholder="https://catsols.com"></label>
          <div class="hint">JPG or PNG, under 2 MB. Best width: 1200 pixels (like 1200 × 628).</div>
        </div>
        <label>Message</label>
        <?php $edHtml = $fVals['body_html'] ?? ($s['body_html'] !== '' ? $s['body_html'] : nl2br(h($s['body']))); ?>
        <div class="tb">
          <button type="button" data-c="bold" title="Bold"><b>B</b></button>
          <button type="button" data-c="italic" title="Italic"><i>I</i></button>
          <button type="button" data-c="underline" title="Underline"><u>U</u></button>
          <button type="button" data-c="insertUnorderedList" title="Bullet list">• List</button>
          <button type="button" data-c="link" title="Add a link">🔗 Link</button>
          <label class="tbc" title="Text colour">A<input type="color" id="tbcolor" value="#d00000"></label>
          <button type="button" data-c="removeFormat" title="Remove formatting">✕ Clear</button>
        </div>
        <div id="editor" class="editor" contenteditable="true" data-ph="Hi {first_name}, ..."><?= $edHtml /* already sanitized when saved */ ?></div>
        <input type="hidden" name="body_html" id="body_html">
        <div class="hint">Select words, then press <b>B</b> (bold), <i>I</i> (italic) or <u>U</u> (underline). Shortcuts: Ctrl+B, Ctrl+I, Ctrl+U.</div>
        <div class="hint">Optional: {name}, {first_name} and {email} are replaced for each person (if no name was given, it says "there").</div>
        <?php $atts = attachments($s); ?>
        <label>📎 Attachments: saved, and sent with <u>every</u> automatic email</label>
        <div class="atts">
        <?php foreach ($atts as $a): ?>
          <div class="att"><span>📎 <b><?= h($a['name']) ?></b> <span class="hint">(<?= h(human_size((int)$a['size'])) ?>)</span></span>
            <label class="hint" style="margin:0;font-weight:400;color:#dc2626"><input type="checkbox" name="remove_files[]" value="<?= h($a['file']) ?>"> remove</label></div>
        <?php endforeach; ?>
        <?php if (!$atts): ?><div class="hint">No attachments saved yet.</div><?php endif; ?>
        </div>
        <label style="font-weight:400;margin-top:8px">Add files: <input type="file" name="files[]" multiple accept=".<?= implode(',.', ATTACH_TYPES) ?>"></label>
        <div class="hint">PDF, Word, Excel, PowerPoint, images or zip, up to <?= h(human_size(ATTACH_MAX_TOTAL)) ?> in total. Choose files, then press <b>Save template</b>: they stay saved until you tick "remove".</div>
        <label style="font-weight:400"><input type="checkbox" name="add_unsub" <?= $s['add_unsub'] === '1' ? 'checked' : '' ?>> Add an opt-out line at the bottom (Designed: "Unsubscribe" link. Personal: "just reply and let us know")</label>
        <button>Save template</button>
      </form>
      <hr style="border:0;border-top:1px solid #e2e8f0;margin:18px 0 6px">
      <form method="post" class="row"><?= $csrf ?><input type="hidden" name="action" value="test">
        <div style="flex:1;min-width:200px"><label>Send a test to</label><input type="email" name="to" placeholder="<?= h($s['from_email'] ?: 'your email') ?>"></div>
        <button class="btn-g">Send test email now</button></form>
    </div>
  </div>

  <?php $prov = $fVals['provider'] ?? $s['provider']; $isB = $prov === 'brevo'; ?>
  <div class="card" id="zoho" style="margin-top:20px">
    <h2>3. Email sending connection</h2>
    <p class="sub">Emails go out with your address as the sender, and replies come to your Zoho inbox either way.</p>
    <form method="post"><?= $csrf ?><input type="hidden" name="action" value="connect">
      <label style="font-weight:400"><input type="radio" name="provider" value="brevo" <?= $isB ? 'checked' : '' ?> onchange="sw()"> <b>Brevo</b>: free, up to 300 emails a day (use this with Zoho's free plan)</label>
      <label style="font-weight:400;margin-top:4px"><input type="radio" name="provider" value="zoho" <?= $isB ? '' : 'checked' ?> onchange="sw()"> <b>Zoho Mail</b>: needs a paid Zoho plan (Mail Lite or higher)</label>
      <div class="grid" style="gap:12px">
        <div><label>Your email (sender)</label><input type="email" name="from_email" required value="<?= $v('from_email', $s['from_email']) ?>" placeholder="you@catsols.com"></div>
        <div><label>Sender name</label><input type="text" name="from_name" value="<?= $v('from_name', $s['from_name']) ?>" placeholder="e.g. Catalyst Solutions"></div>
      </div>
      <div id="b-fields" style="<?= $isB ? '' : 'display:none' ?>">
        <div class="hint" style="margin-top:8px">In Brevo: top-right menu → <b>SMTP &amp; API</b> → <b>API Keys</b> tab → <b>Generate a new API key</b>. Copy the whole key (it starts with <code>xkeysib-</code>) and paste it below.</div>
        <details style="margin-top:6px"><summary class="hint">Using an SMTP key instead?</summary>
          <label>Brevo SMTP login</label><input type="text" name="smtp_user" class="mono" value="<?= $v('smtp_user', $s['smtp_user']) ?>" placeholder="e.g. 8a1b2c001@smtp-brevo.com"></details>
      </div>
      <label><span id="pw-label"><?= $isB ? 'Brevo API key' : 'Zoho app password' ?></span> <?= $s['smtp_host'] ? '(saved; leave empty to keep it)' : '' ?></label>
      <input type="password" name="smtp_pass" class="mono" autocomplete="off" placeholder="<?= $s['smtp_host'] ? '••••••••••••' : 'paste it here' ?>">
      <button><?= $s['smtp_host'] ? 'Save & re-check' : 'Connect' ?></button>
    </form>
    <script>function sw(){var b=document.querySelector('input[name=provider][value=brevo]').checked;document.getElementById('b-fields').style.display=b?'':'none';document.getElementById('pw-label').textContent=b?'Brevo API key':'Zoho app password';}</script>
  </div>

  <div id="lists">
  <?php foreach ($days as $d):
      $list = array_values(array_filter($rows, fn($r) => $r['day'] === $d));
      $c = fn($st) => count(array_filter($list, fn($r) => $r['status'] === $st));
      $label = $d === $today ? 'Today' : ($d === day_after($today) ? 'Tomorrow' : $d); ?>
    <div class="card">
      <div class="dayhead"><div><b><?= h($label) ?></b> <span class="hint"><?= count($list) ?> people · <?= $c('sent') ?> sent · <?= $c('queued') ?> waiting<?= $c('failed') ? ' · ' . $c('failed') . ' failed' : '' ?></span></div>
        <div class="row">
          <?php if ($c('failed')): ?><form method="post"><?= $csrf ?><input type="hidden" name="action" value="retry"><input type="hidden" name="day" value="<?= h($d) ?>"><button class="btn-s btn-g">Retry failed</button></form><?php endif; ?>
          <?php if ($c('queued')): ?><form method="post" onsubmit="return confirm('Remove everyone still waiting for this day?')"><?= $csrf ?><input type="hidden" name="action" value="clear"><input type="hidden" name="day" value="<?= h($d) ?>"><button class="btn-s btn-g" style="color:#dc2626">Remove waiting</button></form><?php endif; ?>
        </div></div>
      <table>
      <?php foreach ($list as $r): ?>
        <tr><td><b><?= h($r['email']) ?></b><?= $r['name'] ? '<div class="hint">' . h($r['name']) . '</div>' : '' ?></td>
          <td><span class="badge <?= h($r['status']) ?>"><?= $r['status'] === 'queued' ? 'waiting' : h($r['status']) ?></span></td>
          <td class="hint"><?= $r['sent_at'] ? h(time_pk((int)$r['sent_at'])) : h($r['error']) ?></td>
          <td style="text-align:right"><?php if (!in_array($r['status'], ['sent', 'sending'], true)): ?><form method="post"><?= $csrf ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="link">Remove</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </table>
    </div>
  <?php endforeach; ?>
  </div>

  <div class="card" id="settings">
    <h2>Settings</h2>
    <form method="post" class="row" style="float:right"><?= $csrf ?><input type="hidden" name="action" value="selfupdate"><button class="btn-s btn-g">⟳ Update bot</button></form>
    <p class="hint">Version <?= h(BOT_VERSION) ?></p>
    <p class="sub">Timer: <?= $cronOk ? '✓ running (last check ' . h(time_pk((int)$s['last_tick_at'])) . ': ' . h($s['last_tick_msg']) . ')' : 'not running yet, see the yellow box above' ?>.</p>
    <?php $blocked = implode("\n", array_column(db()->query('SELECT email FROM unsubscribes ORDER BY email')->fetchAll(), 'email')); ?>
    <form method="post"><?= $csrf ?><input type="hidden" name="action" value="blocklist">
      <label>Do-not-email list</label>
      <textarea name="blocked" class="mono" style="min-height:90px" placeholder="people who replied 'stop' or unsubscribed, one per line"><?= h($blocked) ?></textarea>
      <div class="hint">The bot never emails these addresses. People who click "Unsubscribe" are added automatically; add anyone who replies asking to stop.</div>
      <button class="btn-g">Save list</button></form>
    <form method="post" class="row"><?= $csrf ?><input type="hidden" name="action" value="password">
      <div style="flex:1;min-width:200px"><label>Change this page's password</label><input type="password" name="new_password" minlength="6" required></div><button class="btn-g">Change password</button></form>
    <p class="hint" style="margin-top:14px">Cron command (Hostinger → Advanced → Cron Jobs → Custom, every minute):</p><code class="cmd"><?= h($cronCmd) ?></code>
  </div>
</main>
<?php endif; ?>
<script>
(function(){
  var ed=document.getElementById('editor'); if(!ed) return;
  document.querySelectorAll('.tb button').forEach(function(b){
    b.addEventListener('mousedown',function(e){e.preventDefault();});
    b.addEventListener('click',function(){
      var c=b.getAttribute('data-c');
      if(c==='link'){var u=prompt('Link address (https://...)','https://');if(!u||u==='https://')return;if(!/^(https?:|mailto:)/i.test(u))u='https://'+u;document.execCommand('createLink',false,u);}
      else document.execCommand(c,false,null);
      ed.focus();
    });
  });
  var col=document.getElementById('tbcolor');
  var saved=null;
  ed.addEventListener('keyup',keep);ed.addEventListener('mouseup',keep);
  function keep(){var s=window.getSelection();if(s.rangeCount)saved=s.getRangeAt(0);}
  col.addEventListener('input',function(){if(saved){var s=window.getSelection();s.removeAllRanges();s.addRange(saved);}document.execCommand('foreColor',false,col.value);});
  document.getElementById('tplform').addEventListener('submit',function(){document.getElementById('body_html').value=ed.innerHTML;});
})();
</script>
</body></html>
