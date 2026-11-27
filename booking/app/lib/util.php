<?php
declare(strict_types=1);

/** An error whose message is safe and meant to be shown to the visitor. */
class UserError extends RuntimeException {}

function env(): array
{
    static $env = null;
    if ($env === null) {
        $file = APP_DIR . '/config/env.php';
        if (!is_file($file)) {
            throw new RuntimeException('Missing app/config/env.php');
        }
        $env = require $file;
        $env += ['db_host' => 'localhost', 'dev' => false, 'base_url' => '', 'ghl_notify_url' => '', 'ghl_webhook_secret' => '', 'admin_emails' => ''];
    }
    return $env;
}

function is_dev(): bool
{
    return (bool) env()['dev'];
}

/** HTML-escape. */
function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Lounge-local "now". Every timestamp the app writes goes through here. */
function now(): DateTimeImmutable
{
    if (PHP_SAPI === 'cli' && !empty($GLOBALS['APP_NOW'])) {   // tests pin the clock
        return new DateTimeImmutable($GLOBALS['APP_NOW'], app_tz());
    }
    return new DateTimeImmutable('now', app_tz());
}

function app_tz(): DateTimeZone
{
    static $tz = null;
    return $tz ??= new DateTimeZone(setting('timezone', 'America/New_York'));
}

function ts(?DateTimeInterface $d = null): string
{
    return ($d ?? now())->format('Y-m-d H:i:s');
}

function dt(string $s): DateTimeImmutable
{
    return new DateTimeImmutable($s, app_tz());
}

/** Absolute URL inside the portal: url('book.php') */
function url(string $path = ''): string
{
    $base = rtrim((string) env()['base_url'], '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/booking';
    }
    return $base . '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    header('Location: ' . (preg_match('#^https?://#', $path) ? $path : url($path)), true, 303);
    exit;
}

function json_out($data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function random_token(int $bytes = 32): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function post(string $key, $default = '')
{
    return $_POST[$key] ?? $default;
}

function flash(?string $msg = null, string $kind = 'ok'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = ['msg' => $msg, 'kind' => $kind];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function money(int $cents): string
{
    return '$' . number_format($cents / 100, $cents % 100 ? 2 : 0);
}

/** "Tuesday, December 2" */
function fmt_date(string $ymd): string
{
    return dt($ymd)->format('l, F j');
}

/** "2 p.m." / "9:30 a.m." */
function fmt_time(string $his): string
{
    $d = dt('2000-01-01 ' . $his);
    $s = $d->format('i') === '00' ? $d->format('g') : $d->format('g:i');
    return $s . ($d->format('a') === 'am' ? ' a.m.' : ' p.m.');
}

function hours_label(int $n): string
{
    return $n . ' hour' . ($n === 1 ? '' : 's');
}

/**
 * Fixed-window rate limit. Returns false once $max hits have been made
 * in the current window.
 */
function rate_limit(string $bucket, int $max, int $windowSeconds): bool
{
    $bucket = substr($bucket, 0, 190);
    $now = now();
    return tx(function () use ($bucket, $max, $windowSeconds, $now) {
        $row = q_row('SELECT hits, window_start FROM rate_limits WHERE bucket = ? FOR UPDATE', [$bucket]);
        if (!$row || dt($row['window_start'])->getTimestamp() + $windowSeconds <= $now->getTimestamp()) {
            q('REPLACE INTO rate_limits (bucket, hits, window_start) VALUES (?, 1, ?)', [$bucket, ts($now)]);
            return true;
        }
        if ((int) $row['hits'] >= $max) {
            return false;
        }
        q('UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ?', [$bucket]);
        return true;
    });
}
