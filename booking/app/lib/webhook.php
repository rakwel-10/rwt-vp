<?php
declare(strict_types=1);

/*
 * Incoming GoHighLevel events: purchase, renewal, upgrade, cancellation,
 * payment_failed, refund.
 *
 * GHL's workflow "Webhook" action posts the contact's standard fields at the
 * top level and anything typed under "Custom Data" inside customData. We
 * read both, so either a plain Webhook or a Custom Webhook action works.
 *
 * Every event is safe to receive twice: hours are keyed by a reference
 * (the GHL order / transaction id, or one we derive), and the status
 * changes are idempotent.
 */

const WEBHOOK_EVENTS = ['purchase', 'renewal', 'upgrade', 'cancellation', 'payment_failed', 'refund'];

function webhook_secret(): string
{
    return trim((string) ((env()['ghl_webhook_secret'] ?? '') ?: setting('ghl_webhook_secret', '')));
}

/** Pick the first non-empty value for any of $keys from the usual places in a GHL body. */
function wh_pick(array $body, array $keys): string
{
    $places = [
        $body['customData'] ?? null, $body['custom_data'] ?? null, $body,
        $body['contact'] ?? null, $body['triggerData'] ?? null,
    ];
    foreach ($places as $p) {
        if (!is_array($p)) {
            continue;
        }
        foreach ($keys as $k) {
            if (isset($p[$k]) && is_scalar($p[$k]) && trim((string) $p[$k]) !== '') {
                return trim((string) $p[$k]);
            }
        }
    }
    return '';
}

/** Read a GHL body into the fields the portal needs. */
function wh_parse(array $body): array
{
    $first = wh_pick($body, ['first_name', 'firstName']);
    $last = wh_pick($body, ['last_name', 'lastName']);
    $name = wh_pick($body, ['full_name', 'fullName', 'name', 'contact_name']) ?: trim("$first $last");
    $address = wh_pick($body, ['address']);
    if ($address === '') {
        $address = implode(', ', array_filter([
            wh_pick($body, ['address1', 'address_1']), wh_pick($body, ['city']),
            trim(wh_pick($body, ['state']) . ' ' . wh_pick($body, ['postal_code', 'postalCode'])),
        ]));
    }
    return [
        'event'          => strtolower(str_replace([' ', '-'], '_', wh_pick($body, ['event_type', 'event', 'type']))),
        'tier'           => wh_pick($body, ['tier_slug', 'tier', 'product', 'product_name', 'plan']),
        'ref'            => wh_pick($body, ['ref', 'external_ref', 'order_id', 'transaction_id', 'invoice_id', 'payment_id', 'subscription_id']),
        'email'          => wh_pick($body, ['email']),
        'ghl_contact_id' => wh_pick($body, ['ghl_contact_id', 'contact_id', 'contactId']),
        'full_name'      => $name,
        'phone'          => wh_pick($body, ['phone']),
        'address'        => $address,
    ];
}

/** tier_lookup, then a looser match on the product name GHL shows ("Vita Restore - Monthly"). */
function wh_tier(string $given): ?array
{
    if ($given === '') {
        return null;
    }
    if ($t = tier_lookup($given)) {
        return $t;
    }
    $g = strtolower($given);
    $guesses = [
        'radiate' => 'mem_radiate', 'restore' => 'mem_restore', 'recharge' => 'mem_recharge',
        'ten' => 'pass_10hr', '10' => 'pass_10hr', 'three' => 'pass_3hr', '3' => 'pass_3hr',
        'one' => 'pass_1hr', '1' => 'pass_1hr',
    ];
    foreach ($guesses as $word => $slug) {
        if (preg_match('/(^|[^a-z0-9])' . preg_quote((string) $word, '/') . '([^a-z0-9]|$)/', $g)) {
            return tier($slug);
        }
    }
    return null;
}

/**
 * A reference for de-duplicating hours. GHL's own id when it sends one;
 * otherwise contact + event + plan + time window (a re-sent webhook lands in
 * the same window, a genuine second purchase almost never does).
 */
function wh_ref(array $f, array $user, string $tierSlug): string
{
    if ($f['ref'] !== '') {
        return 'ghl:' . $f['event'] . ':' . $f['ref'];
    }
    $n = now();
    $window = $f['event'] === 'renewal'
        ? $n->format('Y-m-d')
        : $n->format('Y-m-d H:') . str_pad((string) (intdiv((int) $n->format('i'), 10) * 10), 2, '0', STR_PAD_LEFT);
    return 'auto:' . $f['event'] . ':' . $user['id'] . ':' . $tierSlug . ':' . $window;
}

function wh_log(string $event, ?string $ref, string $raw, int $status, string $result, ?string $error): void
{
    try {
        q('INSERT INTO webhook_logs (event_type, external_ref, payload, http_status, status, error_message, ip, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
          [substr($event, 0, 40), $ref ? substr($ref, 0, 190) : null, substr($raw, 0, 60000), $status, $result,
           $error ? substr($error, 0, 500) : null, PHP_SAPI === 'cli' ? null : client_ip(), ts()]);
    } catch (Throwable $e) {
        error_log('[booking] webhook log: ' . $e->getMessage());
    }
}

/** Remove the secret from anything we keep. */
function wh_redact(array $body): array
{
    foreach (['secret', 'key', 'webhook_secret', 'token'] as $k) {
        unset($body[$k]);
        foreach (['customData', 'custom_data'] as $c) {
            if (isset($body[$c]) && is_array($body[$c])) {
                unset($body[$c][$k]);
            }
        }
    }
    return $body;
}

/**
 * Apply one event. Returns [httpStatus, logStatus, message, ref].
 * Throws UserError for bad input (logged as rejected, 422).
 */
function handle_webhook(array $body): array
{
    $f = wh_parse($body);
    if (!in_array($f['event'], WEBHOOK_EVENTS, true)) {
        throw new UserError('Unknown event_type "' . $f['event'] . '". Use one of: ' . implode(', ', WEBHOOK_EVENTS) . '.');
    }
    $tier = wh_tier($f['tier']);
    if (in_array($f['event'], ['purchase', 'renewal', 'upgrade'], true) && !$tier) {
        throw new UserError('Unknown tier "' . $f['tier'] . '". Send tier_slug: ' . implode(', ', array_keys(tiers())) . '.');
    }

    return tx(function () use ($f, $tier) {
        if (in_array($f['event'], ['purchase', 'renewal', 'upgrade'], true)) {
            [$user, $created] = upsert_user_from_ghl($f);
        } else {
            // Never create an account just to cancel or refund it.
            $cid = $f['ghl_contact_id'];
            $user = ($cid !== '' ? q_row('SELECT * FROM users WHERE ghl_contact_id = ?', [$cid]) : null)
                ?? ($f['email'] !== '' ? user_by_email($f['email']) : null);
            if (!$user) {
                throw new UserError('No portal account for this contact.');
            }
            $created = false;
        }
        $uid = (int) $user['id'];
        $ref = null;
        $msg = '';

        // A membership payment is read from the account, whatever GHL calls it:
        // same plan = renewal, another plan = plan change, no plan = a start.
        $current = in_array($user['membership_status'], ['active', 'past_due'], true) ? $user['membership_tier'] : null;
        if ($tier && $tier['kind'] === 'membership' && in_array($f['event'], ['purchase', 'renewal'], true)) {
            if ($current && $current !== $tier['slug']) {
                $f['event'] = 'upgrade';
            } else {
                $f['event'] = $current ? 'renewal' : 'purchase';
            }
        }

        switch ($f['event']) {
            case 'purchase':
            case 'renewal':
                $ref = wh_ref($f, $user, $tier['slug']);
                if ($tier['kind'] === 'one_time') {
                    if ($f['event'] === 'renewal') {
                        throw new UserError($tier['name'] . ' is a one-time pass; it cannot renew.');
                    }
                    $credits = (int) $tier['credits_per_period'];
                    $expires = expiry_after_days((int) ($tier['expires_days'] ?: 90));
                    $wallet = deposit_credits($uid, 'one_time', $tier['slug'], $credits, $expires, $ref, 'purchase',
                                              $tier['name'], null, (bool) $tier['walk_ins']);
                    if ($wallet === null) {
                        return [200, 'duplicate', 'Already applied', $ref];
                    }
                    wh_send_ready($user, $created, 'hours_added', [
                        'hours_added' => $credits, 'tier_name' => $tier['name'],
                        'use_by' => $expires->format('F j, Y'),
                    ]);
                    $msg = "Added " . hours_label($credits) . " ({$tier['name']})";
                    break;
                }
                // Membership: a start (purchase) or a monthly renewal.
                $credits = $tier['credits_per_period'] === null ? 0 : (int) $tier['credits_per_period'];
                if ($credits > 0) {
                    $wallet = deposit_credits($uid, 'membership', $tier['slug'], $credits, null, $ref,
                                              $f['event'] === 'renewal' ? 'renewal' : 'purchase', $tier['name']);
                    if ($wallet === null) {
                        return [200, 'duplicate', 'Already applied', $ref];
                    }
                } elseif (q_val('SELECT 1 FROM webhook_logs WHERE external_ref = ? AND status = "ok"', [$ref])) {
                    return [200, 'duplicate', 'Already applied', $ref];
                }
                $n = ts();
                q('UPDATE users SET membership_tier = ?, membership_status = "active",
                     membership_started_at = IF(? OR membership_started_at IS NULL, ?, membership_started_at),
                     membership_renewed_at = ?, updated_at = ? WHERE id = ?',
                  [$tier['slug'], $f['event'] === 'purchase' ? 1 : 0, $n, $n, $n, $uid]);
                reset_guest_passes($uid, (int) $tier['guest_passes_month'], $tier['name'] . ' ' . $f['event']);
                $user = user_by_id($uid);
                $data = ['tier_name' => $tier['name'], 'hours_added' => $credits,
                         'unlimited' => $credits === 0 ? 'yes' : 'no',
                         'guest_passes' => (int) $tier['guest_passes_month']];
                if ($f['event'] === 'renewal') {
                    notify($uid, 'membership_renewed', $data + ['hours_total' => balance_summary($user)['total']]);
                } else {
                    wh_send_ready($user, $created, 'membership_started', $data);
                }
                $msg = ucfirst($f['event']) . ": {$tier['name']}" . ($credits ? ", added " . hours_label($credits) : ', unlimited');
                break;

            case 'upgrade':
                if ($tier['kind'] !== 'membership') {
                    throw new UserError('An upgrade must name a membership tier.');
                }
                $ref = wh_ref($f, $user, $tier['slug']);
                $old = tier($user['membership_tier']);
                if ($old && $old['slug'] === $tier['slug'] && $user['membership_status'] === 'active') {
                    return [200, 'duplicate', 'Already on ' . $tier['name'], $ref];
                }
                // This month's hours were already paid for on the old plan:
                // top up only the difference. Leaving unlimited for an hours
                // plan gives that plan's full allowance.
                $oldCredits = ($old && $user['membership_status'] === 'active' && $old['credits_per_period'] !== null)
                    ? (int) $old['credits_per_period'] : 0;
                $newCredits = $tier['credits_per_period'] === null ? 0 : (int) $tier['credits_per_period'];
                $topUp = max(0, $newCredits - $oldCredits);
                if ($topUp > 0) {
                    deposit_credits($uid, 'membership', $tier['slug'], $topUp, null, $ref, 'upgrade',
                                    ($old['name'] ?? 'No plan') . ' -> ' . $tier['name']);
                }
                q('UPDATE users SET membership_tier = ?, membership_status = "active",
                     membership_started_at = COALESCE(membership_started_at, ?), updated_at = ? WHERE id = ?',
                  [$tier['slug'], ts(), ts(), $uid]);
                reset_guest_passes($uid, (int) $tier['guest_passes_month'], 'Plan change to ' . $tier['name']);
                notify($uid, 'plan_changed', [
                    'tier_name' => $tier['name'], 'previous_tier' => $old['name'] ?? '',
                    'hours_added' => $topUp, 'unlimited' => $newCredits === 0 ? 'yes' : 'no',
                    'guest_passes' => (int) $tier['guest_passes_month'],
                ]);
                $msg = 'Plan changed to ' . $tier['name'] . ($topUp ? ", added " . hours_label($topUp) : '');
                break;

            case 'cancellation':
                if ($user['membership_status'] === 'cancelled' || !$user['membership_tier']) {
                    return [200, 'duplicate', 'No active membership', null];
                }
                q('UPDATE users SET membership_status = "cancelled", updated_at = ? WHERE id = ?', [ts(), $uid]);
                $lost = forfeit_membership_balances($uid, 'Membership cancelled');
                notify($uid, 'membership_cancelled', ['tier_name' => tier($user['membership_tier'])['name'] ?? '',
                                                      'hours_forfeited' => $lost]);
                $msg = "Membership cancelled, " . hours_label($lost) . " forfeited";
                break;

            case 'payment_failed':
                if ($user['membership_status'] !== 'active') {
                    return [200, 'duplicate', 'Membership not active', null];
                }
                q('UPDATE users SET membership_status = "past_due", updated_at = ? WHERE id = ?', [ts(), $uid]);
                notify($uid, 'payment_failed', ['tier_name' => tier($user['membership_tier'])['name'] ?? '']);
                $msg = 'Membership paused (payment failed)';
                break;

            case 'refund':
                // Takes back the unused hours of the refunded pass. GHL must
                // send the same ref it sent with the purchase.
                if ($f['ref'] === '') {
                    throw new UserError('A refund needs the ref (order id) of the purchase it refunds.');
                }
                $ref = 'ghl:purchase:' . $f['ref'];
                $w = q_row('SELECT * FROM credit_wallets WHERE external_ref = ? AND user_id = ? FOR UPDATE', [$ref, $uid]);
                if (!$w) {
                    throw new UserError('No purchase with ref "' . $f['ref'] . '" for this contact.');
                }
                $left = (int) $w['credits_remaining'];
                if ($left > 0) {
                    q('UPDATE credit_wallets SET credits_remaining = 0 WHERE id = ?', [$w['id']]);
                    ledger($uid, 'credit', -$left, 'forfeiture', (int) $w['id'], null, 'Payment refunded in GHL');
                }
                $msg = "Refund: removed " . hours_label($left) . " unused";
                break;
        }
        return [200, 'ok', $msg, $ref];
    });
}

/**
 * After hours arrive, tell the guest they can book. Someone who has never
 * signed in gets a welcome link (valid 90 days by default) so they go straight in.
 */
function wh_send_ready(array $user, bool $created, string $event, array $data): void
{
    $firstTime = $created || $user['last_login_at'] === null;
    $link = create_login_link($user, 'welcome');
    notify((int) $user['id'], $firstTime ? 'welcome' : $event, $data + [
        'link' => $link,
        'link_expires_hours' => setting_int('welcome_link_hours', 2160),
        'link_expires_days' => (string) intdiv(setting_int('welcome_link_hours', 2160), 24),
        'first_time' => $firstTime ? 'yes' : 'no',
    ]);
}
