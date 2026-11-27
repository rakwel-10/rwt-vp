<?php
declare(strict_types=1);

/*
 * Shared pieces of the admin pages. Loaded only by admin/*.php.
 * Membership changes made by staff go through the same code as GHL's
 * webhooks (handle_webhook), so a manual "start", "refill" or "cancel"
 * behaves exactly like the automatic one, emails included.
 */
require_once APP_DIR . '/lib/webhook.php';

function admin_start(string $title, string $nav, array $admin, array $o = []): void
{
    page_start($title . ' · Admin', ['user' => $admin, 'admin' => true, 'nav' => $nav, 'page_class' => 'page--wide'] + $o);
}

/** Run one admin POST action; UserError becomes a flash message. Always redirects. */
function admin_action(callable $fn, string $back): never
{
    csrf_check();
    try {
        $msg = $fn();
        if (is_string($msg) && $msg !== '') {
            flash($msg);
        }
    } catch (UserError $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($back);
}

/** A client found by email, or a UserError the form can show. */
function client_by_email_or_fail(string $email): array
{
    $u = user_by_email($email);
    if (!$u) {
        throw new UserError('No client with the email ' . $email . '. Add them on the Clients page first.');
    }
    return $u;
}

/**
 * Apply a membership / package event to a client exactly as if GHL had sent it.
 *   $event  purchase | renewal | upgrade | cancellation | payment_failed
 */
function admin_event(array $client, string $event, ?string $tierSlug = null): string
{
    $body = [
        'email' => $client['email'],
        'contact_id' => (string) $client['ghl_contact_id'],
        'full_name' => $client['full_name'],
        'customData' => array_filter([
            'event_type' => $event,
            'tier_slug' => $tierSlug,
            'ref' => 'admin-' . $client['id'] . '-' . bin2hex(random_bytes(4)),
        ]),
    ];
    [, $result, $msg] = handle_webhook($body);
    return $result === 'ok' ? $msg : 'Nothing changed: ' . strtolower($msg) . '.';
}

/** Emails of every client, for the client pickers (datalist). */
function client_email_options(): string
{
    $out = '';
    foreach (q_all("SELECT email, full_name FROM users WHERE is_active = 1 ORDER BY full_name LIMIT 2000") as $r) {
        $out .= '<option value="' . h($r['email']) . '">' . h($r['full_name']) . '</option>';
    }
    return '<datalist id="client-emails">' . $out . '</datalist>';
}

/** <select> of hours of the day, "9 a.m." ... */
function hour_options(int $selected, int $from = 6, int $to = 22): string
{
    $o = '';
    for ($h = $from; $h <= $to; $h++) {
        $o .= '<option value="' . $h . '"' . ($h === $selected ? ' selected' : '') . '>' . h(fmt_time(sprintf('%02d:00:00', $h))) . '</option>';
    }
    return $o;
}

function status_pill(string $status): string
{
    $map = [
        'confirmed' => ['Booked', 'pill--ok'], 'completed' => ['Visited', ''], 'no_show' => ['No-show', 'pill--warn'],
        'cancelled' => ['Cancelled', ''], 'ok' => ['OK', 'pill--ok'], 'duplicate' => ['Duplicate', ''],
        'rejected' => ['Rejected', 'pill--warn'], 'error' => ['Error', 'pill--warn'],
        'pending' => ['Waiting', ''], 'sent' => ['Sent', 'pill--ok'], 'failed' => ['Failed', 'pill--warn'],
        'active' => ['Active', 'pill--ok'], 'past_due' => ['Payment due', 'pill--warn'], 'none' => ['No membership', ''],
    ];
    [$label, $cls] = $map[$status] ?? [ucfirst(str_replace('_', ' ', $status)), ''];
    return '<span class="pill ' . $cls . '">' . h($label) . '</span>';
}

/** "Previous / Next" links for a paged list. */
function pager(int $page, bool $hasMore, array $query = []): string
{
    if ($page <= 1 && !$hasMore) {
        return '';
    }
    $self = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
    $link = fn(int $p) => h($self . '?' . http_build_query($query + ['p' => $p]));
    return '<p class="pager">'
        . ($page > 1 ? '<a class="btn btn--sm btn--quiet" href="' . $link($page - 1) . '">Newer</a>' : '')
        . ($hasMore ? '<a class="btn btn--sm btn--quiet" href="' . $link($page + 1) . '">Older</a>' : '')
        . '</p>';
}
