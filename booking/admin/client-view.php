<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/*
 * One client: details, membership, hours (batches), visits and the full
 * history of every hour added or used. Staff changes are written to the
 * same ledger as everything else, with the staff member recorded.
 */
$admin = require_admin();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$c = user_by_id($id);
if (!$c) {
    flash('Client not found.', 'error');
    redirect('admin/clients.php');
}
$back = 'admin/client-view.php?id=' . $id;
$aid = (int) $admin['id'];

if (is_post()) {
    admin_action(function () use ($c, $aid, $id) {
        switch (post('action')) {
            case 'details':
                $email = normalize_email((string) post('email'));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new UserError('Enter a valid email address.');
                }
                $other = user_by_email($email);
                if ($other && (int) $other['id'] !== $id) {
                    throw new UserError($email . ' already belongs to another client.');
                }
                if ($id === $aid && post('role') !== 'admin') {
                    throw new UserError('You cannot remove your own admin access.');
                }
                q('UPDATE users SET full_name = ?, email = ?, phone = ?, address = ?, role = ?, is_active = ?, updated_at = ? WHERE id = ?',
                  [trim((string) post('full_name')), $email, trim((string) post('phone')) ?: null, trim((string) post('address')) ?: null,
                   post('role') === 'admin' ? 'admin' : 'client', $id === $aid ? 1 : (post('is_active') === '1' ? 1 : 0), ts(), $id]);
                return 'Details saved.';

            case 'package':
                return admin_event($c, 'purchase', (string) post('tier'));

            case 'renew':
                if (!$c['membership_tier']) {
                    throw new UserError('This client has no membership to refill.');
                }
                return admin_event($c, 'renewal', $c['membership_tier']);

            case 'change_plan':
                return admin_event($c, 'upgrade', (string) post('tier'));

            case 'pause':
                return admin_event($c, 'payment_failed');

            case 'cancel_membership':
                return admin_event($c, 'cancellation');

            case 'add_hours':
                $n = (int) post('hours');
                if ($n < 1 || $n > 500) {
                    throw new UserError('Enter between 1 and 500 hours.');
                }
                $days = (int) post('expires_days');
                $note = trim((string) post('note')) ?: 'Added by staff';
                deposit_credits($id, 'admin', null, $n, $days > 0 ? expiry_after_days($days) : null, null,
                                'admin_adjustment', $note, $aid, post('walk_ins') === '1');
                return 'Added ' . hours_label($n) . ($days > 0 ? ', to use within ' . $days . ' days.' : ', no expiry.');

            case 'remove_hours':
                $n = (int) post('hours');
                $note = trim((string) post('note'));
                if ($n < 1) {
                    throw new UserError('Enter how many hours to remove.');
                }
                if ($note === '') {
                    throw new UserError('Say why the hours are being removed.');
                }
                return tx(function () use ($id, $n, $note, $aid) {
                    $w = q_row('SELECT * FROM credit_wallets WHERE id = ? AND user_id = ? FOR UPDATE', [(int) post('wallet'), $id]);
                    if (!$w) {
                        throw new UserError('Choose which hours to remove from.');
                    }
                    $take = min($n, (int) $w['credits_remaining']);
                    if ($take < 1) {
                        throw new UserError('That batch has no hours left.');
                    }
                    q('UPDATE credit_wallets SET credits_remaining = credits_remaining - ? WHERE id = ?', [$take, $w['id']]);
                    ledger($id, 'credit', -$take, 'admin_adjustment', (int) $w['id'], null, $note, $aid);
                    return 'Removed ' . hours_label($take) . '.';
                });

            case 'guest_passes':
                $n = max(0, min(10, (int) post('passes')));
                reset_guest_passes($id, $n, 'Set by staff', $aid);
                return 'Guest passes set to ' . $n . '.';

            case 'send_link':
                $link = create_login_link($c, 'login');
                notify($id, 'login_link', ['link' => $link, 'link_expires_minutes' => setting_int('login_link_minutes', 20)]);
                return 'Sign-in link sent to ' . $c['email'] . '.';

            case 'cancel_visit':
                $b = booking_by_id((int) post('booking'));
                if (!$b || (int) $b['user_id'] !== $id) {
                    throw new UserError('Visit not found.');
                }
                $r = cancel_booking($b, post('mode') === 'forfeit' ? 'forfeit' : 'refund', $aid);
                return 'Visit cancelled' . ($r['refunded'] ? ', ' . hours_label($r['hours']) . ' returned.' : ', hours not returned.');
        }
        throw new UserError('Unknown action.');
    }, $back);
}

$bal = balance_summary($c);
$m = tier($c['membership_tier']);
$wallets = q_all('SELECT w.*, t.name AS tier_name FROM credit_wallets w LEFT JOIN tiers t ON t.slug = w.tier_slug
                  WHERE w.user_id = ? ORDER BY w.credits_remaining = 0, w.expires_at IS NULL, w.expires_at, w.id', [$id]);
$visits = q_all('SELECT * FROM bookings WHERE user_id = ? ORDER BY booking_date DESC, start_time DESC LIMIT 60', [$id]);
$ledger = q_all('SELECT t.*, a.full_name AS actor FROM credit_transactions t LEFT JOIN users a ON a.id = t.actor_user_id
                 WHERE t.user_id = ? ORDER BY t.id DESC LIMIT 150', [$id]);
$reasons = [
    'purchase' => 'Purchase', 'renewal' => 'Monthly refill', 'upgrade' => 'Plan change', 'booking' => 'Visit booked',
    'refund' => 'Returned', 'forfeiture' => 'Forfeited', 'expiration' => 'Expired', 'admin_adjustment' => 'Staff change',
    'walk_in' => 'Walk-in', 'guest_reset' => 'Guest passes reset',
];
$today = now()->format('Y-m-d');

admin_start($c['full_name'] ?: $c['email'], 'clients', $admin);
?>
  <p class="small"><a href="<?= h(url('admin/clients.php')) ?>">&lsaquo; All clients</a></p>
  <div class="client__top">
    <div>
      <h1 class="head" style="margin-bottom:.4rem"><?= h($c['full_name'] ?: $c['email']) ?></h1>
      <p class="muted" style="margin:0"><?= h($c['email']) ?><?= $c['phone'] ? ', ' . h($c['phone']) : '' ?>.
        <?= $c['last_login_at'] ? 'Last signed in ' . h(dt($c['last_login_at'])->format('M j, Y')) : 'Has not signed in yet' ?>.</p>
    </div>
    <div class="client__bal">
      <span class="client__n"><?= $bal['unlimited'] ? 'Unlimited' : (int) $bal['total'] ?></span>
      <span class="muted small"><?= $bal['unlimited'] ? 'Vita Radiate' : 'usable hours' ?><?= $bal['membership'] > 0 && $c['membership_status'] !== 'active' ? ', ' . hours_label((int) $bal['membership']) . ' paused' : '' ?></span>
    </div>
  </div>

  <div class="cv">
    <div class="cv__main">
      <section>
        <h2>Hours</h2>
        <ul class="rows">
          <?php foreach ($wallets as $w):
              $expired = $w['expires_at'] && $w['expires_at'] < ts(); ?>
            <li class="<?= (int) $w['credits_remaining'] === 0 || $expired ? 'is-spent' : '' ?>">
              <span class="rows__main">
                <strong><?= h($w['tier_name'] ?? ($w['source_type'] === 'admin' ? 'Added by staff' : 'Hours')) ?></strong>
                <span class="small muted">Added <?= h(dt($w['created_at'])->format('M j, Y')) ?>,
                  <?= $w['expires_at'] ? ($expired ? 'expired ' : 'use by ') . h(dt($w['expires_at'])->format('M j, Y')) : 'no expiry' ?><?= (int) $w['walk_ins_allowed'] ? ', walk-ins allowed' : '' ?></span>
              </span>
              <span class="pill"><?= (int) $w['credits_remaining'] ?> of <?= (int) $w['credits_initial'] ?> left</span>
            </li>
          <?php endforeach; ?>
          <?php if (!$wallets): ?><li><span class="muted">No hours added yet.</span></li><?php endif; ?>
        </ul>
      </section>

      <section>
        <h2>Visits</h2>
        <ul class="rows">
          <?php foreach ($visits as $b): ?>
            <li>
              <span class="rows__main">
                <a href="<?= h(url('admin/?d=' . $b['booking_date'])) ?>"><strong><?= h(fmt_date($b['booking_date'])) ?>, <?= h(dt($b['booking_date'])->format('Y')) ?></strong></a>
                <span class="small muted"><?= h(fmt_time($b['start_time'])) ?> to <?= h(fmt_time(booking_end($b)->format('H:i:s'))) ?>, <?= hours_label((int) $b['duration_hours']) ?><?= (int) $b['used_guest_pass'] ? ', guest ' . h($b['guest_name']) : '' ?><?= $b['status'] === 'cancelled' ? ((int) $b['cancel_refunded'] ? ', hours returned' : ', hours kept') : '' ?></span>
              </span>
              <span class="rows__side">
                <?php if ($b['status'] === 'confirmed' && $b['booking_date'] >= $today): ?>
                  <form method="post" class="actions">
                    <?= csrf_field() ?><input type="hidden" name="action" value="cancel_visit"><input type="hidden" name="booking" value="<?= (int) $b['id'] ?>">
                    <button class="btn btn--sm btn--quiet" name="mode" value="refund">Cancel, return hours</button>
                    <button class="btn btn--sm btn--danger" name="mode" value="forfeit">Cancel, keep hours</button>
                  </form>
                <?php else: ?>
                  <?= status_pill($b['status']) ?>
                <?php endif; ?>
              </span>
            </li>
          <?php endforeach; ?>
          <?php if (!$visits): ?><li><span class="muted">No visits yet.</span></li><?php endif; ?>
        </ul>
      </section>

      <section>
        <h2>History</h2>
        <table class="table">
          <thead><tr><th>When</th><th>What</th><th class="num">Change</th><th>Note</th></tr></thead>
          <tbody>
            <?php foreach ($ledger as $t): $amt = (int) $t['change_amount']; ?>
              <tr>
                <td class="nowrap"><?= h(dt($t['created_at'])->format('M j, Y g:i a')) ?></td>
                <td><?= h($reasons[$t['reason']] ?? $t['reason']) ?><?= $t['unit'] === 'guest_pass' ? ' (guest pass)' : '' ?><?= $t['actor'] ? '<br><span class="small muted">by ' . h($t['actor']) . '</span>' : '' ?></td>
                <td class="num <?= $amt < 0 ? 'neg' : ($amt > 0 ? 'pos' : '') ?>"><?= $amt > 0 ? '+' : '' ?><?= $amt ?></td>
                <td class="small"><?= h((string) $t['notes']) ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$ledger): ?><tr><td colspan="4" class="muted">Nothing yet.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </section>
    </div>

    <aside class="cv__side">
      <section class="panel">
        <h2 class="side__h">Membership</h2>
        <p style="margin-top:0"><?= $m && $c['membership_status'] !== 'none' ? h($m['name']) . ' ' . status_pill($c['membership_status']) : 'No membership' ?></p>
        <?php if ($m && $c['membership_status'] !== 'none'): ?>
          <p class="small muted">Started <?= $c['membership_started_at'] ? h(dt($c['membership_started_at'])->format('M j, Y')) : 'unknown' ?><?= $c['membership_renewed_at'] ? ', last refill ' . h(dt($c['membership_renewed_at'])->format('M j, Y')) : '' ?>.
            <?php if ((int) $m['guest_passes_month'] > 0): ?>Guest passes: <?= (int) $c['guest_passes_remaining'] ?> of <?= (int) $m['guest_passes_month'] ?>.<?php endif; ?></p>
        <?php endif; ?>
        <form method="post" class="stack">
          <?= csrf_field() ?>
          <?php if (in_array($c['membership_status'], ['active', 'past_due'], true)): ?>
            <button class="btn btn--sm btn--quiet btn--wide" name="action" value="renew" onclick="return confirm('Add this month\'s hours and reset guest passes now?')">Monthly refill now</button>
            <div class="row2">
              <select name="tier" aria-label="New plan">
                <?php foreach (tiers() as $t): if ($t['kind'] !== 'membership' || $t['slug'] === $c['membership_tier']) continue; ?>
                  <option value="<?= h($t['slug']) ?>"><?= h($t['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="btn btn--sm btn--quiet" name="action" value="change_plan">Change plan</button>
            </div>
            <?php if ($c['membership_status'] === 'active'): ?>
              <button class="btn btn--sm btn--quiet btn--wide" name="action" value="pause" onclick="return confirm('Pause the membership (payment not received)? Membership hours cannot be used until the next refill.')">Pause: payment not received</button>
            <?php endif; ?>
            <button class="btn btn--sm btn--danger btn--wide" name="action" value="cancel_membership" onclick="return confirm('Cancel the membership? Membership hours and guest passes go to zero now. Hour passes are kept.')">Cancel membership</button>
          <?php else: ?>
            <p class="small muted">To start a membership, add it as a package below.</p>
          <?php endif; ?>
        </form>
      </section>

      <section class="panel">
        <h2 class="side__h">Add a package</h2>
        <form method="post" class="stack">
          <?= csrf_field() ?><input type="hidden" name="action" value="package">
          <select name="tier" aria-label="Package">
            <?php foreach (tiers() as $t): ?><option value="<?= h($t['slug']) ?>"><?= h($t['name']) ?></option><?php endforeach; ?>
          </select>
          <button class="btn btn--sm btn--wide" type="submit">Add package</button>
          <p class="small muted">Same as a purchase: hours, expiry and walk-ins as the package gives, and the client is emailed.</p>
        </form>
      </section>

      <section class="panel">
        <h2 class="side__h">Adjust hours</h2>
        <form method="post" class="stack">
          <?= csrf_field() ?><input type="hidden" name="action" value="add_hours">
          <div class="row2">
            <label class="field"><span class="field__label">Add hours</span><input type="number" name="hours" min="1" max="500" required></label>
            <label class="field"><span class="field__label">Use within</span><select name="expires_days">
              <option value="90">90 days</option><option value="30">30 days</option><option value="180">180 days</option><option value="0">No expiry</option>
            </select></label>
          </div>
          <label class="field"><span class="field__label">Reason</span><input type="text" name="note" maxlength="200" placeholder="e.g. Complimentary hour"></label>
          <label class="check"><input type="checkbox" name="walk_ins" value="1"> <span>Allow walk-ins with these hours</span></label>
          <button class="btn btn--sm btn--quiet btn--wide" type="submit">Add hours</button>
        </form>
        <?php $live = array_filter($wallets, fn($w) => (int) $w['credits_remaining'] > 0); if ($live): ?>
        <form method="post" class="stack" style="margin-top:1.5rem">
          <?= csrf_field() ?><input type="hidden" name="action" value="remove_hours">
          <div class="row2">
            <label class="field"><span class="field__label">Remove hours</span><input type="number" name="hours" min="1" required></label>
            <label class="field"><span class="field__label">From</span><select name="wallet">
              <?php foreach ($live as $w): ?><option value="<?= (int) $w['id'] ?>"><?= h(($w['tier_name'] ?? 'Staff hours') . ' (' . $w['credits_remaining'] . ')') ?></option><?php endforeach; ?>
            </select></label>
          </div>
          <label class="field"><span class="field__label">Reason</span><input type="text" name="note" maxlength="200" required></label>
          <button class="btn btn--sm btn--danger btn--wide" type="submit">Remove hours</button>
        </form>
        <?php endif; ?>
        <?php if ($m && (int) $m['guest_passes_month'] > 0): ?>
        <form method="post" class="row2" style="margin-top:1.5rem">
          <?= csrf_field() ?><input type="hidden" name="action" value="guest_passes">
          <label class="field"><span class="field__label">Guest passes</span><input type="number" name="passes" min="0" max="10" value="<?= (int) $c['guest_passes_remaining'] ?>"></label>
          <button class="btn btn--sm btn--quiet" type="submit" style="align-self:end;margin-bottom:1.25rem">Set</button>
        </form>
        <?php endif; ?>
      </section>

      <section class="panel">
        <h2 class="side__h">Details</h2>
        <form method="post" class="stack">
          <?= csrf_field() ?><input type="hidden" name="action" value="details">
          <label class="field"><span class="field__label">Full name</span><input type="text" name="full_name" value="<?= h($c['full_name']) ?>" maxlength="160"></label>
          <label class="field"><span class="field__label">Email</span><input type="email" name="email" value="<?= h($c['email']) ?>" required></label>
          <label class="field"><span class="field__label">Phone</span><input type="text" name="phone" value="<?= h((string) $c['phone']) ?>" maxlength="40"></label>
          <label class="field"><span class="field__label">Address</span><input type="text" name="address" value="<?= h((string) $c['address']) ?>" maxlength="255"></label>
          <label class="field"><span class="field__label">Access</span><select name="role">
            <option value="client"<?= $c['role'] === 'client' ? ' selected' : '' ?>>Client</option>
            <option value="admin"<?= $c['role'] === 'admin' ? ' selected' : '' ?>>Admin (staff)</option>
          </select></label>
          <label class="check"><input type="checkbox" name="is_active" value="1"<?= (int) $c['is_active'] ? ' checked' : '' ?>> <span>Account active (untick to block sign-in and booking)</span></label>
          <button class="btn btn--sm btn--quiet btn--wide" type="submit">Save details</button>
        </form>
        <form method="post" style="margin-top:1rem">
          <?= csrf_field() ?><input type="hidden" name="action" value="send_link">
          <button class="btn btn--sm btn--quiet btn--wide" type="submit">Email a sign-in link</button>
        </form>
        <?php if ($c['ghl_contact_id']): ?><p class="small muted">GoHighLevel contact: <?= h($c['ghl_contact_id']) ?></p><?php endif; ?>
      </section>
    </aside>
  </div>
<?php
page_end();
