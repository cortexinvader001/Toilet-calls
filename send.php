<?php
/**
 * ToiletCall.ca - form handler.
 * Receives the booking / enquiry forms and emails them through the Brevo API,
 * with the customer's photo attached. Settings live in send-config.php (server only).
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function clean(string $v, int $max = 2000): string
{
    $v = trim(str_replace("\0", '', $v));
    return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function brevo(array $cfg, array $payload): bool
{
    $ch = curl_init($cfg['api_url']);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $cfg['brevo_api_key'],
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($code < 200 || $code >= 300) {
        $GLOBALS['brevo_err'] = 'Brevo HTTP ' . $code . ' ' . $err . ' ' . substr((string) $body, 0, 300);
        error_log('ToiletCall send.php: Brevo HTTP ' . $code . ' ' . $err . ' ' . substr((string) $body, 0, 300));
        return false;
    }
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    out(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$cfgFile = __DIR__ . '/send-config.php';
if (!is_file($cfgFile)) {
    error_log('ToiletCall send.php: send-config.php is missing');
    out(500, ['ok' => false, 'error' => 'Form is not set up yet.']);
}
$cfg = require $cfgFile;
$cfg += [
    'api_url' => 'https://api.brevo.com/v3/smtp/email',
    'allowed_hosts' => [],
    'send_customer_copy' => true,
    'rate_limit' => 5,
    'max_photo_bytes' => 3000000,
    'debug' => false,
];
if (empty($cfg['brevo_api_key']) || empty($cfg['to_email']) || empty($cfg['sender_email'])) {
    error_log('ToiletCall send.php: Brevo key, sender or recipient not set');
    out(500, ['ok' => false, 'error' => 'Form is not set up yet.']);
}

// Same-site check: the request must come from one of our own pages.
$src  = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
$host = strtolower((string) parse_url($src, PHP_URL_HOST));
if ($host === '' || !in_array($host, array_map('strtolower', $cfg['allowed_hosts']), true)) {
    out(403, ['ok' => false, 'error' => 'Not allowed.']);
}

// Spam trap: real visitors never tick this hidden box. Pretend success to bots.
if (!empty($_POST['botcheck'])) {
    out(200, ['ok' => true]);
}

// Rate limit per visitor.
$ip   = $_SERVER['REMOTE_ADDR'] ?? 'x';
$rl   = sys_get_temp_dir() . '/tc_rl_' . md5($ip);
$now  = time();
$hits = is_file($rl) ? array_filter(array_map('intval', explode(',', (string) file_get_contents($rl))), fn ($t) => $t > $now - 600) : [];
if (count($hits) >= (int) $cfg['rate_limit']) {
    out(429, ['ok' => false, 'error' => 'Too many requests. Please call us instead.']);
}
$hits[] = $now;
@file_put_contents($rl, implode(',', $hits), LOCK_EX);

// Which form is this?
$kinds = ['Emergency booking', 'Business subscription enquiry', 'Property manager concierge enquiry'];
$kind  = clean((string) ($_POST['form_kind'] ?? ''), 80);
if (!in_array($kind, $kinds, true)) {
    out(400, ['ok' => false, 'error' => 'Unknown form.']);
}

// Collect the fields (everything except system fields).
$skip = ['botcheck', 'form_kind', 'consent', 'photo'];
$fields = [];
foreach ($_POST as $k => $v) {
    if (in_array($k, $skip, true) || !is_string($v) || !preg_match('/^[a-z0-9_]{1,40}$/i', (string) $k)) {
        continue;
    }
    $v = clean($v);
    if ($v !== '') {
        $fields[$k] = $v;
    }
}
$name  = $fields['name'] ?? ($fields['contact_name'] ?? '');
$phone = $fields['phone'] ?? '';
$email = $fields['email'] ?? '';
if ($name === '' || $phone === '' || empty($_POST['consent'])) {
    out(400, ['ok' => false, 'error' => 'Please fill in your name and phone, and tick the consent box.']);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    out(400, ['ok' => false, 'error' => 'That email address does not look right.']);
}
$referral = (($fields['triage'] ?? '') === 'Yes');

// Optional photo.
$attachment = null;
if (!empty($_FILES['photo']) && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    $f = $_FILES['photo'];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > (int) $cfg['max_photo_bytes']) {
        out(400, ['ok' => false, 'error' => 'The photo is too large. Please send a smaller one, or leave it out.']);
    }
    $fi   = new finfo(FILEINFO_MIME_TYPE);
    $mime = $fi->file($f['tmp_name']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? null;
    if ($ext === null || @getimagesize($f['tmp_name']) === false) {
        out(400, ['ok' => false, 'error' => 'Please attach a photo (JPG, PNG, WebP or GIF).']);
    }
    $attachment = [['name' => 'customer-photo-' . date('Ymd-His') . '.' . $ext, 'content' => base64_encode((string) file_get_contents($f['tmp_name']))]];
}

// Build the email to the owner.
$rows = '';
$text = '';
foreach ($fields as $k => $v) {
    $label = ucfirst(str_replace('_', ' ', $k));
    $rows .= '<tr><td style="padding:6px 12px;border-bottom:1px solid #e3eaf1;font-weight:bold;vertical-align:top;white-space:nowrap">' . h($label) . '</td><td style="padding:6px 12px;border-bottom:1px solid #e3eaf1">' . nl2br(h($v)) . '</td></tr>';
    $text .= $label . ': ' . $v . "\n";
}
$subject = ($referral ? 'REFERRAL request: ' : '') . $kind . ' - ' . $name;
$html = '<div style="font-family:Arial,sans-serif;color:#0a0c12"><h2 style="margin:0 0 8px">' . h($kind) . '</h2>'
      . ($referral ? '<p style="background:#fff3c2;padding:8px 12px;border-radius:6px"><strong>The customer answered YES to the pipe/leak question.</strong> This may need a licensed plumber referral, not a cleaning visit.</p>' : '')
      . '<table style="border-collapse:collapse;font-size:14px">' . $rows . '</table>'
      . ($attachment ? '<p>Photo attached.</p>' : '')
      . '<p style="color:#55627f;font-size:12px">Sent from the ToiletCall.ca website.</p></div>';

$payload = [
    'sender'      => ['name' => $cfg['sender_name'] ?? 'ToiletCall.ca', 'email' => $cfg['sender_email']],
    'to'          => [['email' => $cfg['to_email'], 'name' => $cfg['to_name'] ?? 'ToiletCall']],
    'subject'     => $subject,
    'htmlContent' => $html,
    'textContent' => $kind . "\n\n" . $text,
    'tags'        => ['website-form'],
];
if ($email !== '') {
    $payload['replyTo'] = ['email' => $email, 'name' => $name];
}
if ($attachment) {
    $payload['attachment'] = $attachment;
}

if (!brevo($cfg, $payload)) {
    $resp = ['ok' => false, 'error' => 'Sorry, that did not send. Please call us instead.'];
    if (!empty($cfg['debug'])) {
        $resp['detail'] = $GLOBALS['brevo_err'] ?? 'unknown';
    }
    out(502, $resp);
}

// Short confirmation to the customer (best effort; never blocks the booking).
if ($cfg['send_customer_copy'] && $email !== '') {
    $first = explode(' ', $name)[0];
    brevo($cfg, [
        'sender'      => $payload['sender'],
        'to'          => [['email' => $email, 'name' => $name]],
        'replyTo'     => ['email' => $cfg['to_email'], 'name' => $cfg['to_name'] ?? 'ToiletCall'],
        'subject'     => 'We got your request - ToiletCall.ca',
        'htmlContent' => '<div style="font-family:Arial,sans-serif;color:#0a0c12"><p>Hi ' . h($first) . ',</p><p>Thank you. We have your request and will be in touch soon. For the fastest help, call us' . (!empty($cfg['phone']) ? ' on <strong>' . h($cfg['phone']) . '</strong>' : '') . '.</p><p style="color:#55627f;font-size:12px">ToiletCall is a toilet cleaning and rescue service, not a plumbing company.</p></div>',
        'tags'        => ['website-confirmation'],
    ]);
}

out(200, ['ok' => true]);
