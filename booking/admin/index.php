<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/*
 * Master schedule: one day, hour by hour, with chairs used and every visit.
 * Staff can mark visits, cancel them (with or without returning hours),
 * book for a client, and log a Ten-Hour Pack walk-in.
 */
$admin = require_admin();
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['d'] ?? $_POST['d'] ?? '')) ? (string) ($_GET['d'] ?? $_POST['d']) : now()->format('Y-m-d');
$back = 'admin/?d=' . $date;

if (is_post()) {
    $_SESSION['sched_form'] = in_array(post('action'), ['book', 'walkin'], true) ? post('action') : '';
    admin_action(function () use ($admin) {
        $act = post('action');
        if (in_array($act, ['completed', 'no_show', 'refund', 'forfeit'], true)) {
            $b = booking_by_id((int) post('id'));
            if (!$b) {
                throw new UserError('Visit not found.');
            }
            $who = user_by_id((int) $b['user_id'])['full_name'];
            if ($act === 'completed' || $act === 'no_show') {
                mark_booking($b, $act, (int) $admin['id']);
                return $who . ($act === 'completed' ? ' marked as visited.' : ' marked as a no-show. Hours are not returned.');
            }
            $r = cancel_booking($b, $act, (int) $admin['id']);
            return 'Cancelled ' . $who . "'s visit" . ($r['refunded'] ? ', ' . hours_label($r['hours']) . ' returned.' : ', hours not returned.');
        }
        if ($act === 'book') {
            $client = client_by_email_or_fail(trim((string) post('email')));
            $b = create_booking($client, (string) post('d'), (int) post('hour'), (int) post('len'), post('guest') === '1', [
                'source' => 'admin', 'actor_id' => (int) $admin['id'], 'guest_name' => post('guest_name'),
                'note' => trim((string) post('note')) ?: null, 'notify' => post('notify') === '1',
            ]);
            return 'Booked ' . $client['full_name'] . ' for ' . fmt_date($b['booking_date']) . ' at ' . fmt_time($b['start_time']);
        }
        if ($act === 'walkin') {
            $client = client_by_email_or_fail(trim((string) post('email')));
            $b = record_walk_in($client, (int) post('len'), (int) $admin['id'], trim((string) post('note')) ?: null);
            return 'Walk-in logged for ' . $client['full_name'] . ', ' . hours_label((int) $b['duration_hours']) . ' from ' . fmt_time($b['start_time']);
        }
        throw new UserError('Unknown action.');
    }, $back);
}

$day = dt($date);
$oh = opening_hours($day);
$cap = setting_int('chair_capacity', 8);
$taken = seats_taken($date);
$black = blackout_hours($date);
$rows = q_all("SELECT b.*, u.full_name, u.email, u.phone FROM bookings b JOIN users u ON u.id = b.user_id
               WHERE b.booking_date = ? ORDER BY b.start_time, b.id", [$date]);
$byHour = [];
$cancelled = [];
foreach ($rows as $b) {
    if ($b['status'] === 'cancelled') {
        $cancelled[] = $b;
    } else {
        $byHour[(int) substr($b['start_time'], 0, 2)][] = $b;
    }
}
$guestsToday = array_sum(array_map(fn($b) => (int) $b['seats_used'], array_filter($rows, fn($b) => $b['status'] !== 'cancelled')));
$isPast = $day < now()->setTime(0, 0);

// Reopen the form that was just used if it came back with an error.
$openForm = (($_SESSION['flash']['kind'] ?? '') === 'error') ? ($_SESSION['sched_form'] ?? '') : '';
$openErr = $openForm ? (string) $_SESSION['flash']['msg'] : '';
unset($_SESSION['sched_form']);

admin_start('Schedule', 'schedule', $admin);
?>
  <div class="sched__top">
    <div>
      <h1 class="head" style="margin:0"><?= $date === now()->format('Y-m-d') ? 'Today, ' : h($day->format('l')) . ', ' ?><em><?= h($day->format('F j')) ?></em></h1>
      <p class="muted" style="margin:.5rem 0 0">
        <?= $oh ? 'Open ' . h(fmt_time(sprintf('%02d:00:00', $oh[0]))) . ' to ' . h(fmt_time(sprintf('%02d:00:00', $oh[1]))) : 'Closed' ?>,
        <?= count($rows) - count($cancelled) ?> visit<?= count($rows) - count($cancelled) === 1 ? '' : 's' ?>, <?= $guestsToday ?> chair<?= $guestsToday === 1 ? '' : 's' ?> booked in total
      </p>
    </div>
    <div class="sched__tools">
    <div class="sched__acts" role="group" aria-label="Add a visit">
      <button type="button" class="btn btn--sm" data-panel="side-book" aria-expanded="<?= $openForm === 'book' ? 'true' : 'false' ?>" aria-controls="side-book">Book for a client</button>
      <button type="button" class="btn btn--sm btn--quiet" data-panel="side-walkin" aria-expanded="<?= $openForm === 'walkin' ? 'true' : 'false' ?>" aria-controls="side-walkin">Log a walk-in</button>
    </div>
    <form class="sched__nav" method="get" action="<?= h(url('admin/')) ?>">
      <a class="btn btn--sm btn--quiet" href="<?= h(url('admin/?d=' . $day->modify('-1 day')->format('Y-m-d'))) ?>" aria-label="Previous day">&lsaquo;</a>
      <input type="date" name="d" value="<?= h($date) ?>" aria-label="Go to date" onchange="this.form.submit()">
      <a class="btn btn--sm btn--quiet" href="<?= h(url('admin/?d=' . $day->modify('+1 day')->format('Y-m-d'))) ?>" aria-label="Next day">&rsaquo;</a>
      <?php if ($date !== now()->format('Y-m-d')): ?><a class="btn btn--sm btn--quiet" href="<?= h(url('admin/')) ?>">Today</a><?php endif; ?>
    </form>
    </div>
  </div>

  <svg width="0" height="0" style="position:absolute" aria-hidden="true"><symbol id="chair-ic" viewBox="0 0 24 24"><path d="M6.5 11V7.5A3.5 3.5 0 0 1 10 4h4a3.5 3.5 0 0 1 3.5 3.5V11"/><path d="M4 10.5a2 2 0 0 1 2 2V14h12v-1.5a2 2 0 1 1 4 0V18a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1v-5.5a2 2 0 0 1 2-2z"/><path d="M5.5 19v2M18.5 19v2"/></symbol></svg>
  <div class="sched">
    <section class="sched__day" aria-label="Visits by hour">
      <?php if (!$oh && !$byHour): ?>
        <p class="muted">The Lounge is closed on <?= h($day->format('l')) ?>s.</p>
      <?php endif; ?>
      <?php
      $hours = $oh ? range($oh[0], $oh[1] - 1) : [];
      $hours = array_values(array_unique(array_merge($hours, array_keys($byHour))));
      sort($hours);
      foreach ($hours as $h):
          $used = $taken[$h] ?? 0; ?>
        <div class="hour<?= isset($black[$h]) ? ' hour--closed' : '' ?>">
          <div class="hour__label">
            <strong><?= h(fmt_time(sprintf('%02d:00:00', $h))) ?></strong>
            <?php if (isset($black[$h])): ?>
              <span class="small muted"><?= h($black[$h]) ?></span>
            <?php else: ?>
              <span class="chairs" role="img" aria-label="<?= $used ?> of <?= $cap ?> chairs booked">
                <?php for ($i = 0; $i < $cap; $i++): ?><svg class="chair<?= $i < $used ? ' on' : '' ?>" viewBox="0 0 24 24" aria-hidden="true"><use href="#chair-ic"/></svg><?php endfor; ?>
              </span>
              <span class="small muted"><?= $used ?> of <?= $cap ?> chairs booked</span>
            <?php endif; ?>
          </div>
          <div class="hour__visits">
            <?php foreach ($byHour[$h] ?? [] as $b): $end = booking_end($b); ?>
              <article class="visit visit--<?= h($b['status']) ?>">
                <div class="visit__who">
                  <a href="<?= h(url('admin/client-view.php?id=' . (int) $b['user_id'])) ?>"><strong><?= h($b['full_name'] ?: $b['email']) ?></strong></a>
                  <span class="small muted">
                    until <?= h(fmt_time($end->format('H:i:s'))) ?>, <?= hours_label((int) $b['duration_hours']) ?><?= (int) $b['used_guest_pass'] ? ', guest: ' . h($b['guest_name']) : '' ?><?= $b['source'] !== 'client' ? ', ' . ($b['source'] === 'walk_in' ? 'walk-in' : 'booked by staff') : '' ?><?= $b['phone'] ? ', ' . h($b['phone']) : '' ?>
                  </span>
                  <?php if ($b['admin_note']): ?><span class="small">Note: <?= h($b['admin_note']) ?></span><?php endif; ?>
                </div>
                <div class="visit__act">
                  <?php if ($b['status'] === 'confirmed'): ?>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="d" value="<?= h($date) ?>"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                      <button class="btn btn--sm btn--quiet" name="action" value="completed">Visited</button>
                      <button class="btn btn--sm btn--quiet" name="action" value="no_show" onclick="return confirm('Mark as a no-show? The hours are not returned.')">No-show</button>
                      <details class="more">
                        <summary class="btn btn--sm btn--quiet">Cancel</summary>
                        <div class="more__menu">
                          <button class="btn btn--sm btn--quiet" name="action" value="refund">Cancel and return hours</button>
                          <button class="btn btn--sm btn--danger" name="action" value="forfeit">Cancel, keep hours</button>
                        </div>
                      </details>
                    </form>
                  <?php else: ?>
                    <?= status_pill($b['status']) ?>
                  <?php endif; ?>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>

      <?php if ($cancelled): ?>
        <details class="cancelled">
          <summary><?= count($cancelled) ?> cancelled visit<?= count($cancelled) === 1 ? '' : 's' ?></summary>
          <ul class="rows">
            <?php foreach ($cancelled as $b): ?>
              <li><span class="rows__main"><strong><?= h($b['full_name']) ?></strong>
                <span class="small muted"><?= h(fmt_time($b['start_time'])) ?>, <?= hours_label((int) $b['duration_hours']) ?>, <?= (int) $b['cancel_refunded'] ? 'hours returned' : 'hours kept' ?></span></span></li>
            <?php endforeach; ?>
          </ul>
        </details>
      <?php endif; ?>
    </section>

      <dialog class="pop" id="side-book" aria-labelledby="side-book-h"<?= $openForm === 'book' ? ' data-open' : '' ?>>
        <div class="pop__head"><h2 class="pop__h" id="side-book-h">Book for a <em>client</em></h2><button type="button" class="pop__x" data-close aria-label="Close">&times;</button></div>
        <?php if ($openForm === 'book'): ?><p class="notice notice--error" role="alert" style="margin-bottom:1.25rem"><?= h($openErr) ?></p><?php endif; ?>
        <form method="post" class="stack">
          <?= csrf_field() ?><input type="hidden" name="action" value="book">
          <label class="field"><span class="field__label">Client email</span>
            <input type="email" name="email" list="client-emails" required autocomplete="off"></label>
          <label class="field"><span class="field__label">Date</span><input type="date" name="d" value="<?= h($date) ?>" required></label>
          <div class="row2">
            <label class="field"><span class="field__label">Start</span><select name="hour"><?= hour_options($oh[0] ?? 9) ?></select></label>
            <label class="field"><span class="field__label">Length</span><select name="len">
              <?php for ($n = 1; $n <= setting_int('max_visit_hours', 3); $n++): ?><option value="<?= $n ?>"><?= hours_label($n) ?></option><?php endfor; ?>
            </select></label>
          </div>
          <label class="check"><input type="checkbox" name="guest" value="1"> <span>Bringing a guest (uses a guest pass)</span></label>
          <label class="field"><span class="field__label">Guest's full name</span><input type="text" name="guest_name" maxlength="160"></label>
          <label class="field"><span class="field__label">Note</span><input type="text" name="note" maxlength="255"></label>
          <label class="check"><input type="checkbox" name="notify" value="1" checked> <span>Email the client a confirmation</span></label>
          <button class="btn btn--wide" type="submit">Book</button>
          <p class="small muted">Staff bookings skip the plan's booking window and the one-hour notice. Chairs and hours still apply.</p>
        </form>
      </dialog>

      <dialog class="pop" id="side-walkin" aria-labelledby="side-walkin-h"<?= $openForm === 'walkin' ? ' data-open' : '' ?>>
        <div class="pop__head"><h2 class="pop__h" id="side-walkin-h">Log a <em>walk-in</em></h2><button type="button" class="pop__x" data-close aria-label="Close">&times;</button></div>
        <?php if ($openForm === 'walkin'): ?><p class="notice notice--error" role="alert" style="margin-bottom:1.25rem"><?= h($openErr) ?></p><?php endif; ?>
        <form method="post" class="stack">
          <?= csrf_field() ?><input type="hidden" name="action" value="walkin"><input type="hidden" name="d" value="<?= h($date) ?>">
          <label class="field"><span class="field__label">Client email</span>
            <input type="email" name="email" list="client-emails" required autocomplete="off"></label>
          <label class="field"><span class="field__label">Length</span><select name="len">
            <?php for ($n = 1; $n <= setting_int('max_visit_hours', 3); $n++): ?><option value="<?= $n ?>"><?= hours_label($n) ?></option><?php endfor; ?>
          </select></label>
          <label class="field"><span class="field__label">Note</span><input type="text" name="note" maxlength="255"></label>
          <button class="btn btn--wide" type="submit">Log walk-in now</button>
          <p class="small muted">For Ten-Hour Pack holders. Starts at the current hour and uses their hours.</p>
        </form>
      </dialog>
  </div>
  <?= client_email_options() ?>
  <script>
  (() => {
    const btns = [...document.querySelectorAll('[data-panel]')];
    const sync = () => btns.forEach(b => b.setAttribute('aria-expanded', document.getElementById(b.dataset.panel).open));
    btns.forEach(b => b.addEventListener('click', () => {
      const d = document.getElementById(b.dataset.panel);
      d.showModal(); sync();
      d.querySelector('input:not([type=hidden])').focus();
    }));
    document.querySelectorAll('dialog.pop').forEach(d => {
      d.addEventListener('close', () => { sync(); document.querySelector('[data-panel="' + d.id + '"]').focus(); });
      // a click on the dimmed area outside the window closes it
      d.addEventListener('click', e => { if (e.target === d) d.close(); });
      d.querySelector('[data-close]').addEventListener('click', () => d.close());
      if (d.hasAttribute('data-open')) { d.showModal(); sync(); }
    });
  })();
  </script>
<?php
page_end();
