<?php
/* Email bot core: sends one saved template to a daily list through Zoho Mail.
   tick.php is run once a minute by a Hostinger cron job. Each run sends at most ONE email, and only when
   - it is between the start hour (10 AM) and end hour (9 PM) Pakistan time,
   - at least the gap (5 minutes) has passed since the last email,
   - someone is waiting in the list for today (or an earlier day). */
declare(strict_types=1);

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;

const BOT_TZ = 'Asia/Karachi';
const ZOHO_HOSTS = [
    'smtppro.zoho.com', // business accounts (own domain)
    'smtp.zoho.com',    // personal accounts
    'smtppro.zoho.in', 'smtp.zoho.in',
    'smtppro.zoho.eu', 'smtp.zoho.eu',
    'smtppro.zoho.com.au', 'smtp.zoho.com.au',
];
const BREVO_HOST = 'smtp-relay.brevo.com';
const BOT_VERSION = '2026-12-03.8';
const BREVO_API = 'api.brevo.com'; // smtp_host value when sending with a Brevo API key (HTTPS, never blocked by hosting)
// "Update bot" button downloads the latest files from here.
const UPDATE_BASE = 'https://raw.githubusercontent.com/catalystsolutions6-cmd/Catalyst/claude/project-thread-2xumzf/email-bot-hostinger/source/';
const UPDATE_FILES = ['index.php', 'tick.php', 'unsubscribe.php', 'lib/bot.php'];

function http_get(string $url): ?string
{
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'emailbot-updater']);
        $body = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return ($body !== false && $code === 200) ? (string)$body : null;
    }
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 30, 'header' => "User-Agent: emailbot-updater\r\n"]]));
    return $body === false ? null : $body;
}

/** Download the newest bot files from GitHub and replace these ones. Returns [ok, message]. */
function self_update(): array
{
    $root = dirname(__DIR__);
    $got = [];
    // Ask GitHub for the newest commit first, so we don't get an old cached copy of the files.
    $base = UPDATE_BASE;
    $meta = http_get('https://api.github.com/repos/catalystsolutions6-cmd/Catalyst/commits/claude/project-thread-2xumzf');
    $sha = $meta ? (json_decode($meta, true)['sha'] ?? '') : '';
    if (preg_match('/^[0-9a-f]{40}$/', (string)$sha)) $base = str_replace('/claude/project-thread-2xumzf/', "/$sha/", UPDATE_BASE);
    foreach (UPDATE_FILES as $f) {
        $body = http_get($base . $f);
        if ($body === null || strncmp($body, '<?php', 5) !== 0) return [false, "Could not download $f from GitHub. Nothing was changed."];
        $got[$f] = $body;
    }
    if (!preg_match("/const BOT_VERSION = '([^']+)'/", $got['lib/bot.php'], $m)) return [false, 'Downloaded files look wrong. Nothing was changed.'];
    foreach ($got as $f => $body) {
        $tmp = "$root/$f.new";
        if (file_put_contents($tmp, $body) === false || !rename($tmp, "$root/$f")) return [false, "Could not write $f (file permissions)."];
    }
    if (function_exists('opcache_reset')) @opcache_reset();
    return [true, $m[1] === BOT_VERSION ? "Already up to date (version {$m[1]})." : "Updated to version {$m[1]}."];
}
const DEFAULTS = [
    'admin_hash' => '', 'secret' => '', 'base_url' => '',
    'from_email' => '', 'from_name' => '', 'smtp_host' => '', 'smtp_pass' => '',
    'provider' => 'zoho', 'smtp_user' => '', // provider: zoho (paid Zoho plan) | brevo (free, 300 emails/day)
    'subject' => '', 'body' => '', 'add_unsub' => '1',
    'personal' => '0', // 1 = "personal style": no poster, plain look, no unsubscribe link (helps stay out of Gmail Promotions)
    'body_html' => '', // formatted message from the editor; body keeps a plain-text copy
    'start_hour' => '10', 'end_hour' => '21', 'gap' => '5',
    'poster' => '', 'poster_link' => '', // banner image shown at the top of every email (file in media/)
    'attachments' => '[]', // JSON list of {file, name, size}; files live in data/attachments
    'paused' => '0', 'last_send_at' => '0', 'last_tick_at' => '0', 'last_tick_msg' => '',
];

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dir = dirname(__DIR__) . '/data';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    // Random file name, so the database can't be downloaded even if the server ignored data/.htaccess.
    $found = glob($dir . '/bot-*.sqlite');
    $file = $found ? $found[0] : $dir . '/bot-' . bin2hex(random_bytes(12)) . '.sqlite';
    $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS recipients (
        id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, name TEXT, day TEXT NOT NULL,
        position INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT "queued", error TEXT,
        sent_at INTEGER, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS rec_status_day ON recipients(status, day)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS unsubscribes (email TEXT PRIMARY KEY, created_at INTEGER NOT NULL)');
    $ins = $pdo->prepare('INSERT OR IGNORE INTO settings(key, value) VALUES(?, ?)');
    foreach (DEFAULTS as $k => $v) $ins->execute([$k, $v]);
    $pdo->prepare('UPDATE settings SET value = ? WHERE key = "secret" AND value = ""')->execute([bin2hex(random_bytes(20))]);
    return $pdo;
}

function settings(): array
{
    $out = DEFAULTS;
    foreach (db()->query('SELECT key, value FROM settings') as $r) $out[$r['key']] = $r['value'];
    return $out;
}

function save_settings(array $kv): void
{
    $st = db()->prepare('INSERT INTO settings(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    foreach ($kv as $k => $v) $st->execute([$k, (string)$v]);
}

function now_pk(?int $ts = null): DateTimeImmutable
{
    return (new DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(new DateTimeZone(BOT_TZ));
}
function today_pk(?int $ts = null): string { return now_pk($ts)->format('Y-m-d'); }
function time_pk(int $ts): string { return now_pk($ts)->format('g:i A'); }
function day_after(string $day): string { return (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d'); }

const ATTACH_MAX_TOTAL = 5 * 1024 * 1024; // 5 MB for all files together (bigger emails often land in spam)
const ATTACH_TYPES = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'jpg', 'jpeg', 'png', 'gif', 'zip', 'odt', 'rtf'];

function attach_dir(): string
{
    $d = dirname(__DIR__) . '/data/attachments';
    if (!is_dir($d)) mkdir($d, 0700, true);
    return $d;
}

/** Attachments that still exist on disk: [['file' => ..., 'name' => ..., 'size' => ..., 'path' => ...], ...] */
function attachments(array $s): array
{
    $out = [];
    foreach ((array)json_decode($s['attachments'] ?: '[]', true) as $a) {
        $path = attach_dir() . '/' . basename((string)($a['file'] ?? ''));
        if (is_file($path)) $out[] = $a + ['path' => $path];
    }
    return $out;
}

/** Save uploaded files ($_FILES['files']) as attachments and drop the ones listed in $remove. Returns [added names, errors]. */
function update_attachments(array $s, array $remove = []): array
{
    $list = [];
    foreach (attachments($s) as $a) {
        if (in_array($a['file'], $remove, true)) { @unlink($a['path']); continue; }
        $list[] = $a;
    }
    $total = array_sum(array_column($list, 'size')); $added = []; $errs = [];
    $f = $_FILES['files'] ?? null;
    $n = $f ? count((array)$f['name']) : 0;
    for ($i = 0; $i < $n; $i++) {
        $orig = (string)$f['name'][$i];
        if ($orig === '') continue;
        if ((int)$f['error'][$i] !== UPLOAD_ERR_OK) { $errs[] = "$orig: upload failed (file too big for the hosting?)"; continue; }
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, ATTACH_TYPES, true)) { $errs[] = "$orig: this file type is not allowed"; continue; }
        $size = (int)$f['size'][$i];
        if ($total + $size > ATTACH_MAX_TOTAL) { $errs[] = "$orig: all attachments together must stay under " . human_size(ATTACH_MAX_TOTAL); continue; }
        $name = trim(preg_replace('/[^\w.\- ()]+/u', '_', basename($orig))) ?: "file.$ext";
        $file = bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'][$i], attach_dir() . '/' . $file)) { $errs[] = "$orig: could not save"; continue; }
        $list[] = ['file' => $file, 'name' => $name, 'size' => $size]; $total += $size; $added[] = $name;
    }
    save_settings(['attachments' => json_encode(array_map(fn($a) => ['file' => $a['file'], 'name' => $a['name'], 'size' => $a['size']], $list))]);
    return [$added, $errs];
}

const POSTER_TYPES = ['jpg', 'jpeg', 'png', 'gif'];
const POSTER_MAX = 2 * 1024 * 1024;

/** Public folder for the poster image (email apps must be able to load it from the web). */
function media_dir(): string
{
    $d = dirname(__DIR__) . '/media';
    if (!is_dir($d)) { mkdir($d, 0755, true); @file_put_contents("$d/index.html", ''); }
    return $d;
}

function poster_url(array $s): string
{
    if ($s['poster'] === '' || $s['base_url'] === '' || !is_file(media_dir() . '/' . basename($s['poster']))) return '';
    return rtrim($s['base_url'], '/') . '/media/' . rawurlencode(basename($s['poster']));
}

/** Handle the poster part of the template form. Returns an error or null. */
function update_poster(array $s, bool $remove, string $link): ?string
{
    $link = trim($link);
    if ($link !== '' && !preg_match('#^https?://#i', $link)) $link = 'https://' . $link;
    $new = ['poster_link' => $link];
    $old = $s['poster'] !== '' ? media_dir() . '/' . basename($s['poster']) : '';
    if ($remove) { if ($old) @unlink($old); $new['poster'] = ''; }
    $f = $_FILES['poster'] ?? null;
    $err = null;
    if ($f && (string)$f['name'] !== '') {
        $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
        if ((int)$f['error'] !== UPLOAD_ERR_OK) $err = 'Poster upload failed (file too big for the hosting?)';
        elseif (!in_array($ext, POSTER_TYPES, true) || @getimagesize($f['tmp_name']) === false) $err = 'The poster must be a JPG, PNG or GIF picture';
        elseif ((int)$f['size'] > POSTER_MAX) $err = 'The poster must be under ' . human_size(POSTER_MAX) . ' (smaller pictures load faster and avoid spam)';
        else {
            $file = 'poster-' . bin2hex(random_bytes(6)) . '.' . $ext;
            if (move_uploaded_file($f['tmp_name'], media_dir() . '/' . $file)) {
                if ($old && !$remove) @unlink($old);
                $new['poster'] = $file;
            } else $err = 'Could not save the poster';
        }
    }
    save_settings($new);
    return $err;
}

function human_size(int $b): string { return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int)round($b / 1024)) . ' KB'; }

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function friendly_error(string $msg): string
{
    if (preg_match('/sender.{0,80}(not valid|not verified|validate)|validate your sender/i', $msg)) return 'Brevo has not verified this sender address yet. In Brevo go to Senders, Domains & Dedicated IPs > Senders and verify it (or authenticate the domain), then try again.';
    if (preg_match('/535|auth|credentials|Could not authenticate|Invalid login/i', $msg))
        return "The mail server did not accept the login. For Zoho: check the address, make a new app password, and paste it without spaces. (Zoho's Forever Free plan does not allow sending from apps: use the free Brevo option instead.)";
    if (preg_match('/timed out|timeout|Connection refused|could not connect|Failed to connect/i', $msg))
        return "Could not reach Zoho's mail server from this hosting. Try again in a minute; if it keeps happening, ask Hostinger support to allow outgoing SMTP on port 465.";
    if (preg_match('/550|554|blocked|limit|exceeded/i', $msg)) return 'Zoho refused the email (often a sending limit or blocked account): ' . substr($msg, 0, 200);
    return substr($msg, 0, 300);
}

function mailer(string $host, string $user, string $pass): PHPMailer
{
    $m = new PHPMailer(true);
    $m->isSMTP();
    $m->CharSet = 'UTF-8';
    $m->SMTPAuth = true;
    $m->Username = $user;
    $m->Password = $pass;
    $m->Timeout = 20;
    $test = getenv('MAILBOT_SMTP_TEST'); // local testing only, e.g. 127.0.0.1:2525
    if ($test) {
        [$th, $tp] = explode(':', $test);
        $m->Host = $th; $m->Port = (int)$tp; $m->SMTPSecure = ''; $m->SMTPAutoTLS = false;
    } elseif ($host === BREVO_HOST) {
        $m->Host = $host; $m->Port = 587; $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $m->Host = $host; $m->Port = 465; $m->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
    }
    return $m;
}

/** Log in to Brevo's SMTP relay; returns null when OK, else an error. */
function is_brevo_api_key(string $key): bool { return strncmp($key, 'xkeysib-', 8) === 0; }

/** Call the Brevo API. Returns [http_code, decoded_json_or_null, raw_body]. */
function brevo_api(string $key, string $method, string $path, ?array $body = null): array
{
    $c = curl_init((getenv('MAILBOT_BREVO_API_TEST') ?: 'https://api.brevo.com/v3') . $path); // env override is for local testing only
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['api-key: ' . $key, 'accept: application/json', 'content-type: application/json']];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($c, $opts);
    $raw = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    $err = curl_error($c);
    curl_close($c);
    if ($raw === false) return [0, null, $err];
    return [$code, json_decode((string)$raw, true), (string)$raw];
}

function brevo_api_error(int $code, ?array $j, string $raw): string
{
    $msg = is_array($j) ? (string)($j['message'] ?? $raw) : $raw;
    if (preg_match('/unrecogni[sz]ed IP|IP address/i', $msg)) return 'Brevo blocked this server\'s IP address. In Brevo: top-right menu > Security > Authorised IPs, turn off "IP blocking" (or add the IP it shows), then try again.';
    if ($code === 401) return 'Brevo did not accept the API key. In Brevo: top-right menu > SMTP & API > API Keys tab > Generate a new API key, copy the whole key (starts with xkeysib-).';
    if ($code === 0) return 'Could not reach Brevo from this hosting: ' . substr($msg, 0, 150);
    return friendly_error("Brevo: $msg");
}

function check_brevo(string $login, string $key): ?string
{
    if (is_brevo_api_key($key)) {
        [$code, $j, $raw] = brevo_api($key, 'GET', '/account');
        return $code === 200 ? null : brevo_api_error($code, $j, $raw);
    }
    $m = mailer(BREVO_HOST, $login, $key);
    try {
        if ($m->smtpConnect()) { $m->smtpClose(); return null; }
        return 'Could not log in to Brevo.';
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (preg_match('/authenticate|535|auth/i', $msg)) return 'Brevo did not accept the SMTP login + key. Easiest fix: use a Brevo API key instead (SMTP & API > API Keys > Generate, starts with xkeysib-); then the login box is not needed.';
        if (preg_match('/connect|timed out|timeout|refused/i', $msg)) return 'This hosting could not reach Brevo\'s mail port. Use a Brevo API key instead (SMTP & API > API Keys > Generate a new API key, starts with xkeysib-). It works over normal web traffic, so hosting can\'t block it.';
        return friendly_error($msg);
    } finally { $m->smtpClose(); }
}

/** Log in to Zoho; returns [host, null] or [null, error]. */
function find_working_host(string $user, string $pass): array
{
    @set_time_limit(180);
    $last = '';
    foreach (ZOHO_HOSTS as $host) {
        $m = mailer($host, $user, $pass);
        try {
            if ($m->smtpConnect()) { $m->smtpClose(); return [$host, null]; }
        } catch (Throwable $e) {
            $last = $e->getMessage();
        }
        $m->smtpClose();
        if (getenv('MAILBOT_SMTP_TEST')) break;
    }
    return [null, friendly_error($last)];
}

function unsub_token(string $secret, string $email): string
{
    return substr(hash_hmac('sha256', strtolower($email), $secret), 0, 24);
}

function unsub_link(array $s, string $email): string
{
    return rtrim($s['base_url'], '/') . '/unsubscribe.php?e=' . rawurlencode($email) . '&t=' . unsub_token($s['secret'], $email);
}

function fill(string $t, string $email, ?string $name): string
{
    $name = trim((string)$name);
    $first = $name !== '' ? preg_split('/\s+/', $name)[0] : '';
    $t = preg_replace('/\{\s*first_?name\s*\}/i', $first !== '' ? $first : 'there', $t);
    $t = preg_replace('/\{\s*name\s*\}/i', $name !== '' ? $name : 'there', $t);
    return preg_replace('/\{\s*email\s*\}/i', $email, $t);
}

/** Keep only simple, email-safe formatting from the editor: bold, italic, underline, links, lists, line breaks, colour. */
function sanitize_html(string $html): string
{
    $html = preg_replace('#<(script|style|head|title|iframe|object)[^>]*>.*?</\1>#is', '', $html);
    $html = strip_tags($html, '<b><strong><i><em><u><a><br><p><div><ul><ol><li><span><font><h2><h3>');
    return preg_replace_callback('#<(/?)([a-z0-9]+)([^>]*)>#i', function ($m) {
        $tag = strtolower($m[2]);
        if ($m[1] === '/') return $tag === 'font' ? '</span>' : "</$tag>";
        $attrs = '';
        if ($tag === 'a' && preg_match('#href\s*=\s*["\']?((?:https?:|mailto:)[^"\'\s>]+)#i', $m[3], $h))
            $attrs = ' href="' . htmlspecialchars(html_entity_decode($h[1]), ENT_QUOTES) . '" style="color:#1559b3"';
        $color = '';
        if (preg_match('#color\s*[:=]\s*["\']?\s*(\#[0-9a-f]{3,6}|rgb\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*\))#i', $m[3], $c)) $color = $c[1];
        if ($tag === 'font') return $color ? '<span style="color:' . $color . '">' : '<span>';
        if ($tag === 'span') return $color ? '<span style="color:' . $color . '">' : '<span>';
        if ($tag === 'u') return '<u>';
        return "<$tag$attrs>";
    }, $html) ?? '';
}

/** Plain-text copy of the formatted message (for email apps that don't show formatting). */
function html_to_text(string $html): string
{
    $t = preg_replace('#<a [^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', '$2 ($1)', $html);
    $t = preg_replace('#<li[^>]*>#i', "\n• ", $t);
    $t = preg_replace('#<br\s*/?>|</(p|div|li|h2|h3|ul|ol)>|<(p|div|h2|h3)(\s[^>]*)?>#i', "\n", $t);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
    $t = preg_replace("/[ \t]+\n/", "\n", str_replace("\xc2\xa0", ' ', $t));
    $t = preg_replace("/\n+• /", "\n• ", $t);
    return trim(preg_replace("/\n{3,}/", "\n\n", $t));
}

/** Like fill(), but the names put into HTML are escaped. */
function fill_html(string $t, string $email, ?string $name): string
{
    $name = trim((string)$name);
    $first = $name !== '' ? preg_split('/\s+/', $name)[0] : '';
    $t = preg_replace('/\{\s*first_?name\s*\}/i', h($first !== '' ? $first : 'there'), $t);
    $t = preg_replace('/\{\s*name\s*\}/i', h($name !== '' ? $name : 'there'), $t);
    return preg_replace('/\{\s*email\s*\}/i', h($email), $t);
}

/** Send the template to one person. Throws on failure. */
function send_template(array $s, string $email, ?string $name): void
{
    $subject = fill($s['subject'], $email, $name);
    $rich = trim($s['body_html']) !== '';
    $bodyHtml = $rich ? fill_html($s['body_html'], $email, $name) : nl2br(h(fill($s['body'], $email, $name)));
    $text = $rich ? html_to_text($bodyHtml) : fill($s['body'], $email, $name);
    $personal = $s['personal'] === '1';
    $unsub = !$personal && $s['add_unsub'] === '1' && $s['base_url'] !== '';
    $link = $unsub ? unsub_link($s, $email) : '';
    $brevo = $s['provider'] === 'brevo';
    $pu = $personal ? '' : poster_url($s);
    $poster = '';
    if ($pu !== '') {
        $img = '<img src="' . h($pu) . '" width="600" alt="' . h($s['from_name']) . '" style="display:block;width:100%;max-width:600px;height:auto;border:0;margin:0 0 18px">';
        $poster = $s['poster_link'] !== '' ? '<a href="' . h($s['poster_link']) . '">' . $img . '</a>' : $img;
    }
    $optout = "If you'd rather not hear from us, just reply and let us know.";
    if ($personal) {
        // Looks like a normal one-to-one email: no wrapper styling, no banner, no unsubscribe link.
        $html = '<div>' . $bodyHtml . '</div>' . ($s['add_unsub'] === '1' ? '<p style="color:#777">' . h($optout) . '</p>' : '');
        $plain = $text . ($s['add_unsub'] === '1' ? "\n\n$optout" : '');
    } else {
        $html = '<div style="max-width:600px;font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#111">' . $poster . $bodyHtml . '</div>'
            . ($unsub ? '<p style="margin-top:28px;font-family:Arial,sans-serif;font-size:12px;color:#888">Don\'t want these emails? <a href="' . h($link) . '" style="color:#888">Unsubscribe</a></p>' : '');
        $plain = $text . ($unsub ? "\n\n--\nDon't want these emails? Unsubscribe: $link" : '');
    }
    if ($brevo && is_brevo_api_key($s['smtp_pass'])) {
        $sender = ['email' => $s['from_email']] + ($s['from_name'] !== '' ? ['name' => $s['from_name']] : []);
        $msg = ['sender' => $sender, 'replyTo' => $sender, 'to' => [['email' => $email] + ($name ? ['name' => $name] : [])],
            'subject' => $subject, 'htmlContent' => $html, 'textContent' => $plain];
        $files = attachments($s);
        if ($files) $msg['attachment'] = array_map(fn($a) => ['name' => $a['name'], 'content' => base64_encode((string)file_get_contents($a['path']))], $files);
        if ($unsub) $msg['headers'] = ['List-Unsubscribe' => '<' . $link . '>'];
        [$code, $j, $raw] = brevo_api($s['smtp_pass'], 'POST', '/smtp/email', $msg);
        if ($code < 200 || $code >= 300) throw new RuntimeException(brevo_api_error($code, $j, $raw));
        return;
    }
    $m = mailer($s['smtp_host'], $brevo ? $s['smtp_user'] : $s['from_email'], $s['smtp_pass']);
    $m->setFrom($s['from_email'], $s['from_name']);
    $m->addReplyTo($s['from_email'], $s['from_name']); // replies always come back to the Zoho inbox
    $m->addAddress($email, (string)$name);
    $m->Subject = $subject;
    $m->isHTML(true);
    $m->Body = $html;
    $m->AltBody = $plain;
    if ($unsub) $m->addCustomHeader('List-Unsubscribe', '<' . $link . '>');
    foreach (attachments($s) as $a) $m->addAttachment($a['path'], $a['name']);
    $m->send();
}

function not_ready(array $s): ?string
{
    if ($s['from_email'] === '' || $s['smtp_pass'] === '' || $s['smtp_host'] === '') return 'Email sending is not connected yet';
    if (trim($s['subject']) === '' || trim($s['body']) === '') return 'The email template is empty';
    return null;
}

/** "email", "Name, email", "email, Name" or "Name <email>", one per line. */
function parse_list(string $text): array
{
    $ok = []; $bad = []; $seen = [];
    foreach (preg_split('/[\r\n;]+/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (!preg_match('/[A-Z0-9._%+\'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $line, $mm)) { $bad[] = $line; continue; }
        $email = strtolower($mm[0]);
        if (isset($seen[$email])) continue;
        $seen[$email] = true;
        $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[<>,\t"]/', ' ', str_replace($mm[0], '', $line))));
        $ok[] = ['email' => $email, 'name' => $name !== '' ? $name : null];
    }
    return [$ok, $bad];
}

/** One scheduler step. Sends at most one email. Returns ['done' => bool, 'message' => string]. */
function tick(?int $now = null): array
{
    $now = $now ?? time();
    $r = tick_inner($now);
    save_settings(['last_tick_at' => $now, 'last_tick_msg' => $r['message']]);
    return $r;
}

function tick_inner(int $now): array
{
    $pdo = db();
    $s = settings();
    $pk = now_pk($now);
    $day = $pk->format('Y-m-d');
    $hour = (int)$pk->format('G');
    if ($s['paused'] === '1') return ['done' => true, 'message' => 'Bot is paused'];
    if ($nr = not_ready($s)) return ['done' => true, 'message' => $nr];
    if ($hour < (int)$s['start_hour']) return ['done' => false, 'message' => "Waiting for {$s['start_hour']}:00 Pakistan time"];
    if ($hour >= (int)$s['end_hour']) return ['done' => true, 'message' => 'Sending hours are over for today'];

    // A send that crashed half-way is marked failed after 10 minutes, never sent twice.
    $pdo->prepare('UPDATE recipients SET status = "failed", error = "Stopped while sending; check your Zoho Sent folder", updated_at = ? WHERE status = "sending" AND updated_at < ?')
        ->execute([$now, $now - 600]);

    $cnt = $pdo->prepare('SELECT COUNT(*) FROM recipients WHERE status = "queued" AND day <= ?');
    $cnt->execute([$day]);
    $waiting = (int)$cnt->fetchColumn();
    if ($waiting === 0) return ['done' => true, 'message' => 'Nothing left to send today'];

    // Take the send slot atomically so two runs at the same moment can't both send.
    $gap = (int)$s['gap'] * 60 - 5; // 5 s tolerance for cron jitter
    $slot = $pdo->prepare('UPDATE settings SET value = ? WHERE key = "last_send_at" AND CAST(value AS INTEGER) <= ?');
    $slot->execute([(string)$now, $now - $gap]);
    if ($slot->rowCount() === 0) return ['done' => false, 'message' => "Waiting for the {$s['gap']}-minute gap ($waiting left)"];

    while (true) {
        $q = $pdo->prepare('SELECT * FROM recipients WHERE status = "queued" AND day <= ? ORDER BY day, position, id LIMIT 1');
        $q->execute([$day]);
        $next = $q->fetch();
        if (!$next) return ['done' => true, 'message' => 'Nothing left to send today'];
        $claim = $pdo->prepare('UPDATE recipients SET status = "sending", updated_at = ? WHERE id = ? AND status = "queued"');
        $claim->execute([$now, $next['id']]);
        if ($claim->rowCount() === 0) continue;

        $u = $pdo->prepare('SELECT 1 FROM unsubscribes WHERE email = ?');
        $u->execute([$next['email']]);
        if ($u->fetchColumn()) {
            $pdo->prepare('UPDATE recipients SET status = "skipped", error = "Unsubscribed", updated_at = ? WHERE id = ?')->execute([$now, $next['id']]);
            continue; // skipping costs no gap
        }
        try {
            send_template($s, $next['email'], $next['name']);
            $pdo->prepare('UPDATE recipients SET status = "sent", sent_at = ?, error = NULL, updated_at = ? WHERE id = ?')->execute([time(), time(), $next['id']]);
            return ['done' => $waiting - 1 === 0, 'message' => "Sent to {$next['email']} (" . ($waiting - 1) . ' left)'];
        } catch (Throwable $e) {
            $err = friendly_error($e->getMessage());
            $pdo->prepare('UPDATE recipients SET status = "failed", error = ?, updated_at = ? WHERE id = ?')->execute([$err, time(), $next['id']]);
            return ['done' => $waiting - 1 === 0, 'message' => "Failed for {$next['email']}: $err"];
        }
    }
}
