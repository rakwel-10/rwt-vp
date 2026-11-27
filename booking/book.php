<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * Book a visit (or move one: ?move=ID).
 * Choices travel in the query string - len, g (guest), m (month shown),
 * d (date), t (start hour) - so every step is a plain link and the page
 * works without JavaScript. assets/book.js swaps in ?partial=1 instead of
 * reloading.
 */
$user = require_login();
$maxLen = setting_int('max_visit_hours', 3);

$moving = null;
if (($mid = (int) ($_GET['move'] ?? $_POST['move'] ?? 0)) > 0) {
    $moving = booking_by_id($mid);
    if (!$moving || (int) $moving['user_id'] !== (int) $user['id'] || $moving['status'] !== 'confirmed') {
        flash('That visit cannot be moved.', 'error');
        redirect('my-bookings.php');
    }
    if (!within_free_cancel_window($moving)) {
        flash('Visits can be moved up to ' . setting_int('cancel_window_hours', 24) . ' hours before they start.', 'error');
        redirect('my-bookings.php');
    }
}

$rights = booking_rights($user);
$canGuest = !$moving && $rights['guest'];

/* ---------------------------------------------------------------- state */
$src = is_post() ? $_POST : $_GET;
$len = $moving ? (int) $moving['duration_hours'] : max(1, min($maxLen, (int) ($src['len'] ?? 1)));
$guest = $moving ? (bool) (int) $moving['used_guest_pass'] : ($canGuest && ($src['g'] ?? '') === '1');
$seats = $guest ? 2 : 1;
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($src['d'] ?? '')) ? (string) $src['d'] : null;
$hour = isset($src['t']) && $src['t'] !== '' ? (int) $src['t'] : null;
$month = preg_match('/^\d{4}-\d{2}$/', (string) ($src['m'] ?? '')) ? (string) $src['m'] : ($date ? substr($date, 0, 7) : now()->format('Y-m'));

$today = now()->setTime(0, 0);
$horizon = booking_horizon($user);
if ($month < $today->format('Y-m')) {
    $month = $today->format('Y-m');
}
if ($month > $horizon->format('Y-m')) {
    $month = $horizon->format('Y-m');
}

/** Link to this page with some choices changed. */
function pick(array $change): string
{
    global $len, $guest, $date, $hour, $month, $moving;
    $q = array_merge(['len' => $len, 'g' => $guest ? 1 : 0, 'm' => $month, 'd' => $date, 't' => $hour,
                      'move' => $moving['id'] ?? null], $change);
    return url('book.php?' . http_build_query(array_filter($q, fn($v) => $v !== null && $v !== '')));
}

/* ----------------------------------------------------------------- book */
$error = null;
if (is_post()) {
    csrf_check();
    try {
        if ($date === null || $hour === null) {
            throw new UserError('Choose a day and a start time.');
        }
        if (post('agree') !== '1') {
            throw new UserError('Tick the box to agree to the Lounge rules and cancellation policy.');
        }
        if ($moving) {
            $b = reschedule_booking($moving, $date, $hour, $len, null);
            flash('Your visit has moved to ' . fmt_date($b['booking_date']) . ' at ' . fmt_time($b['start_time']));
        } else {
            if (!$rights['ok']) {
                throw new UserError($rights['reason']);
            }
            $b = create_booking($user, $date, $hour, $len, $guest, ['guest_name' => post('guest_name')]);
            flash('You are booked for ' . fmt_date($b['booking_date']) . ' at ' . fmt_time($b['start_time']) . ' A confirmation is on its way to your email.');
        }
        redirect('my-bookings.php#b' . $b['id']);
    } catch (UserError $e) {
        $error = $e->getMessage();
        $user = user_by_id((int) $user['id']);
    }
}

/* ------------------------------------------------------------- the data */
$bal = balance_summary($user);
$hoursHave = $bal['unlimited'] ? PHP_INT_MAX : $bal['total'] + ($moving ? (int) $moving['credits_deducted'] : 0);
$cal = month_days($user, $month, $len, $seats, $moving);
$dayOk = false;
if ($date) {
    $days = substr($date, 0, 7) === $month ? $cal['days'] : month_days($user, substr($date, 0, 7), $len, $seats, $moving)['days'];
    $dayOk = ($days[$date]['status'] ?? '') === 'open';
}
$starts = $date && $dayOk ? guest_starts($user, $date, $len, $seats, $moving) : [];
if ($hour !== null && !isset($starts[$hour])) {
    $hour = null;
}
$cap = setting_int('chair_capacity', 8);

/* ------------------------------------------------------------- render */
function render_picker(): void
{
    global $user, $moving, $rights, $canGuest, $len, $guest, $date, $hour, $month, $maxLen,
           $hoursHave, $cal, $starts, $cap, $today, $horizon, $error, $bal, $dayOk;
    $first = $cal['first'];
    $prev = $first->modify('-1 month');
    $next = $first->modify('+1 month');
    ?>
  <div class="picker__choose">
    <section class="step" aria-labelledby="q-len">
      <h2 class="step__q" id="q-len">How long?</h2>
      <?php if ($moving): ?>
        <p class="muted small"><?= hours_label($len) ?><?= $guest ? ', with your guest' : '' ?>, the same as the visit you are moving.</p>
      <?php else: ?>
        <div class="seg" role="group" aria-label="Visit length">
          <?php for ($n = 1; $n <= $maxLen; $n++): $off = $n > $hoursHave; ?>
            <?php if ($off): ?>
              <span class="seg__opt is-off" title="You have <?= h(hours_label((int) $bal['total'])) ?>"><?= hours_label($n) ?></span>
            <?php else: ?>
              <a class="seg__opt" data-pick data-key="len-<?= $n ?>" href="<?= h(pick(['len' => $n, 't' => null])) ?>"<?= $n === $len ? ' aria-current="true"' : '' ?>><?= hours_label($n) ?></a>
            <?php endif; ?>
          <?php endfor; ?>
        </div>
        <?php if ($canGuest): ?>
          <div class="seg seg--guest" role="group" aria-label="Who is coming">
            <a class="seg__opt" data-pick data-key="g-0" href="<?= h(pick(['g' => 0, 't' => null])) ?>"<?= !$guest ? ' aria-current="true"' : '' ?>>Just me</a>
            <a class="seg__opt" data-pick data-key="g-1" href="<?= h(pick(['g' => 1, 't' => null])) ?>"<?= $guest ? ' aria-current="true"' : '' ?>>Me and a guest</a>
          </div>
          <p class="muted small">A guest uses one of your <?= (int) $user['guest_passes_remaining'] ?> guest pass<?= (int) $user['guest_passes_remaining'] === 1 ? '' : 'es' ?> this month and a second chair.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="step" aria-labelledby="q-day">
      <h2 class="step__q" id="q-day">Which day?</h2>
      <div class="cal">
        <div class="cal__head">
          <?php if ($prev->format('Y-m') >= $today->format('Y-m')): ?>
            <a class="cal__nav" data-pick data-key="prev" href="<?= h(pick(['m' => $prev->format('Y-m'), 'd' => null, 't' => null])) ?>" aria-label="Previous month">&lsaquo;</a>
          <?php else: ?><span class="cal__nav is-off" aria-hidden="true">&lsaquo;</span><?php endif; ?>
          <span class="cal__month"><?= h($first->format('F Y')) ?></span>
          <?php if ($next->format('Y-m') <= $horizon->format('Y-m')): ?>
            <a class="cal__nav" data-pick data-key="next" href="<?= h(pick(['m' => $next->format('Y-m'), 'd' => null, 't' => null])) ?>" aria-label="Next month">&rsaquo;</a>
          <?php else: ?><span class="cal__nav is-off" aria-hidden="true">&rsaquo;</span><?php endif; ?>
        </div>
        <div class="cal__grid">
          <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $wd): ?>
            <span class="cal__wd" aria-hidden="true"><?= $wd ?></span>
          <?php endforeach; ?>
          <?php for ($i = 0, $pad = (int) $first->format('w'); $i < $pad; $i++): ?><span></span><?php endfor; ?>
          <?php foreach ($cal['days'] as $d => $info):
              $label = dt($d)->format('l, F j') . ': ' . day_status_label($info['status']);
              $n = (int) substr($d, 8); ?>
            <?php if ($info['status'] === 'open'): ?>
              <a class="cal__day is-open" data-pick data-key="d-<?= h($d) ?>" href="<?= h(pick(['d' => $d, 't' => null])) ?>" aria-label="<?= h($label) ?>"<?= $d === $date ? ' aria-current="date"' : '' ?>><?= $n ?></a>
            <?php else: ?>
              <span class="cal__day is-<?= h($info['status']) ?>" title="<?= h(day_status_label($info['status'])) ?>" aria-label="<?= h($label) ?>"><?= $n ?></span>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
        <p class="cal__note muted small">You can book up to <?= h($horizon->format('F j')) ?>, <?= window_days(user_priority($user)) ?> days ahead with your plan.</p>
      </div>
    </section>
  </div>

  <div class="picker__time">
    <section class="step" aria-labelledby="q-time">
      <h2 class="step__q" id="q-time">What time?</h2>
      <?php if (!$date): ?>
        <p class="muted">Choose a day to see open times.</p>
      <?php elseif (!$starts): ?>
        <p class="muted"><?= h(dt($date)->format('l, F j')) ?> has no open times for <?= $guest ? 'two people' : 'a visit' ?> of <?= hours_label($len) ?>. Try another day<?= $len > 1 ? ' or a shorter visit' : '' ?>.</p>
      <?php else: ?>
        <p class="step__day"><?= h(dt($date)->format('l, F j')) ?></p>
        <div class="slots">
          <?php foreach ($starts as $h => $free): ?>
            <a class="slot" data-pick data-key="t-<?= (int) $h ?>" href="<?= h(pick(['t' => $h])) ?>"<?= $h === $hour ? ' aria-current="true"' : '' ?>>
              <span class="slot__t"><?= h(fmt_time(sprintf('%02d:00:00', $h))) ?></span>
              <span class="slot__f"><?= (int) $free ?> of <?= $cap ?> chairs free</span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <?php if ($date && $hour !== null):
        $start = visit_start($date, $hour);
        $end = $start->modify("+$len hours");
        $freeUntil = $start->modify('-' . setting_int('cancel_window_hours', 24) . ' hours'); ?>
      <section class="confirm" aria-labelledby="q-ok">
        <h2 class="confirm__when" id="q-ok"><?= h($start->format('l, F j')) ?><br><em><?= h(fmt_time($start->format('H:i:s'))) ?> to <?= h(fmt_time($end->format('H:i:s'))) ?></em></h2>
        <ul class="confirm__facts">
          <li><?= $bal['unlimited'] ? 'Included in your Vita Radiate membership' : 'Uses ' . hours_label($len) . ' of your Lounge hours' ?></li>
          <?php if ($guest): ?><li>You and one guest, two chairs</li><?php endif; ?>
          <?php if ($freeUntil > now()): ?>
            <li>Free to cancel or move until <?= h(fmt_time($freeUntil->format('H:i:s'))) ?>, <?= h($freeUntil->format('l, F j')) ?></li>
          <?php else: ?>
            <li><strong>Less than <?= setting_int('cancel_window_hours', 24) ?> hours away:</strong> this visit cannot be moved, and cancelling it does not return the hours<?= $guest ? ' or guest pass' : '' ?></li>
          <?php endif; ?>
        </ul>
        <?php if ($error): ?><p class="notice notice--error" role="alert"><?= h($error) ?></p><?php endif; ?>
        <form method="post" action="<?= h(url('book.php')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="len" value="<?= $len ?>">
          <input type="hidden" name="g" value="<?= $guest ? 1 : 0 ?>">
          <input type="hidden" name="d" value="<?= h($date) ?>">
          <input type="hidden" name="t" value="<?= (int) $hour ?>">
          <?php if ($moving): ?><input type="hidden" name="move" value="<?= (int) $moving['id'] ?>"><?php endif; ?>
          <?php if ($guest && !$moving): ?>
            <label class="field">
              <span class="field__label">Your guest's full name</span>
              <input type="text" name="guest_name" maxlength="160" autocomplete="off" required value="<?= h(post('guest_name')) ?>">
              <span class="field__hint">Everyone in the room is registered at booking.</span>
            </label>
          <?php endif; ?>
          <label class="check"><input type="checkbox" name="agree" value="1" required> <span>I agree to the <a href="<?= h(url('policy.php?slug=rules')) ?>" target="_blank" rel="noopener">Lounge rules</a> and <a href="<?= h(url('policy.php?slug=refund-policy')) ?>" target="_blank" rel="noopener">cancellation policy</a>.</span></label>
          <button type="submit" class="btn btn--wide"><?= $moving ? 'Move my visit' : 'Book this visit' ?></button>
        </form>
      </section>
    <?php elseif ($error): ?>
      <p class="notice notice--error" role="alert"><?= h($error) ?></p>
    <?php endif; ?>
  </div>
    <?php
}

if (($_GET['partial'] ?? '') === '1') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    render_picker();
    exit;
}

page_start($moving ? 'Move a visit' : 'Book a visit', ['user' => $user, 'nav' => 'book', 'page_class' => 'page--wide']);
echo headline($moving ? 'Move your' : 'Book a', 'visit.');

if ($moving): ?>
  <p class="notice notice--info">Moving your visit on <strong><?= h(fmt_date($moving['booking_date'])) ?> at <?= h(fmt_time($moving['start_time'])) ?></strong> It stays booked until you confirm the new time. <a href="<?= h(url('my-bookings.php')) ?>">Keep it as it is</a></p>
<?php elseif (!$rights['ok']): ?>
  <p class="notice notice--info"><?= h($rights['reason']) ?></p>
  <p><a class="btn btn--quiet" href="<?= h(url('dashboard.php')) ?>">Back to my hours</a></p>
<?php
    page_end();
    exit;
else: ?>
  <p class="lede"><?= $bal['unlimited'] ? 'Your Vita Radiate membership covers every visit.' : 'You have ' . h(hours_label((int) $bal['total'])) . ' to use.' ?> Visits start on the hour and can run up to <?= hours_label($maxLen) ?>.</p>
<?php endif; ?>
  <div class="picker" id="picker" aria-live="polite">
<?php render_picker(); ?>
  </div>
<?php
page_end(['scripts' => ['book.js']]);
