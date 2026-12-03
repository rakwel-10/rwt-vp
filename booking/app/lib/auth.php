<?php
declare(strict_types=1);

/*
 * Sign-in by one-time email link.
 *
 * The raw token exists only in the link GHL emails; the database keeps its
 * SHA-256. Opening a link shows a "Continue" button rather than signing in
 * on the spot, because mail scanners (Outlook Safe Links and others) open
 * every link in an email - a link used up by the scanner would be dead by
 * the time the guest clicks it. The POST behind that button is what uses it.
 */

function app_secret(): string
{
    return (string) setting('app_secret', '');
}

/* ------------------------------------------------------------- sessions */

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $dir = APP_DIR . '/storage/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
    }
    $days = setting_int('session_days', 30);
    $secure = !is_dev();
    ini_set('session.gc_maxlifetime', (string) ($days * 86400));
    ini_set('session.use_strict_mode', '1');
    session_name('rwl_booking');
    session_set_cookie_params([
        'lifetime' => $days * 86400,
        'path'     => parse_url(url(''), PHP_URL_PATH) ?: '/booking/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        $id = (int) ($_SESSION['uid'] ?? 0);
        if ($id) {
            $u = user_by_id($id);
            if ($u && (int) $u['is_active'] && ($u['role'] === 'admin' || ($_SESSION['role'] ?? '') !== 'admin')) {
                $user = $u;
            } else {
                unset($_SESSION['uid']);
            }
        }
    }
    return $user;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '';
        redirect('login.php');
    }
    if (!$u['policy_accepted_at'] && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'welcome.php') {
        redirect('welcome.php');
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        message_page('Staff only', 'Staff', 'only.', '<p class="lede">This part of the portal is for Lounge staff.</p><p><a class="btn" href="' . h(url('dashboard.php')) . '">Back to my hours</a></p>', $u, 403);
    }
    return $u;
}

function sign_in(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $user['id'];
    $_SESSION['role'] = $user['role'];
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [ts(), $user['id']]);
}

function sign_out(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/** After sign-in, go back to where the guest was heading (inside the portal only). */
function after_login_path(?string $wanted = null): string
{
    $wanted = $wanted ?: ($_SESSION['after_login'] ?? '');
    unset($_SESSION['after_login']);
    $base = parse_url(url(''), PHP_URL_PATH) ?: '/booking/';
    if (is_string($wanted) && str_starts_with($wanted, $base) && !str_contains($wanted, '//') && !preg_match('/[\r\n]/', $wanted)) {
        return substr($wanted, strlen($base));
    }
    return (($_SESSION['role'] ?? '') === 'admin') ? 'admin/' : 'dashboard.php';
}

/* ---------------------------------------------------------------- links */

/** Make a sign-in link for a guest. Returns the full URL. */
function create_login_link(array $user, string $purpose = 'login', ?string $redirectTo = null): string
{
    $raw = random_token(32);
    $minutes = $purpose === 'welcome'
        ? setting_int('welcome_link_hours', 2160) * 60
        : setting_int('login_link_minutes', 20);
    q('INSERT INTO login_tokens (user_id, token_hash, purpose, redirect_to, expires_at, created_ip, created_at)
       VALUES (?, ?, ?, ?, ?, ?, ?)',
      [$user['id'], hash('sha256', $raw), $purpose, $redirectTo, ts(now()->modify("+$minutes minutes")),
       PHP_SAPI === 'cli' ? null : client_ip(), ts()]);
    return url('auth.php?t=' . $raw);
}

/** The token row and its user, if the link is still good. */
function find_login_token(string $raw): ?array
{
    if ($raw === '' || strlen($raw) > 100) {
        return null;
    }
    return q_row('SELECT t.*, u.email, u.full_name, u.policy_accepted_at, u.is_active
                  FROM login_tokens t JOIN users u ON u.id = t.user_id
                  WHERE t.token_hash = ? AND t.used_at IS NULL AND t.expires_at > ? AND u.is_active = 1',
                 [hash('sha256', $raw), ts()]);
}

/** Use a link exactly once. Returns the user on success. */
function consume_login_token(string $raw): ?array
{
    $tok = find_login_token($raw);
    if (!$tok) {
        return null;
    }
    $n = q('UPDATE login_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL', [ts(), $tok['id']])->rowCount();
    if ($n !== 1) {
        return null;
    }
    // One link signs you in; any other unused links for this guest stop working.
    q('UPDATE login_tokens SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [ts(), $tok['user_id']]);
    return user_by_id((int) $tok['user_id']) + ['_redirect' => $tok['redirect_to']];
}

/**
 * Someone typed their email on the sign-in page. Sends a link if we know
 * them; says the same thing either way so the page cannot be used to find
 * out who is a customer. Returns the link in local development only.
 */
function request_login_link(string $email): ?string
{
    $email = normalize_email($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new UserError('Please enter a valid email address.');
    }
    if (!rate_limit('login-ip:' . client_ip(), 20, 3600) || !rate_limit('login-email:' . $email, 5, 3600)) {
        throw new UserError('Too many sign-in links requested. Please wait a while and try again.');
    }
    $user = user_by_email($email);
    if (!$user || !(int) $user['is_active']) {
        return null;
    }
    $link = tx(function () use ($user) {
        $link = create_login_link($user, 'login', $_SESSION['after_login'] ?? null);
        notify((int) $user['id'], 'login_link', [
            'link' => $link,
            'link_expires_minutes' => setting_int('login_link_minutes', 20),
        ]);
        return $link;
    });
    return is_dev() ? $link : null;
}
