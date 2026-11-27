<?php
declare(strict_types=1);

/*
 * What a particular guest can book: which days of a month and which start
 * times of a day, for a visit of $len hours needing $seats chairs.
 * Used by book.php (server-rendered picker) and api/availability.php.
 *
 * $moving is the booking being rescheduled, if any: its chairs and hours
 * count as free, because they are released when the move goes through.
 */

/** Hours this guest can put toward a visit on $date (unlimited: PHP_INT_MAX). */
function hours_usable_on(array $user, string $date, ?array $moving = null): int
{
    if (is_unlimited_member($user)) {
        return PHP_INT_MAX;
    }
    // Hour passes expire at 23:59:59, so a visit any time that day counts as "before expiry".
    $n = credits_available_for($user, dt($date . ' 23:00:00'));
    if ($moving && !(int) $moving['is_unlimited']) {
        $n += (int) $moving['credits_deducted'];
    }
    return $n;
}

/**
 * Open start times on a day: [hour => fewestFreeChairs], with nothing when
 * the guest's hours cannot cover a visit of $len hours on that date.
 */
function guest_starts(array $user, string $date, int $len, int $seats, ?array $moving = null): array
{
    if (hours_usable_on($user, $date, $moving) < $len) {
        return [];
    }
    return open_starts($date, $len, $seats, $moving ? (int) $moving['id'] : null);
}

/**
 * Every day of the month containing $month (YYYY-MM) with a status:
 *   past | beyond (after the plan window) | closed | full | nohours | open
 * Returns ['days' => [date => ['status'=>..., 'starts'=>n]], 'first' => DateTimeImmutable].
 */
function month_days(array $user, string $month, int $len, int $seats, ?array $moving = null): array
{
    $first = dt($month . '-01');
    $today = now()->setTime(0, 0);
    $horizon = booking_horizon($user);
    $days = [];
    for ($d = $first; $d->format('Y-m') === $month; $d = $d->modify('+1 day')) {
        $date = $d->format('Y-m-d');
        if ($d < $today) {
            $status = 'past';
        } elseif ($d > $horizon) {
            $status = 'beyond';
        } elseif (!day_capacity($date)['open']) {
            $status = 'closed';
        } elseif (hours_usable_on($user, $date, $moving) < $len) {
            $status = 'nohours';
        } else {
            $n = count(open_starts($date, $len, $seats, $moving ? (int) $moving['id'] : null));
            $status = $n > 0 ? 'open' : 'full';
        }
        $days[$date] = ['status' => $status, 'starts' => $n ?? 0];
        unset($n);
    }
    return ['days' => $days, 'first' => $first];
}

/** Why a day cannot be picked, in the guest's words. */
function day_status_label(string $status): string
{
    return [
        'past'    => 'Past',
        'beyond'  => 'Not yet open for your plan',
        'closed'  => 'Lounge closed',
        'full'    => 'Fully booked',
        'nohours' => 'Your hours cannot be used on this date',
        'open'    => 'Times available',
    ][$status] ?? '';
}
