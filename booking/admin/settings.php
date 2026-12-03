<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/* Lounge settings. Every value applies from the next page load. */
$admin = require_admin();
$days = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];
$numbers = [
    'chair_capacity'         => ['Chairs', 'How many guests can be in the Lounge in the same hour.', 1, 50],
    'max_visit_hours'        => ['Longest visit (hours)', 'Guests choose 1 hour up to this.', 1, 8],
    'cancel_window_hours'    => ['Free cancellation (hours before)', 'Cancelled or moved at least this long before the visit: hours go back.', 0, 168],
    'min_notice_minutes'     => ['Minimum notice (minutes)', 'How soon before a visit guests can still book online.', 0, 1440],
    'unlimited_active_cap'   => ['Vita Radiate: upcoming visits at once', 'Most visits an unlimited member can have booked ahead.', 1, 50],
    'window_days_priority_1' => ['Vita Radiate books ahead (days)', '', 1, 365],
    'window_days_priority_2' => ['Vita Restore books ahead (days)', '', 1, 365],
    'window_days_priority_3' => ['Vita Recharge books ahead (days)', '', 1, 365],
    'window_days_priority_4' => ['Hour passes book ahead (days)', '', 1, 365],
    'login_link_minutes'     => ['Sign-in link lasts (minutes)', '', 5, 1440],
    'welcome_link_hours'     => ['Welcome email link lasts (hours)', 'The sign-in link in a new guest’s first email. 2160 hours is 90 days. Change the wording of that email in GHL to match.', 1, 2160],
];
$texts = [
    'business_address' => 'Lounge address (calendar files and emails)',
    'contact_email'    => 'Contact email',
    'lounge_phone'     => 'Lounge phone for guests (optional)',
];

if (is_post()) {
    admin_action(function () use ($days, $numbers, $texts) {
        $changes = [];
        foreach ($numbers as $key => [$label, , $min, $max]) {
            $v = (int) post($key);
            if ($v < $min || $v > $max) {
                throw new UserError("$label must be between $min and $max.");
            }
            $changes[$key] = (string) $v;
        }
        foreach ($days as $k => $name) {
            if (post("closed_$k") === '1') {
                $changes["hours_$k"] = '';
                continue;
            }
            $o = (int) post("open_$k");
            $c = (int) post("close_$k");
            if ($c <= $o) {
                throw new UserError("$name: closing time must be after opening time.");
            }
            $changes["hours_$k"] = sprintf('%02d:00-%02d:00', $o, $c);
        }
        foreach ($texts as $key => $label) {
            $changes[$key] = trim((string) post($key));
        }
        $changes['arrival_notes'] = mb_substr(trim(str_replace("", '', (string) post('arrival_notes'))), 0, 1500);
        if (!filter_var($changes['contact_email'], FILTER_VALIDATE_EMAIL)) {
            throw new UserError('Enter a valid contact email.');
        }
        tx(function () use ($changes) {
            foreach ($changes as $k => $v) {
                set_setting($k, $v);
            }
        });
        return 'Settings saved.';
    }, 'admin/settings.php');
}

$secretSet = webhook_secret() !== '';
$notifySet = ghl_notify_url() !== '';
$outbox = q_row("SELECT SUM(status='pending') AS waiting, SUM(status='failed') AS failed FROM notification_outbox");

admin_start('Settings', 'settings', $admin);
echo headline('Lounge', 'settings.');
?>
  <form method="post" class="settings">
    <?= csrf_field() ?>
    <section>
      <h2>Opening hours</h2>
      <p class="muted small">Visits start on the hour and must end by closing time. Close single days or hours on the Closures page.</p>
      <div class="hours-grid">
        <?php foreach ($days as $k => $name):
            $oh = opening_hours(dt('next ' . $name)); ?>
          <div class="hours-row">
            <span class="hours-row__day"><?= $name ?></span>
            <select name="open_<?= $k ?>" aria-label="<?= $name ?> opens"><?= hour_options($oh[0] ?? 9, 5, 22) ?></select>
            <span class="muted">to</span>
            <select name="close_<?= $k ?>" aria-label="<?= $name ?> closes"><?= hour_options($oh[1] ?? 17, 6, 23) ?></select>
            <label class="check" style="margin:0"><input type="checkbox" name="closed_<?= $k ?>" value="1"<?= $oh ? '' : ' checked' ?>> <span>Closed</span></label>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <section>
      <h2>Booking rules</h2>
      <div class="grid2">
        <?php foreach ($numbers as $key => [$label, $hint, $min, $max]): ?>
          <label class="field">
            <span class="field__label"><?= h($label) ?></span>
            <input type="number" name="<?= $key ?>" value="<?= h((string) setting($key, '')) ?>" min="<?= $min ?>" max="<?= $max ?>" required>
            <?php if ($hint): ?><span class="field__hint"><?= h($hint) ?></span><?php endif; ?>
          </label>
        <?php endforeach; ?>
      </div>
    </section>

    <section>
      <h2>Lounge details</h2>
      <div class="grid2">
        <?php foreach ($texts as $key => $label): ?>
          <label class="field"><span class="field__label"><?= h($label) ?></span>
            <input type="text" name="<?= $key ?>" value="<?= h((string) setting($key, '')) ?>" maxlength="255"></label>
        <?php endforeach; ?>
      </div>
      <label class="field" style="max-width:40rem"><span class="field__label">Arrival notes (optional)</span>
        <textarea name="arrival_notes" rows="5" maxlength="1500" placeholder="e.g. Free parking in front of the building. Use the side entrance; Suite 103 is on the left."><?= h((string) setting('arrival_notes', '')) ?></textarea>
        <span class="field__hint">Shown to guests on the page after they book, under the address. Leave empty to hide it.</span></label>
    </section>

    <p><button class="btn" type="submit">Save settings</button></p>
  </form>

  <section>
    <h2>GoHighLevel connection</h2>
    <ul class="rows">
      <li><span class="rows__main"><strong>Purchases from GoHighLevel</strong>
        <span class="small muted">Webhook address: <?= h(url('api/ghl-webhook.php')) ?>?key=… (the key is the GitHub secret BOOK_WEBHOOK_SECRET)</span></span>
        <?= $secretSet ? '<span class="pill pill--ok">Connected</span>' : '<span class="pill pill--warn">No key set</span>' ?></li>
      <li><span class="rows__main"><strong>Emails through GoHighLevel</strong>
        <span class="small muted">Set by the GitHub secret BOOK_GHL_NOTIFY_URL. <?= (int) ($outbox['waiting'] ?? 0) ?> waiting, <?= (int) ($outbox['failed'] ?? 0) ?> failed.</span></span>
        <?= $notifySet ? '<span class="pill pill--ok">Connected</span>' : '<span class="pill pill--warn">Not set</span>' ?></li>
    </ul>
    <p class="small"><a href="<?= h(url('admin/webhooks.php')) ?>">Incoming log</a> &nbsp; <a href="<?= h(url('admin/notifications.php')) ?>">Email log</a> &nbsp; <a href="<?= h(url('admin/policies.php')) ?>">Edit policy pages</a></p>
  </section>
<?php
page_end();
