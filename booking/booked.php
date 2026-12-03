<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * "You're booked": shown right after booking or moving a visit, and
 * reachable from My visits. Only facts the portal knows: the visit, the
 * address (with a directions link), the arrival rule, what is included,
 * the free-cancellation deadline. Arrival notes and a phone number appear
 * only once staff fill them in under Admin > Settings.
 */
$user = require_login();
$b = booking_by_id((int) ($_GET['id'] ?? 0));
if (!$b || (int) $b['user_id'] !== (int) $user['id']) {
    redirect('my-bookings.php');
}
if ($b['status'] !== 'confirmed') {
    flash('That visit is no longer booked.', 'error');
    redirect('my-bookings.php');
}

$start = booking_start($b);
$end = booking_end($b);
$window = setting_int('cancel_window_hours', 24);
$freeUntil = $start->modify("-$window hours");
$canChange = $freeUntil > now();
$address = (string) setting('business_address', '');
$notes = trim((string) setting('arrival_notes', ''));
$phone = trim((string) setting('lounge_phone', ''));
$email = (string) setting('contact_email', 'hello@radiantwave.com');
$moved = ($_GET['moved'] ?? '') === '1';
$firstVisit = !(int) q_val("SELECT COUNT(*) FROM bookings WHERE user_id = ? AND status IN ('completed','confirmed')
                             AND TIMESTAMP(booking_date, start_time) < ?", [$user['id'], ts($start)]);

// Google Calendar "add event" link; times in UTC.
$utc = new DateTimeZone('UTC');
$gcal = 'https://calendar.google.com/calendar/render?' . http_build_query([
    'action'   => 'TEMPLATE',
    'text'     => 'Radiant Wave Lounge',
    'dates'    => $start->setTimezone($utc)->format('Ymd\THis\Z') . '/' . $end->setTimezone($utc)->format('Ymd\THis\Z'),
    'details'  => 'Please arrive 10 minutes early. Change or cancel: ' . url('my-bookings.php'),
    'location' => $address,
]);
$directions = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);

page_start("You're booked", ['user' => $user, 'nav' => 'visits']);
?>
  <section class="booked">
    <p class="booked__lead"><?= $moved ? 'Your visit has moved.' : "You're booked." ?> A confirmation is on its way to <?= h($user['email']) ?>.</p>
    <h1 class="booked__when"><?= h($start->format('l, F j')) ?><br><em><?= h(fmt_time($start->format('H:i:s'))) ?> to <?= h(fmt_time($end->format('H:i:s'))) ?></em></h1>
    <p class="muted"><?= hours_label((int) $b['duration_hours']) ?><?= (int) $b['used_guest_pass'] ? ', with ' . h($b['guest_name']) : '' ?><?= (int) $b['is_unlimited'] ? ', included in Vita Radiate' : '' ?></p>

    <div class="booked__actions">
      <a class="btn" href="<?= h($gcal) ?>" target="_blank" rel="noopener">Add to Google Calendar</a>
      <a class="btn btn--quiet" href="<?= h(ics_url((int) $b['id'])) ?>">Apple or Outlook calendar</a>
    </div>
  </section>

  <div class="booked__grid">
    <section>
      <h2>Getting here</h2>
      <p><?= h($address) ?></p>
      <p><a href="<?= h($directions) ?>" target="_blank" rel="noopener">Get directions</a></p>
      <?php if ($notes !== ''): ?>
        <div class="booked__notes"><?= nl2br(h($notes)) ?></div>
      <?php endif; ?>
      <p>Please arrive 10 minutes early so you can settle in.</p>
    </section>

    <section>
      <h2>Ready for you</h2>
      <ul class="booked__list">
        <li><svg class="booked__ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 10h11v3.5a5.5 5.5 0 0 1-5.5 5.5h0A5.5 5.5 0 0 1 5 13.5z"/><path d="M16 11.5h1.25a2.25 2.25 0 0 1 0 4.5H15.6"/><path d="M8.5 3.5c-.9.9.9 2.1 0 3M12.5 3.5c-.9.9.9 2.1 0 3"/><path d="M4 21.5h13"/></svg>A beverage and a snack</li>
        <li><svg class="booked__ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="3.5" width="16" height="14" rx="1.5"/><path d="M4 8h16M4 13h16"/><path d="M6.5 17.5V21M10 17.5V21M14 17.5V21M17.5 17.5V21"/></svg>A warm blanket</li>
        <li><svg class="booked__ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10.5C3 8 5 7 7.5 7c2.2 0 3.3 1.3 4.5 1.3S14.3 7 16.5 7C19 7 21 8 21 10.5c0 3-1.8 5.5-4.5 5.5-2 0-3-1.6-4.5-1.6S9.5 16 7.5 16C4.8 16 3 13.5 3 10.5z"/><path d="M6.3 11.3c.9.9 2.5.9 3.4 0M14.3 11.3c.9.9 2.5.9 3.4 0"/><path d="M3 10H1.5M21 10h1.5"/></svg>An eye mask</li>
      </ul>
      <p class="muted small">The Lounge is a quiet room. Phones on silent, please.<?php if ($firstVisit): ?> Wear whatever you find comfortable for sitting back and resting.<?php endif; ?></p>
    </section>

    <section>
      <h2>If plans change</h2>
      <?php if ($canChange): ?>
        <p>You can move or cancel for free until <strong><?= h(fmt_time($freeUntil->format('H:i:s'))) ?>, <?= h($freeUntil->format('l, F j')) ?></strong>. After that, the hours for this visit are kept.</p>
        <p class="actions">
          <a class="btn btn--sm btn--quiet" href="<?= h(url('book.php?move=' . (int) $b['id'] . '&m=' . substr($b['booking_date'], 0, 7))) ?>">Move this visit</a>
          <a class="btn btn--sm btn--danger" href="<?= h(url('my-bookings.php?cancel=' . (int) $b['id'])) ?>">Cancel</a>
        </p>
      <?php else: ?>
        <p>This visit is less than <?= $window ?> hours away, so it can no longer be moved, and cancelling it does not return the hours.</p>
        <p class="actions"><a class="btn btn--sm btn--quiet" href="<?= h(url('my-bookings.php?cancel=' . (int) $b['id'])) ?>">Cancel</a></p>
      <?php endif; ?>
      <p class="small muted">Questions? <?= $phone !== '' ? 'Call or text ' . h($phone) . ', or email ' : 'Email ' ?><a href="mailto:<?= h($email) ?>"><?= h($email) ?></a>.</p>
    </section>
  </div>

  <p style="margin-top:2.5rem"><a href="<?= h(url('dashboard.php')) ?>">Back to my hours</a> &nbsp; <a href="<?= h(url('my-bookings.php')) ?>">All my visits</a></p>
<?php
page_end();
