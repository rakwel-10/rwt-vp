<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/*
 * Closures: whole days (holidays) or some hours (maintenance, private
 * events). Guests cannot book into them. Visits already booked are not
 * touched - the page lists them so staff can move or cancel each one.
 */
$admin = require_admin();

if (is_post()) {
    admin_action(function () {
        if (post('action') === 'delete') {
            q('DELETE FROM blackout_dates WHERE id = ?', [(int) post('id')]);
            return 'Closure removed. Those hours can be booked again.';
        }
        $date = (string) post('date');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new UserError('Choose a date.');
        }
        $to = (string) post('to_date') ?: $date;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $date) {
            throw new UserError('The last day must be on or after the first day.');
        }
        if (dt($date)->diff(dt($to))->days > 60) {
            throw new UserError('Add at most 60 days at once.');
        }
        $whole = post('whole') === '1';
        $from = (int) post('from_hour');
        $until = (int) post('to_hour');
        if (!$whole && $until <= $from) {
            throw new UserError('The end time must be after the start time.');
        }
        $reason = trim((string) post('reason')) ?: 'Closed';
        $n = 0;
        for ($d = dt($date); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            q('INSERT INTO blackout_dates (blackout_date, start_time, end_time, reason, created_at) VALUES (?, ?, ?, ?, ?)',
              [$d->format('Y-m-d'), $whole ? null : sprintf('%02d:00:00', $from), $whole ? null : sprintf('%02d:00:00', $until),
               mb_substr($reason, 0, 160), ts()]);
            $n++;
        }
        return 'Closure added for ' . $n . ' day' . ($n === 1 ? '' : 's') . '. Check below for visits already booked in it.';
    }, 'admin/blackouts.php');
}

$rows = q_all('SELECT * FROM blackout_dates WHERE blackout_date >= ? ORDER BY blackout_date, start_time', [now()->format('Y-m-d')]);
// Visits already booked inside a closure.
$clashes = [];
foreach ($rows as $bo) {
    $black = blackout_hours($bo['blackout_date']);
    foreach (q_all("SELECT b.*, u.full_name FROM bookings b JOIN users u ON u.id = b.user_id
                    WHERE b.booking_date = ? AND b.status = 'confirmed'", [$bo['blackout_date']]) as $b) {
        $h0 = (int) substr($b['start_time'], 0, 2);
        for ($i = 0; $i < (int) $b['duration_hours']; $i++) {
            if (isset($black[$h0 + $i])) {
                $clashes[$b['id']] = $b;
                break;
            }
        }
    }
}

admin_start('Closures', 'closures', $admin);
echo headline('Closures', '');
?>
  <div class="split">
    <section>
      <?php if ($clashes): ?>
        <div class="notice notice--error">
          <strong><?= count($clashes) ?> booked visit<?= count($clashes) === 1 ? ' falls' : 's fall' ?> inside a closure.</strong> They are still booked; move or cancel each one:
          <ul style="margin:.5rem 0 0">
            <?php foreach ($clashes as $b): ?>
              <li><a href="<?= h(url('admin/?d=' . $b['booking_date'])) ?>"><?= h($b['full_name']) ?>, <?= h(fmt_date($b['booking_date'])) ?> at <?= h(fmt_time($b['start_time'])) ?></a></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
      <ul class="rows">
        <?php foreach ($rows as $bo): ?>
          <li>
            <span class="rows__main"><strong><?= h(dt($bo['blackout_date'])->format('l, F j, Y')) ?></strong>
              <span class="small muted"><?= $bo['start_time'] === null ? 'All day' : h(fmt_time($bo['start_time'])) . ' to ' . h(fmt_time($bo['end_time'])) ?>, <?= h($bo['reason']) ?></span></span>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $bo['id'] ?>">
              <button class="btn btn--sm btn--quiet" type="submit">Remove</button></form>
          </li>
        <?php endforeach; ?>
        <?php if (!$rows): ?><li><span class="muted">No closures coming up. The Lounge follows its normal opening hours.</span></li><?php endif; ?>
      </ul>
    </section>

    <aside class="panel">
      <h2 class="side__h">Add a closure</h2>
      <form method="post" class="stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <label class="field"><span class="field__label">First day</span><input type="date" name="date" required min="<?= h(now()->format('Y-m-d')) ?>"></label>
        <label class="field"><span class="field__label">Last day (leave empty for one day)</span><input type="date" name="to_date" min="<?= h(now()->format('Y-m-d')) ?>"></label>
        <label class="check"><input type="checkbox" name="whole" value="1" checked> <span>Closed all day</span></label>
        <div class="row2">
          <label class="field"><span class="field__label">Or closed from</span><select name="from_hour"><?= hour_options(12, 6, 22) ?></select></label>
          <label class="field"><span class="field__label">until</span><select name="to_hour"><?= hour_options(13, 7, 23) ?></select></label>
        </div>
        <label class="field"><span class="field__label">Reason (shown to staff)</span><input type="text" name="reason" maxlength="160" placeholder="e.g. Thanksgiving"></label>
        <button class="btn btn--wide" type="submit">Add closure</button>
        <p class="small muted">Untick "Closed all day" to close only the hours chosen.</p>
      </form>
    </aside>
  </div>
<?php
page_end();
