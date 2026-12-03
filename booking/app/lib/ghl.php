<?php
declare(strict_types=1);

/*
 * Outgoing messages. The portal never sends email itself: it posts each
 * event to a GoHighLevel workflow (an "Inbound Webhook" trigger), and the
 * workflow sends the email or text from hello@radiantwave.com.
 *
 * notify() writes the message to notification_outbox inside the same
 * transaction as the change it describes, so a booking can never exist
 * without its confirmation queued. Messages are posted at the end of the
 * request; anything GHL does not accept is retried by cron with back-off.
 */

/**
 * Every field any message can carry. Each message sends all of them (blank
 * when they do not apply), so one sample request in GHL shows them all.
 */
const NOTIFY_FIELDS = [
    'link', 'link_expires_minutes', 'link_expires_hours', 'link_expires_days', 'first_time',
    'tier_name', 'previous_tier', 'hours_added', 'hours_total', 'hours_forfeited', 'use_by',
    'unlimited', 'guest_passes',
    'booking_id', 'visit_date', 'visit_time', 'visit_end_time', 'visit_hours', 'visit_start_iso',
    'guest', 'guest_name', 'hours_used', 'calendar_url', 'manage_url',
    'refunded', 'hours_returned', 'guest_pass_returned', 'previous_date', 'previous_time',
];

/** Queue a message for GHL. */
function notify(int $userId, string $event, array $data = [], ?int $bookingId = null): int
{
    q('INSERT INTO notification_outbox (user_id, booking_id, event, payload, status, attempts, next_attempt_at, created_at)
       VALUES (?, ?, ?, ?, "pending", 0, ?, ?)',
      [$userId, $bookingId, $event, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ts(), ts()]);
    $id = (int) db()->lastInsertId();
    $GLOBALS['__outbox_now'][] = $id;
    return $id;
}

function ghl_notify_url(): string
{
    return trim((string) (setting('ghl_notify_url', '') ?: (env()['ghl_notify_url'] ?? '')));
}

/** The JSON GHL receives: contact fields at the top, then the event's own. */
function outbox_body(array $row): array
{
    $u = user_by_id((int) $row['user_id']);
    $parts = preg_split('/\s+/', trim((string) $u['full_name']), 2);
    return [
        'event'          => $row['event'],
        'message_id'     => (int) $row['id'],
        'email'          => $u['email'],
        'full_name'      => $u['full_name'],
        'first_name'     => $parts[0] ?? '',
        'last_name'      => $parts[1] ?? '',
        'phone'          => (string) $u['phone'],
        'ghl_contact_id' => (string) $u['ghl_contact_id'],
        'plan'           => plan_label($u),
        'portal_url'     => url(''),
    ] + (json_decode($row['payload'], true) ?: []) + array_fill_keys(NOTIFY_FIELDS, '');
}

/**
 * Try to deliver one queued message. Returns true when GHL accepted it.
 * With no GHL URL configured the message simply waits, without using up
 * its retries.
 */
function deliver_outbox(array $row): bool
{
    $target = ghl_notify_url();
    if ($target === '') {
        return false;
    }
    $body = json_encode(outbox_body($row), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ch = curl_init($target);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($code >= 200 && $code < 300) {
        q('UPDATE notification_outbox SET status = "sent", attempts = attempts + 1, sent_at = ?, last_error = NULL WHERE id = ?',
          [ts(), $row['id']]);
        return true;
    }
    $attempts = (int) $row['attempts'] + 1;
    // 1, 5, 15, 60 minutes, then every 6 hours; give up after 10 tries.
    $delays = [1, 5, 15, 60, 360];
    $wait = $delays[min($attempts - 1, count($delays) - 1)];
    $msg = $err !== '' ? $err : ('HTTP ' . $code . ': ' . substr((string) $resp, 0, 300));
    q('UPDATE notification_outbox SET status = ?, attempts = ?, last_error = ?, next_attempt_at = ? WHERE id = ?',
      [$attempts >= 10 ? 'failed' : 'pending', $attempts, substr($msg, 0, 500),
       ts(now()->modify("+$wait minutes")), $row['id']]);
    return false;
}

/** Deliver what this request queued. Called once the page has been sent. */
function flush_request_outbox(): void
{
    $ids = $GLOBALS['__outbox_now'] ?? [];
    $GLOBALS['__outbox_now'] = [];
    if (!$ids || db()->inTransaction()) {
        return;
    }
    foreach ($ids as $id) {
        $row = q_row('SELECT * FROM notification_outbox WHERE id = ? AND status = "pending"', [$id]);
        if ($row) {
            try {
                deliver_outbox($row);
            } catch (Throwable $e) {
                error_log('[booking] outbox ' . $id . ': ' . $e->getMessage());
            }
        }
    }
}

/** Retry everything that is due. Cron. Returns [sent, stillWaiting]. */
function deliver_due_outbox(int $limit = 100): array
{
    $sent = 0;
    $rows = q_all('SELECT * FROM notification_outbox WHERE status = "pending" AND next_attempt_at <= ? ORDER BY id LIMIT ' . (int) $limit, [ts()]);
    foreach ($rows as $row) {
        if (deliver_outbox($row)) {
            $sent++;
        }
    }
    return [$sent, count($rows) - $sent];
}
