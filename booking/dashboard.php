<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$user = require_login();
$bal = balance_summary($user);
$rights = booking_rights($user);
$membership = tier($user['membership_tier']);
$upcoming = q_all("SELECT * FROM bookings WHERE user_id = ? AND status = 'confirmed'
                   AND TIMESTAMP(booking_date, start_time) >= ? ORDER BY booking_date, start_time LIMIT 5",
                  [$user['id'], ts(now()->modify('-3 hours'))]);

page_start('My hours', ['user' => $user, 'nav' => 'dashboard']);
?>
  <?= headline('Hello, ' . first_name($user) . '.', '') ?>

  <section class="balance" aria-label="Your Lounge hours">
    <?php if ($bal['unlimited']): ?>
      <div class="balance__n balance__n--word">Unlimited</div>
      <div class="balance__what">
        <strong>Lounge hours with Vita Radiate</strong>
        <span><?= active_unlimited_bookings((int) $user['id']) ?> of <?= setting_int('unlimited_active_cap', 5) ?> upcoming visits booked</span>
      </div>
    <?php else: ?>
      <div class="balance__n"><?= (int) $bal['total'] ?></div>
      <div class="balance__what">
        <strong><?= $bal['total'] === 1 ? 'Lounge hour' : 'Lounge hours' ?> to use</strong>
        <span><?= h(plan_label($user)) ?></span>
      </div>
    <?php endif; ?>
  </section>

  <?php if (!$rights['ok']): ?>
    <p class="notice notice--info"><?= h($rights['reason']) ?></p>
  <?php else: ?>
    <p><a class="btn" href="<?= h(url('book.php')) ?>">Book a visit</a></p>
  <?php endif; ?>

  <div class="grid2" style="margin-top:2.5rem">
    <section>
      <h2>Where your hours come from</h2>
      <ul class="rows">
        <?php foreach ($bal['passes'] as $w): ?>
          <li>
            <span class="rows__main"><strong><?= h($w['tier_name'] ?? 'Hours added by the Lounge') ?></strong>
              <span class="muted small"><?= $w['expires_at'] ? 'Use by ' . h(dt($w['expires_at'])->format('F j, Y')) : 'No expiry' ?></span></span>
            <span class="pill"><?= hours_label((int) $w['credits_remaining']) ?> left</span>
          </li>
        <?php endforeach; ?>
        <?php if ($membership && $membership['credits_per_period'] !== null && $bal['membership'] > 0): ?>
          <li>
            <span class="rows__main"><strong><?= h($membership['name']) ?> hours</strong>
              <span class="muted small"><?= $user['membership_status'] === 'active' ? 'Unused hours roll over each month' : 'Paused until your membership payment is updated' ?></span></span>
            <span class="pill"><?= hours_label($bal['membership']) ?></span>
          </li>
        <?php endif; ?>
        <?php if (!$bal['passes'] && !($bal['membership'] > 0) && !$bal['unlimited']): ?>
          <li><span class="muted">No hours on your account yet.</span></li>
        <?php endif; ?>
      </ul>
      <?php if ($membership && (int) $membership['guest_passes_month'] > 0 && $user['membership_status'] === 'active'): ?>
        <p class="small muted" style="margin-top:1rem">Guest passes this month: <strong><?= (int) $user['guest_passes_remaining'] ?> of <?= (int) $membership['guest_passes_month'] ?></strong></p>
      <?php endif; ?>
      <?php if (has_walk_in_privilege((int) $user['id'])): ?>
        <p class="small muted">Your Ten-Hour Pack also lets you walk in during Lounge hours, subject to room availability.</p>
      <?php endif; ?>
    </section>

    <section>
      <h2>Upcoming visits</h2>
      <ul class="rows">
        <?php foreach ($upcoming as $b): ?>
          <li>
            <span class="rows__main"><strong><?= h(fmt_date($b['booking_date'])) ?></strong>
              <span class="muted small"><?= h(fmt_time($b['start_time'])) ?> to <?= h(fmt_time(booking_end($b)->format('H:i:s'))) ?><?= (int) $b['used_guest_pass'] ? ', with ' . h($b['guest_name']) : '' ?></span></span>
            <a class="small" href="<?= h(url('my-bookings.php#b' . $b['id'])) ?>">Change</a>
          </li>
        <?php endforeach; ?>
        <?php if (!$upcoming): ?>
          <li><span class="muted">Nothing booked yet.</span></li>
        <?php endif; ?>
      </ul>
    </section>
  </div>
<?php
page_end();
