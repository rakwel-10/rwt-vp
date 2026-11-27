<?php
declare(strict_types=1);
/*
 * GoHighLevel -> portal. POST JSON from a GHL workflow Webhook action.
 *
 * Secret: header X-Webhook-Secret, or "Authorization: Bearer ...", or
 * ?key=... on the URL (GHL's plain Webhook action cannot set headers).
 * Every request is written to webhook_logs.
 */
define('NO_SESSION', true);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/webhook.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(['ok' => false, 'error' => 'POST only'], 405);
}

$raw = (string) file_get_contents('php://input', false, null, 0, 1_000_000);
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = $_POST ?: null;   // form-encoded fallback
}

$given = (string) ($_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '');
if ($given === '' && preg_match('/^Bearer\s+(.+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) {
    $given = $m[1];
}
if ($given === '') {
    $given = (string) ($_GET['key'] ?? ($body['customData']['secret'] ?? ''));
}
$given = trim($given);

$logRaw = $body ? json_encode(wh_redact($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : substr($raw, 0, 2000);
$secret = webhook_secret();

if ($secret === '' || $given === '' || !hash_equals($secret, $given)) {
    if (!rate_limit('wh-bad:' . client_ip(), 30, 3600)) {
        json_out(['ok' => false, 'error' => 'Too many attempts'], 429);
    }
    wh_log('', null, $logRaw, 401, 'rejected', $secret === '' ? 'No webhook secret configured' : 'Wrong or missing secret');
    json_out(['ok' => false, 'error' => 'Unauthorized'], 401);
}
if (!$body) {
    wh_log('', null, $logRaw, 400, 'rejected', 'Body is not JSON');
    json_out(['ok' => false, 'error' => 'Send a JSON body'], 400);
}

$event = wh_parse($body)['event'];
try {
    [$status, $result, $msg, $ref] = handle_webhook($body);
    wh_log($event, $ref, $logRaw, $status, $result, $result === 'ok' ? null : $msg);
    json_out(['ok' => true, 'result' => $result, 'message' => $msg], $status);
} catch (UserError $e) {
    wh_log($event, null, $logRaw, 422, 'rejected', $e->getMessage());
    json_out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('[booking] webhook: ' . $e->getMessage());
    wh_log($event, null, $logRaw, 500, 'error', substr($e->getMessage(), 0, 500));
    json_out(['ok' => false, 'error' => 'Server error; logged'], 500);
}
