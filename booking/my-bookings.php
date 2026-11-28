<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * The guest's visits: upcoming (move, cancel, add to calendar) and past.
 * Cancelling goes through a confirmation that says plainly whether the
 * hours come back (24 hours or more ahead) or are kept by the Lounge.
 */
$user = require_login();
$window = setting_int('cancel_window_hours', 24);

/** A booking of this guest's, or back to the list. */
function own_booking(array $user, int $id): array
{
    $b = booking_by_id($id);
    if (!$b || (int) $b['user_id'] !== (int) $user['id']) {
        flash('That visit was not found.', 'error');
        redirect('my-bookings.php');
    }
    return $b;
}

if (is_post() && post('action') === 'cancel') {
    csrf_check();
    $b = own_booking($user, (int) post('id'));
    try {
        $r = cancel_booking($b, 'auto');
        flash($r['refunded']
            ? 'Visit cancelled. ' . ($r['hours'] ? hours_label($r['hours']) . ' went back to your account' : 'Nothing was charged for it') . ($r['guest_pass'] ? ', and your guest pass too.' : '.')
            : 'Visit cancelled. As it was less than ' . $window . ' hours away, the hours ' . ((int) $b['used_guest_pass'] ? 'and guest pass ' : '') . 'are not returned.');
    } catch (UserError $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('my-bookings.php');
}

$tab = ($_GET['tab'] ?? '') === 'past' ? 'past' : 'upcoming';
$cancelling = isset($_GET['cancel']) ? own_booking($user, (int) $_GET['cancel']) : null;
if ($cancelling && $cancelling['status'] !== 'confirmed') {
    $cancelling = null;
}

$nowTs = ts();
if ($tab === 'upcoming') {
    $rows = q_all("SELECT * FROM bookings WHERE user_id = ? AND status = 'confirmed'
                   AND TIMESTAMP(booking_date, start_time) + INTERVAL duration_hours HOUR > ?
                   ORDER BY booking_date, start_time", [$user['id'], $nowTs]);
} else {
    $rows = q_all("SELECT * FROM bookings WHERE user_id = ? AND (status <> 'confirmed'
                   OR TIMESTAMP(booking_date, start_time) + INTERVAL duration_hours HOUR <= ?)
                   ORDER BY booking_date DESC, start_time DESC LIMIT 100", [$user['id'], $nowTs]);
}

$statusText = [
    'confirmed' => ['Visited', ''], 'completed' => ['Visited', ''], 'no_show' => ['Missed', 'pill--warn'],
    'cancelled' => ['Cancelled', ''],
];

page_start('My visits', ['user' => $user, 'nav' => 'visits']);
echo headline('My', 'visits.');

if ($cancelling):
    $free = within_free_cancel_window($cancelling);
    $hrs = (int) $cancelling['credits_deducted'];
    $pass = (int) $cancelling['used_guest_pass']; ?>
  <section class="panel cancel" aria-labelledby="cancel-h">
    <h2 id="cancel-h" style="margin-top:0">Cancel <?= h(fmt_date($cancelling['booking_date'])) ?> at <?= h(fmt_time($cancelling['start_time'])) ?>?</h2>
    <?php if ($free): ?>
      <p><?= $hrs ? 'The ' . hours_label($hrs) . ' for this visit go back to your account' : 'This visit is part of your membership, so nothing is lost' ?><?= $pass ? ', with your guest pass' : '' ?>.</p>
    <?php else: ?>
      <p class="notice notice--error" style="margin-bottom:1rem">This visit starts in less than <?= $window ?> hours. If you cancel now, <?= $hrs ? 'the ' . hours_label($hrs) : 'the visit' ?><?= $pass ? ' and the guest pass' : '' ?> will not be returned.</p>
    <?php endif; ?>
    <form method="post" class="actions">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="cancel">
      <input type="hidden" name="id" value="<?= (int) $cancelling['id'] ?>">
      <button type="submit" class="btn btn--danger">Cancel this visit</button>
      <a class="btn btn--quiet" href="<?= h(url('my-bookings.php')) ?>">Keep it</a>
    </form>
  </section>
<?php endif; ?>

  <nav class="tabs" aria-label="Visits">
    <a href="<?= h(url('my-bookings.php')) ?>"<?= $tab === 'upcoming' ? ' aria-current="page"' : '' ?>>Upcoming</a>
    <a href="<?= h(url('my-bookings.php?tab=past')) ?>"<?= $tab === 'past' ? ' aria-current="page"' : '' ?>>Past and cancelled</a>
  </nav>

  <ul class="rows visits">
    <?php foreach ($rows as $b):
        $end = booking_end($b);
        $free = within_free_cancel_window($b);
        [$st, $cls] = $statusText[$b['status']] ?? [$b['status'], ''];
        if ($b['status'] === 'cancelled') {
            $st = (int) $b['cancel_refunded'] ? 'Cancelled, hours returned' : 'Cancelled late';
        }
        $detail = hours_label((int) $b['duration_hours'])
            . ((int) $b['used_guest_pass'] ? ', with ' . $b['guest_name'] : '')
            . ((int) $b['is_unlimited'] ? ', included in Vita Radiate' : '')
            . ($tab === 'upcoming' && !$free ? ', less than ' . $window . ' hours away' : ''); ?>
      <li id="b<?= (int) $b['id'] ?>">
        <span class="rows__main">
          <strong><?= h(fmt_date($b['booking_date'])) ?>, <?= h(fmt_time($b['start_time'])) ?> to <?= h(fmt_time($end->format('H:i:s'))) ?></strong>
          <span class="muted small"><?= h($detail) ?></span>
        </span>
        <span class="rows__side">
          <?php if ($tab === 'upcoming'): ?>
            <a class="btn btn--sm btn--quiet" href="<?= h(url('booked.php?id=' . (int) $b['id'])) ?>">Details</a>
            <?php if ($free): ?>
              <a class="btn btn--sm btn--quiet" href="<?= h(url('book.php?move=' . (int) $b['id'] . '&m=' . substr($b['booking_date'], 0, 7))) ?>">Move</a>
            <?php endif; ?>
            <a class="btn btn--sm btn--danger" href="<?= h(url('my-bookings.php?cancel=' . (int) $b['id'])) ?>">Cancel</a>
          <?php else: ?>
            <span class="pill <?= h($cls) ?>"><?= h($st) ?></span>
          <?php endif; ?>
        </span>
      </li>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
      <li><span class="muted"><?= $tab === 'upcoming' ? 'No upcoming visits.' : 'Nothing here yet.' ?></span>
        <?php if ($tab === 'upcoming'): ?><a class="btn btn--sm" href="<?= h(url('book.php')) ?>">Book a visit</a><?php endif; ?></li>
    <?php endif; ?>
  </ul>
  <?php if ($tab === 'upcoming' && $rows): ?>
    <p class="small muted" style="margin-top:1.25rem">Visits can be moved or cancelled with hours returned up to <?= $window ?> hours before they start.</p>
  <?php endif; ?>
<?php
page_end();
