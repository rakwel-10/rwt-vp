<?php
declare(strict_types=1);

/*
 * Loaded first by every page, API endpoint and cron script.
 */

define('APP_DIR', __DIR__);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('The booking portal needs PHP 8.1 or newer (this server runs ' . PHP_VERSION . ').');
}

foreach (['util', 'db', 'settings', 'migrate', 'accounts', 'credits', 'bookings', 'availability', 'ghl', 'csrf', 'auth', 'view', 'avatar'] as $lib) {
    require APP_DIR . '/lib/' . $lib . '.php';
}

error_reporting(E_ALL);
ini_set('display_errors', is_dev() ? '1' : '0');
ini_set('log_errors', '1');

/* Anything unexpected: log it, show a calm page, never a stack trace. */
set_exception_handler(function (Throwable $e) {
    error_log('[booking] ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $e . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    if (is_dev()) {
        echo '<pre>' . h((string) $e) . '</pre>';
        return;
    }
    echo '<!doctype html><meta charset="utf-8"><title>Something went wrong</title>'
       . '<p style="font:16px/1.5 system-ui;max-width:32rem;margin:15vh auto;padding:0 1.5rem">'
       . 'Something went wrong on our side. Please try again in a moment. If it keeps happening, email '
       . '<a href="mailto:hello@radiantwave.com">hello@radiantwave.com</a>.</p>';
});

ensure_schema();
ensure_env_admins();
date_default_timezone_set(setting('timezone', 'America/New_York'));

if (PHP_SAPI !== 'cli' && !defined('NO_SESSION')) {
    start_session();
}

/* Post queued GHL messages after the response has gone to the browser. */
register_shutdown_function(function () {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    flush_request_outbox();
});
