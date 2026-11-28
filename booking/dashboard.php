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
$next = array_shift($upcoming);
$window = setting_int('cancel_window_hours', 24);
$address = (string) setting('business_address', '');

/** "Today", "Tomorrow", "In 5 days" for the next visit. */
function days_away(DateTimeImmutable $when): string
{
    $d = (int) now()->setTime(0, 0)->diff($when->setTime(0, 0))->format('%r%a');
    return $d <= 0 ? 'Today' : ($d === 1 ? 'Tomorrow' : "In $d days");
}

page_start('My hours', ['user' => $user, 'nav' => 'dashboard']);
?>
  <div class="dash__top">
    <div class="dash__hours">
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
        <p style="margin:0"><a class="btn" href="<?= h(url('book.php')) ?>"><?= $next ? 'Book another visit' : 'Book a visit' ?></a></p>
      <?php endif; ?>
    </div>

    <?php if ($next):
        $ns = booking_start($next); $ne = booking_end($next); ?>
      <section class="next" aria-labelledby="next-h">
        <h2 id="next-h" class="next__h">Your next visit</h2>
        <p class="next__when"><?= h($ns->format('l, F j')) ?><br><em><?= h(fmt_time($ns->format('H:i:s'))) ?> to <?= h(fmt_time($ne->format('H:i:s'))) ?></em></p>
        <p class="next__meta"><?= h(days_away($ns)) ?>, <?= hours_label((int) $next['duration_hours']) ?><?= (int) $next['used_guest_pass'] ? ', with ' . h($next['guest_name']) : '' ?></p>
        <p class="actions" style="margin:0">
          <a class="btn btn--sm" href="<?= h(url('booked.php?id=' . (int) $next['id'])) ?>">Visit details</a>
          <a class="btn btn--sm btn--quiet" href="<?= h(ics_url((int) $next['id'])) ?>">Add to calendar</a>
        </p>
      </section>
    <?php else: ?>
      <section class="next next--empty" aria-labelledby="next-h">
        <h2 id="next-h" class="next__h">No visit booked yet</h2>
        <p class="next__when">Choose an hour <em>that suits you.</em></p>
        <p class="next__meta">Visits start on the hour and run 1 to <?= setting_int('max_visit_hours', 3) ?> hours. Move or cancel free up to <?= $window ?> hours before.</p>
        <?php if ($rights['ok']): ?><p style="margin:0"><a class="btn btn--sm btn--quiet" href="<?= h(url('book.php')) ?>">See open times</a></p><?php endif; ?>
      </section>
    <?php endif; ?>
  </div>

  <div class="grid2 dash__more">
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

    <?php if ($upcoming): ?>
    <section>
      <h2>Later visits</h2>
      <ul class="rows">
        <?php foreach ($upcoming as $b): ?>
          <li>
            <span class="rows__main"><strong><?= h(fmt_date($b['booking_date'])) ?></strong>
              <span class="muted small"><?= h(fmt_time($b['start_time'])) ?> to <?= h(fmt_time(booking_end($b)->format('H:i:s'))) ?><?= (int) $b['used_guest_pass'] ? ', with ' . h($b['guest_name']) : '' ?></span></span>
            <a class="small" href="<?= h(url('booked.php?id=' . (int) $b['id'])) ?>">Details</a>
          </li>
        <?php endforeach; ?>
      </ul>
      <p class="small" style="margin-top:1rem"><a href="<?= h(url('my-bookings.php')) ?>">All my visits</a></p>
    </section>
    <?php else: ?>
    <section>
      <h2>Before you visit</h2>
      <ul class="rows">
        <li><span class="rows__main"><strong>Where</strong><span class="muted small"><?= h($address) ?></span></span>
          <a class="small" href="https://www.google.com/maps/search/?api=1&amp;query=<?= h(rawurlencode($address)) ?>" target="_blank" rel="noopener">Directions</a></li>
        <li><span class="rows__main"><strong>Arrive 10 minutes early</strong><span class="muted small">A beverage, a snack, a warm blanket and an eye mask are ready for you.</span></span></li>
        <li><span class="rows__main"><strong>Plans change?</strong><span class="muted small">Move or cancel up to <?= $window ?> hours before and your hours come back.</span></span></li>
      </ul>
    </section>
    <?php endif; ?>
  </div>
<?php
page_end();
