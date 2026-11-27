<?php
declare(strict_types=1);

/*
 * The credit engine. 1 credit = 1 Lounge hour.
 *
 * Hours are held in batches (credit_wallets): one per pass purchase, one per
 * membership refill, one per admin grant. A visit is paid for by the batch
 * that expires soonest, then the next, and membership credits (which never
 * expire) last. A batch can only pay for a visit that ends on or before its
 * expiry. booking_wallet_usage records exactly which batches paid, so a
 * refund puts the hours back where they came from.
 *
 * Every change of any kind is written to credit_transactions.
 */

function ledger(int $userId, string $unit, int $amount, string $reason, ?int $walletId = null,
                ?int $bookingId = null, ?string $notes = null, ?int $actorId = null): void
{
    q('INSERT INTO credit_transactions
         (user_id, wallet_id, booking_id, unit, change_amount, reason, notes, actor_user_id, created_at)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$userId, $walletId, $bookingId, $unit, $amount, $reason, $notes ? mb_substr($notes, 0, 255) : null, $actorId, ts()]);
}

/** End of the last usable day, N days after $from. */
function expiry_after_days(int $days, ?DateTimeImmutable $from = null): DateTimeImmutable
{
    return ($from ?? now())->modify('+' . $days . ' days')->setTime(23, 59, 59);
}

/**
 * Add a batch of hours. Returns the new wallet id, or null if a batch with
 * this external reference already exists (GHL sent the same event twice).
 */
function deposit_credits(int $userId, string $sourceType, ?string $tierSlug, int $credits,
                         ?DateTimeImmutable $expiresAt, ?string $externalRef, string $reason,
                         ?string $notes = null, ?int $actorId = null, bool $walkIns = false): ?int
{
    if ($credits <= 0) {
        throw new InvalidArgumentException('Deposit must be positive');
    }
    return tx(function () use ($userId, $sourceType, $tierSlug, $credits, $expiresAt, $externalRef, $reason, $notes, $actorId, $walkIns) {
        if ($externalRef !== null && q_val('SELECT id FROM credit_wallets WHERE external_ref = ?', [$externalRef])) {
            return null;
        }
        q('INSERT INTO credit_wallets
             (user_id, source_type, tier_slug, external_ref, credits_initial, credits_remaining,
              walk_ins_allowed, expires_at, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
          [$userId, $sourceType, $tierSlug, $externalRef, $credits, $credits, $walkIns ? 1 : 0,
           $expiresAt ? ts($expiresAt) : null, ts()]);
        $walletId = (int) db()->lastInsertId();
        ledger($userId, 'credit', $credits, $reason, $walletId, null, $notes, $actorId);
        return $walletId;
    });
}

/**
 * Batches that can pay for a visit ending at $visitEnd, in the order they
 * should be used. Membership batches only count while the membership is
 * active (a failed payment pauses them; cancellation zeroes them).
 */
function usable_wallets(array $user, DateTimeImmutable $visitEnd, bool $forUpdate = false): array
{
    $membershipOk = $user['membership_status'] === 'active';
    $sql = 'SELECT * FROM credit_wallets
            WHERE user_id = ? AND credits_remaining > 0
              AND (expires_at IS NULL OR expires_at >= ?)
              AND (source_type <> "membership" OR ?)
              AND (expires_at IS NULL OR expires_at >= ?)
            ORDER BY expires_at IS NULL, expires_at, id' . ($forUpdate ? ' FOR UPDATE' : '');
    return q_all($sql, [$user['id'], ts($visitEnd), $membershipOk ? 1 : 0, ts()]);
}

function credits_available_for(array $user, DateTimeImmutable $visitEnd): int
{
    return array_sum(array_column(usable_wallets($user, $visitEnd), 'credits_remaining'));
}

/**
 * Take $hours credits for a booking, earliest expiry first.
 * Must run inside a transaction.
 */
function deduct_credits(array $user, int $bookingId, int $hours, DateTimeImmutable $visitEnd, ?int $actorId = null): void
{
    $left = $hours;
    foreach (usable_wallets($user, $visitEnd, true) as $w) {
        if ($left === 0) {
            break;
        }
        $take = min($left, (int) $w['credits_remaining']);
        q('UPDATE credit_wallets SET credits_remaining = credits_remaining - ? WHERE id = ?', [$take, $w['id']]);
        q('INSERT INTO booking_wallet_usage (booking_id, wallet_id, credits_used) VALUES (?, ?, ?)', [$bookingId, $w['id'], $take]);
        ledger((int) $user['id'], 'credit', -$take, 'booking', (int) $w['id'], $bookingId, null, $actorId);
        $left -= $take;
    }
    if ($left > 0) {
        throw new UserError('You do not have enough hours for this visit.');
    }
}

/** Put a booking's credits back into the batches that paid for it. */
function refund_booking_credits(array $booking, ?int $actorId = null, string $notes = 'Cancelled in time'): int
{
    $total = 0;
    foreach (q_all('SELECT * FROM booking_wallet_usage WHERE booking_id = ? AND credits_used > 0', [$booking['id']]) as $u) {
        q('UPDATE credit_wallets SET credits_remaining = credits_remaining + ? WHERE id = ?', [$u['credits_used'], $u['wallet_id']]);
        ledger((int) $booking['user_id'], 'credit', (int) $u['credits_used'], 'refund', (int) $u['wallet_id'],
               (int) $booking['id'], $notes, $actorId);
        $total += (int) $u['credits_used'];
    }
    return $total;
}

/* ------------------------------------------------------------ guest passes */

function use_guest_pass(array $user, int $bookingId, ?int $actorId = null): void
{
    $n = q('UPDATE users SET guest_passes_remaining = guest_passes_remaining - 1, updated_at = ?
            WHERE id = ? AND guest_passes_remaining > 0', [ts(), $user['id']])->rowCount();
    if ($n !== 1) {
        throw new UserError('You have no guest passes left this month.');
    }
    ledger((int) $user['id'], 'guest_pass', -1, 'booking', null, $bookingId, null, $actorId);
}

/** Return a guest pass, never above the plan's monthly allowance. */
function refund_guest_pass(array $booking, ?int $actorId = null): bool
{
    $user = user_by_id((int) $booking['user_id']);
    $m = tier($user['membership_tier']);
    $cap = $m ? (int) $m['guest_passes_month'] : 0;
    if ($user['membership_status'] !== 'active' || (int) $user['guest_passes_remaining'] >= $cap) {
        return false;
    }
    q('UPDATE users SET guest_passes_remaining = guest_passes_remaining + 1, updated_at = ? WHERE id = ?', [ts(), $user['id']]);
    ledger((int) $user['id'], 'guest_pass', 1, 'refund', null, (int) $booking['id'], 'Cancelled in time', $actorId);
    return true;
}

/** Set guest passes to the plan's monthly allowance (refill or upgrade - never stacked). */
function reset_guest_passes(int $userId, int $allowance, string $notes, ?int $actorId = null): void
{
    $before = (int) q_val('SELECT guest_passes_remaining FROM users WHERE id = ?', [$userId]);
    q('UPDATE users SET guest_passes_remaining = ?, updated_at = ? WHERE id = ?', [$allowance, ts(), $userId]);
    if ($allowance !== $before) {
        ledger($userId, 'guest_pass', $allowance - $before, 'guest_reset', null, null, $notes, $actorId);
    }
}

/* ------------------------------------------------------- forfeit / expire */

/** Membership ended: membership hours and guest passes go to zero at once. */
function forfeit_membership_balances(int $userId, string $notes, ?int $actorId = null): int
{
    $total = 0;
    foreach (q_all('SELECT * FROM credit_wallets WHERE user_id = ? AND source_type = "membership"
                    AND credits_remaining > 0 FOR UPDATE', [$userId]) as $w) {
        q('UPDATE credit_wallets SET credits_remaining = 0 WHERE id = ?', [$w['id']]);
        ledger($userId, 'credit', -(int) $w['credits_remaining'], 'forfeiture', (int) $w['id'], null, $notes, $actorId);
        $total += (int) $w['credits_remaining'];
    }
    reset_guest_passes($userId, 0, $notes, $actorId);
    return $total;
}

/** Zero every batch whose expiry has passed. Run nightly. Returns hours expired. */
function expire_wallets(): int
{
    return tx(function () {
        $total = 0;
        foreach (q_all('SELECT * FROM credit_wallets WHERE expires_at IS NOT NULL AND expires_at < ?
                        AND credits_remaining > 0 FOR UPDATE', [ts()]) as $w) {
            q('UPDATE credit_wallets SET credits_remaining = 0 WHERE id = ?', [$w['id']]);
            ledger((int) $w['user_id'], 'credit', -(int) $w['credits_remaining'], 'expiration', (int) $w['id'], null,
                   'Expired ' . dt($w['expires_at'])->format('M j, Y'));
            $total += (int) $w['credits_remaining'];
        }
        return $total;
    });
}

/* ---------------------------------------------------------------- summary */

/**
 * What a guest holds right now, for the dashboard:
 *   passes      unexpired one-time / admin batches with hours left, soonest first
 *   membership  rolled-over membership hours (usable only while active)
 *   total       everything usable today
 */
function balance_summary(array $user): array
{
    $rows = q_all('SELECT w.*, t.name AS tier_name FROM credit_wallets w
                   LEFT JOIN tiers t ON t.slug = w.tier_slug
                   WHERE w.user_id = ? AND w.credits_remaining > 0
                     AND (w.expires_at IS NULL OR w.expires_at >= ?)
                   ORDER BY w.expires_at IS NULL, w.expires_at, w.id', [$user['id'], ts()]);
    $passes = [];
    $membership = 0;
    foreach ($rows as $r) {
        if ($r['source_type'] === 'membership') {
            $membership += (int) $r['credits_remaining'];
        } else {
            $passes[] = $r;
        }
    }
    $passTotal = array_sum(array_column($passes, 'credits_remaining'));
    $membershipUsable = $user['membership_status'] === 'active' ? $membership : 0;
    return [
        'passes'            => $passes,
        'pass_total'        => $passTotal,
        'membership'        => $membership,
        'membership_usable' => $membershipUsable,
        'total'             => $passTotal + $membershipUsable,
        'unlimited'         => is_unlimited_member($user),
    ];
}
