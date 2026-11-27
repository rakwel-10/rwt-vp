<?php
declare(strict_types=1);

/*
 * Capacity, booking windows and the booking life cycle.
 *
 * A visit starts on the hour and runs 1..max_visit_hours consecutive hours.
 * Every hour it covers needs enough free chairs (2 with a guest), must be
 * inside opening hours and outside any blackout. Booking, cancelling and
 * rescheduling all run under one server-wide lock, so the last chair can
 * only ever go to one person.
 */

const BOOKING_LOCK = 'rwl_booking_capacity';

/** Statuses that hold a chair. */
const SEAT_STATUSES = "('confirmed','completed','no_show')";

function visit_start(string $date, int $hour): DateTimeImmutable
{
    return dt($date)->setTime($hour, 0);
}

function booking_start(array $b): DateTimeImmutable
{
    return dt($b['booking_date'] . ' ' . $b['start_time']);
}

function booking_end(array $b): DateTimeImmutable
{
    return booking_start($b)->modify('+' . (int) $b['duration_hours'] . ' hours');
}

function booking_by_id(int $id): ?array
{
    return q_row('SELECT * FROM bookings WHERE id = ?', [$id]);
}

/** Chairs taken in each hour of a day: [9 => 3, 10 => 5, ...] */
function seats_taken(string $date, ?int $ignoreBookingId = null): array
{
    $taken = [];
    $rows = q_all('SELECT id, HOUR(start_time) AS h, duration_hours, seats_used FROM bookings
                   WHERE booking_date = ? AND status IN ' . SEAT_STATUSES, [$date]);
    foreach ($rows as $r) {
        if ($ignoreBookingId !== null && (int) $r['id'] === $ignoreBookingId) {
            continue;
        }
        for ($i = 0; $i < (int) $r['duration_hours']; $i++) {
            $h = (int) $r['h'] + $i;
            $taken[$h] = ($taken[$h] ?? 0) + (int) $r['seats_used'];
        }
    }
    return $taken;
}

/** Hours of a day that are blacked out: [12 => 'Private event', ...]; all hours if the whole day is. */
function blackout_hours(string $date): array
{
    $out = [];
    foreach (q_all('SELECT * FROM blackout_dates WHERE blackout_date = ?', [$date]) as $b) {
        if ($b['start_time'] === null) {
            for ($h = 0; $h < 24; $h++) {
                $out[$h] = $b['reason'] ?: 'Closed';
            }
            continue;
        }
        $from = (int) substr($b['start_time'], 0, 2);
        $toT = $b['end_time'] ?? '23:59:59';
        $to = (int) substr($toT, 0, 2) + ((int) substr($toT, 3, 2) > 0 ? 1 : 0);
        for ($h = $from; $h < $to; $h++) {
            $out[$h] = $b['reason'] ?: 'Closed';
        }
    }
    return $out;
}

/**
 * Free chairs in each opening hour of a day, before any per-guest rules.
 * Returns ['open'=>bool, 'hours'=>[hour => freeChairs], 'capacity'=>int].
 * Blacked-out hours show 0 free chairs.
 */
function day_capacity(string $date, ?int $ignoreBookingId = null): array
{
    $day = dt($date);
    $oh = opening_hours($day);
    if (!$oh) {
        return ['open' => false, 'hours' => [], 'capacity' => setting_int('chair_capacity', 8)];
    }
    $cap = setting_int('chair_capacity', 8);
    $taken = seats_taken($date, $ignoreBookingId);
    $black = blackout_hours($date);
    $hours = [];
    for ($h = $oh[0]; $h < $oh[1]; $h++) {
        $hours[$h] = isset($black[$h]) ? 0 : max(0, $cap - ($taken[$h] ?? 0));
    }
    return ['open' => count(array_diff_key($hours, $black)) > 0, 'hours' => $hours, 'capacity' => $cap];
}

/**
 * Start times a visit of $duration hours needing $seats chairs can use.
 * Returns [hour => fewestFreeChairsAcrossTheVisit], earliest first.
 * Hours already past (plus the minimum notice) are left out.
 */
function open_starts(string $date, int $duration, int $seats, ?int $ignoreBookingId = null, bool $applyNotice = true): array
{
    $cap = day_capacity($date, $ignoreBookingId);
    $earliest = now()->modify('+' . setting_int('min_notice_minutes', 60) . ' minutes');
    $out = [];
    foreach ($cap['hours'] as $h => $free) {
        $min = PHP_INT_MAX;
        for ($i = 0; $i < $duration; $i++) {
            $min = min($min, $cap['hours'][$h + $i] ?? -1);
        }
        if ($min < $seats) {
            continue;
        }
        if ($applyNotice && visit_start($date, $h) < $earliest) {
            continue;
        }
        $out[$h] = $min;
    }
    return $out;
}

/**
 * Everything that decides whether this guest may book at all, and how.
 * Returns ['ok'=>bool, 'reason'=>string, 'unlimited'=>bool, 'horizon'=>DateTimeImmutable, ...]
 */
function booking_rights(array $user): array
{
    $r = [
        'ok' => true, 'reason' => '',
        'unlimited' => is_unlimited_member($user),
        'horizon' => booking_horizon($user),
        'guest' => can_bring_guest($user),
        'max_hours' => setting_int('max_visit_hours', 3),
    ];
    if (!(int) $user['is_active']) {
        return ['ok' => false, 'reason' => 'This account is paused. Please contact us.'] + $r;
    }
    if ($r['unlimited']) {
        $cap = setting_int('unlimited_active_cap', 5);
        if (active_unlimited_bookings((int) $user['id']) >= $cap) {
            return ['ok' => false, 'reason' => "You already have $cap upcoming visits booked, the most Vita Radiate allows at once. A place opens as soon as one is completed or cancelled."] + $r;
        }
        return $r;
    }
    if (balance_summary($user)['total'] <= 0) {
        $why = $user['membership_status'] === 'past_due'
            ? 'Your membership payment did not go through, so membership hours are paused until it is updated.'
            : 'You have no Lounge hours left to book with.';
        return ['ok' => false, 'reason' => $why] + $r;
    }
    return $r;
}

/**
 * Check a requested visit against every rule. Throws UserError with a
 * message for the guest; returns the visit's end time when it is allowed.
 *   $o['admin']  staff booking: skip the plan window and minimum notice
 */
function validate_visit(array $user, string $date, int $hour, int $duration, bool $guest, array $o = [], ?int $ignoreBookingId = null): DateTimeImmutable
{
    $admin = !empty($o['admin']);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || dt($date)->format('Y-m-d') !== $date) {
        throw new UserError('Please choose a valid date.');
    }
    $maxH = setting_int('max_visit_hours', 3);
    if ($duration < 1 || $duration > $maxH) {
        throw new UserError("A visit can be 1 to $maxH hours.");
    }
    $start = visit_start($date, $hour);
    $end = $start->modify("+$duration hours");

    if (!$admin) {
        if ($start < now()->modify('+' . setting_int('min_notice_minutes', 60) . ' minutes')) {
            throw new UserError('That time has already passed or is too soon to book online.');
        }
        if (dt($date) > booking_horizon($user)) {
            throw new UserError('That date is beyond your booking window of ' . window_days(user_priority($user)) . ' days.');
        }
    }

    $seats = $guest ? 2 : 1;
    $starts = open_starts($date, $duration, $seats, $ignoreBookingId, !$admin);
    if (!isset($starts[$hour])) {
        throw new UserError($guest
            ? 'There are not two chairs free for every hour of that visit. Please choose another time.'
            : 'That time is no longer available. Please choose another.');
    }

    if ($guest && !can_bring_guest($user)) {
        throw new UserError('Bringing a guest needs a guest pass, which your plan does not have this month.');
    }

    if (is_unlimited_member($user)) {
        $cap = setting_int('unlimited_active_cap', 5);
        $active = active_unlimited_bookings((int) $user['id']) - ($ignoreBookingId && (int) (booking_by_id($ignoreBookingId)['is_unlimited'] ?? 0) ? 1 : 0);
        if ($active >= $cap) {
            throw new UserError("Vita Radiate allows $cap upcoming visits at a time.");
        }
    } elseif (credits_available_for($user, $end) < $duration) {
        $have = credits_available_for($user, $end);
        throw new UserError($have > 0
            ? 'You have ' . hours_label($have) . ' that can be used on that date, not enough for a ' . hours_label($duration) . ' visit.'
            : 'None of your hours can be used on that date. Hour passes must be used before they expire.');
    }
    return $end;
}

/**
 * Book a visit. Returns the new booking row.
 *   $o['source']      client | admin | walk_in
 *   $o['actor_id']    admin who made it
 *   $o['guest_name']  required when bringing a guest
 *   $o['note']        admin note
 *   $o['notify']      false to skip the confirmation message
 */
function create_booking(array $user, string $date, int $hour, int $duration, bool $guest, array $o = []): array
{
    $source = $o['source'] ?? 'client';
    $actor = $o['actor_id'] ?? null;
    $guestName = trim((string) ($o['guest_name'] ?? ''));
    if ($guest && $guestName === '') {
        throw new UserError('Please enter your guest\'s name. Everyone in the room is registered at booking.');
    }

    $booking = with_lock(BOOKING_LOCK, function () use ($user, $date, $hour, $duration, $guest, $o, $source, $actor, $guestName) {
        return tx(function () use ($user, $date, $hour, $duration, $guest, $o, $source, $actor, $guestName) {
            $user = q_row('SELECT * FROM users WHERE id = ? FOR UPDATE', [$user['id']]);
            $end = validate_visit($user, $date, $hour, $duration, $guest, ['admin' => $source !== 'client'], $o['ignore_booking_id'] ?? null);
            $unlimited = is_unlimited_member($user);

            q('INSERT INTO bookings
                 (user_id, booking_date, start_time, duration_hours, seats_used, used_guest_pass, guest_name,
                  credits_deducted, is_unlimited, source, status, rescheduled_from_id, admin_note, created_by, created_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "confirmed", ?, ?, ?, ?, ?)',
              [$user['id'], $date, sprintf('%02d:00:00', $hour), $duration, $guest ? 2 : 1, $guest ? 1 : 0,
               $guest ? mb_substr($guestName, 0, 160) : null, $unlimited ? 0 : $duration, $unlimited ? 1 : 0,
               $source, $o['rescheduled_from_id'] ?? null, $o['note'] ?? null, $actor, ts(), ts()]);
            $id = (int) db()->lastInsertId();

            if (!$unlimited) {
                deduct_credits($user, $id, $duration, $end, $actor);
            }
            if ($guest) {
                use_guest_pass($user, $id, $actor);
            }
            $b = booking_by_id($id);
            if (($o['notify'] ?? true) && $source !== 'walk_in') {
                notify((int) $user['id'], 'booking_confirmed', booking_payload($b), $id);
            }
            return $b;
        });
    });
    return $booking;
}

/** Hours until a booking starts (negative once it has begun). */
function hours_until(array $b): float
{
    return (booking_start($b)->getTimestamp() - now()->getTimestamp()) / 3600;
}

function within_free_cancel_window(array $b): bool
{
    return hours_until($b) >= setting_int('cancel_window_hours', 24);
}

/**
 * Cancel a visit.
 *   $mode  'auto'    refund only if cancelled at least cancel_window_hours ahead
 *          'refund'  admin: always refund
 *          'forfeit' admin: never refund
 * Returns ['booking'=>row, 'refunded'=>bool, 'hours'=>int, 'guest_pass'=>bool]
 */
function cancel_booking(array $b, string $mode = 'auto', ?int $actorId = null, bool $notify = true): array
{
    return with_lock(BOOKING_LOCK, function () use ($b, $mode, $actorId, $notify) {
        return tx(function () use ($b, $mode, $actorId, $notify) {
            $b = q_row('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$b['id']]);
            if ($b['status'] !== 'confirmed') {
                throw new UserError('This visit is not an upcoming booking, so it cannot be cancelled.');
            }
            $refund = $mode === 'refund' || ($mode === 'auto' && within_free_cancel_window($b));
            $hours = 0;
            $pass = false;
            if ($refund) {
                $hours = refund_booking_credits($b, $actorId);
                if ((int) $b['used_guest_pass']) {
                    $pass = refund_guest_pass($b, $actorId);
                }
            } else {
                ledger((int) $b['user_id'], 'credit', 0, 'forfeiture', null, (int) $b['id'],
                       'Cancelled inside ' . setting_int('cancel_window_hours', 24) . ' hours: ' . (int) $b['credits_deducted'] . ' credit(s)'
                       . ((int) $b['used_guest_pass'] ? ' and a guest pass' : '') . ' not returned', $actorId);
            }
            q('UPDATE bookings SET status = "cancelled", cancelled_at = ?, cancel_refunded = ?, updated_at = ? WHERE id = ?',
              [ts(), $refund ? 1 : 0, ts(), $b['id']]);
            $b = booking_by_id((int) $b['id']);
            if ($notify) {
                notify((int) $b['user_id'], 'booking_cancelled', booking_payload($b) + [
                    'refunded' => $refund ? 'yes' : 'no',
                    'hours_returned' => $hours,
                    'guest_pass_returned' => $pass ? 'yes' : 'no',
                ], (int) $b['id']);
            }
            return ['booking' => $b, 'refunded' => $refund, 'hours' => $hours, 'guest_pass' => $pass];
        });
    });
}

/**
 * Move a visit. Allowed (for guests) only while the old visit is still
 * outside the free-cancellation window: the old visit is cancelled with a
 * refund and the new one booked, together or not at all.
 */
function reschedule_booking(array $b, string $date, int $hour, int $duration, ?int $actorId = null, bool $admin = false): array
{
    if (!$admin && !within_free_cancel_window($b)) {
        throw new UserError('Visits can be moved up to ' . setting_int('cancel_window_hours', 24) . ' hours before they start.');
    }
    $user = user_by_id((int) $b['user_id']);
    return with_lock(BOOKING_LOCK, function () use ($b, $user, $date, $hour, $duration, $actorId, $admin) {
        return tx(function () use ($b, $user, $date, $hour, $duration, $actorId, $admin) {
            $old = cancel_booking($b, 'refund', $actorId, false)['booking'];
            $new = create_booking(user_by_id((int) $user['id']), $date, $hour, $duration, (bool) (int) $old['used_guest_pass'], [
                'source' => $admin ? 'admin' : 'client',
                'actor_id' => $actorId,
                'guest_name' => $old['guest_name'],
                'rescheduled_from_id' => (int) $old['id'],
                'notify' => false,
            ]);
            notify((int) $user['id'], 'booking_rescheduled', booking_payload($new) + [
                'previous_date' => fmt_date($old['booking_date']),
                'previous_time' => fmt_time($old['start_time']),
            ], (int) $new['id']);
            return $new;
        });
    });
}

/** Admin: the visit happened, or the guest did not come. */
function mark_booking(array $b, string $status, ?int $actorId = null): void
{
    if (!in_array($status, ['completed', 'no_show'], true)) {
        throw new InvalidArgumentException('Bad status');
    }
    tx(function () use ($b, $status, $actorId) {
        $b = q_row('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$b['id']]);
        if (!in_array($b['status'], ['confirmed', 'completed', 'no_show'], true)) {
            throw new UserError('A cancelled visit cannot be marked.');
        }
        q('UPDATE bookings SET status = ?, updated_at = ? WHERE id = ?', [$status, ts(), $b['id']]);
        if ($status === 'no_show') {
            ledger((int) $b['user_id'], 'credit', 0, 'forfeiture', null, (int) $b['id'], 'No-show: credits and any guest pass kept', $actorId);
        }
    });
}

/**
 * Admin: a Ten-Hour Pack holder walked in. Books from the current hour
 * (if chairs are free) and takes the hours like any visit.
 */
function record_walk_in(array $user, int $duration, ?int $actorId = null, ?string $note = null): array
{
    if (!has_walk_in_privilege((int) $user['id'])) {
        throw new UserError('Walk-ins are only for guests holding a Ten-Hour Pack with hours left.');
    }
    $n = now();
    return create_booking($user, $n->format('Y-m-d'), (int) $n->format('G'), $duration, false, [
        'source' => 'walk_in', 'actor_id' => $actorId, 'note' => $note ?: 'Walk-in',
    ]);
}

/** The fields every booking message to GHL carries. */
function booking_payload(array $b): array
{
    $start = booking_start($b);
    $end = booking_end($b);
    return [
        'booking_id'     => (int) $b['id'],
        'visit_date'     => fmt_date($b['booking_date']),
        'visit_time'     => fmt_time($b['start_time']),
        'visit_end_time' => fmt_time($end->format('H:i:s')),
        'visit_hours'    => (int) $b['duration_hours'],
        'visit_start_iso'=> $start->format(DATE_ATOM),
        'guest'          => (int) $b['used_guest_pass'] ? 'yes' : 'no',
        'guest_name'     => (string) ($b['guest_name'] ?? ''),
        'hours_used'     => (int) $b['credits_deducted'],
        'calendar_url'   => ics_url((int) $b['id']),
        'manage_url'     => url('my-bookings.php'),
    ];
}

/** A signed link to one visit's calendar file - works without signing in. */
function ics_url(int $bookingId): string
{
    return url('ics.php?b=' . $bookingId . '&s=' . ics_sig($bookingId));
}

function ics_sig(int $bookingId): string
{
    return substr(hash_hmac('sha256', 'ics:' . $bookingId, app_secret()), 0, 24);
}
