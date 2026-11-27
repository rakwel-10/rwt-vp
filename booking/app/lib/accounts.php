<?php
declare(strict_types=1);

/*
 * Guests and what their account currently entitles them to.
 */

function user_by_id(int $id): ?array
{
    return q_row('SELECT * FROM users WHERE id = ?', [$id]);
}

function normalize_email(string $email): string
{
    return strtolower(trim($email));
}

function user_by_email(string $email): ?array
{
    return q_row('SELECT * FROM users WHERE email = ?', [normalize_email($email)]);
}

/** First word of the name, for greetings. */
function first_name(array $user): string
{
    $parts = preg_split('/\s+/', trim((string) $user['full_name']));
    return $parts[0] !== '' ? $parts[0] : 'there';
}

/**
 * Find a guest by GHL contact id, then by email; create one if neither
 * exists. Fills in any details GHL sends that we do not have yet, but never
 * overwrites an email address that already belongs to someone else.
 * Returns [user, created].
 */
function upsert_user_from_ghl(array $c): array
{
    $email = normalize_email((string) ($c['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new UserError('A valid email address is required.');
    }
    $cid = trim((string) ($c['ghl_contact_id'] ?? '')) ?: null;
    $name = trim((string) ($c['full_name'] ?? ''));
    $phone = trim((string) ($c['phone'] ?? '')) ?: null;
    $address = trim((string) ($c['address'] ?? '')) ?: null;

    $user = ($cid ? q_row('SELECT * FROM users WHERE ghl_contact_id = ?', [$cid]) : null) ?? user_by_email($email);

    if (!$user) {
        q('INSERT INTO users (ghl_contact_id, full_name, email, phone, address, created_at, updated_at)
           VALUES (?, ?, ?, ?, ?, ?, ?)', [$cid, $name, $email, $phone, $address, ts(), ts()]);
        return [user_by_id((int) db()->lastInsertId()), true];
    }

    q('UPDATE users SET
         ghl_contact_id = COALESCE(ghl_contact_id, ?),
         full_name = IF(full_name = "", ?, full_name),
         phone = COALESCE(?, phone),
         address = COALESCE(?, address),
         updated_at = ?
       WHERE id = ?', [$cid, $name, $phone, $address, ts(), $user['id']]);
    return [user_by_id((int) $user['id']), false];
}

/** The membership tier, only while the membership is in good standing. */
function active_membership(array $user): ?array
{
    return $user['membership_status'] === 'active' ? tier($user['membership_tier']) : null;
}

function is_unlimited_member(array $user): bool
{
    return tier_is_unlimited(active_membership($user));
}

/** 1 (earliest access) .. 4 (standard). Hour-pass holders are 4. */
function user_priority(array $user): int
{
    $m = active_membership($user);
    return $m ? (int) $m['priority_level'] : 4;
}

/** Last date this guest may book, from their plan's window. */
function booking_horizon(array $user): DateTimeImmutable
{
    return now()->setTime(0, 0)->modify('+' . window_days(user_priority($user)) . ' days');
}

function can_bring_guest(array $user): bool
{
    $m = active_membership($user);
    return $m && (int) $m['guest_passes_month'] > 0 && (int) $user['guest_passes_remaining'] > 0;
}

/** True while this guest holds an unexpired Ten-Hour Pack with hours left. */
function has_walk_in_privilege(int $userId): bool
{
    return (bool) q_val('SELECT 1 FROM credit_wallets
        WHERE user_id = ? AND walk_ins_allowed = 1 AND credits_remaining > 0
          AND (expires_at IS NULL OR expires_at >= ?) LIMIT 1', [$userId, ts()]);
}

/** Upcoming visits that count toward the Vita Radiate cap. */
function active_unlimited_bookings(int $userId): int
{
    $n = now();
    return (int) q_val("SELECT COUNT(*) FROM bookings
        WHERE user_id = ? AND is_unlimited = 1 AND status = 'confirmed'
          AND TIMESTAMP(booking_date, start_time) >= ?", [$userId, ts($n)]);
}

function plan_label(array $user): string
{
    $m = tier($user['membership_tier']);
    if ($m && $user['membership_status'] !== 'none') {
        $status = ['active' => '', 'past_due' => ' (payment due)', 'cancelled' => ' (cancelled)'][$user['membership_status']];
        return $m['name'] . $status;
    }
    return 'Hour passes';
}

/**
 * Staff accounts named in env.php (deploy secret BOOK_ADMIN_EMAILS,
 * comma separated): each becomes an admin, created if new. Runs once per
 * list - a marker file remembers the last list applied. Taking an email
 * off the list does not remove admin access; do that on the client page.
 */
function ensure_env_admins(): void
{
    $list = array_values(array_unique(array_filter(array_map('normalize_email',
        explode(',', (string) (env()['admin_emails'] ?? ''))), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    if (!$list) {
        return;
    }
    $marker = APP_DIR . '/storage/admins-' . substr(hash('sha256', implode(',', $list)), 0, 16) . '.ok';
    if (is_file($marker)) {
        return;
    }
    foreach ($list as $email) {
        $u = user_by_email($email);
        if ($u) {
            q('UPDATE users SET role = "admin", is_active = 1, updated_at = ? WHERE id = ?', [ts(), $u['id']]);
        } else {
            q('INSERT INTO users (full_name, email, role, created_at, updated_at) VALUES (?, ?, "admin", ?, ?)',
              ['Lounge staff', $email, ts(), ts()]);
        }
    }
    @file_put_contents($marker, ts() . "\n");
}
