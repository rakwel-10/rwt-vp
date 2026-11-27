<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/* Every email/text the portal asked GoHighLevel to send, and whether GHL took it. */
$admin = require_admin();

if (is_post()) {
    admin_action(function () {
        if (post('action') === 'retry_all') {
            $n = q("UPDATE notification_outbox SET status = 'pending', attempts = 0, next_attempt_at = ? WHERE status = 'failed'", [ts()])->rowCount();
            [$sent, $waiting] = deliver_due_outbox(200);
            return "Retried $n failed. Sent $sent, still waiting $waiting.";
        }
        $row = q_row('SELECT * FROM notification_outbox WHERE id = ?', [(int) post('id')]);
        if (!$row) {
            throw new UserError('Message not found.');
        }
        q("UPDATE notification_outbox SET status = 'pending', next_attempt_at = ? WHERE id = ?", [ts(), $row['id']]);
        $ok = deliver_outbox(q_row('SELECT * FROM notification_outbox WHERE id = ?', [$row['id']]));
        if (!$ok) {
            throw new UserError('GoHighLevel did not accept it: ' . (q_val('SELECT last_error FROM notification_outbox WHERE id = ?', [$row['id']]) ?: 'no answer') . '. It will be retried automatically.');
        }
        return 'Sent.';
    }, 'admin/notifications.php');
}

$page = max(1, (int) ($_GET['p'] ?? 1));
$per = 50;
$rows = q_all('SELECT o.*, u.full_name, u.email FROM notification_outbox o JOIN users u ON u.id = o.user_id
               ORDER BY o.id DESC LIMIT ' . ($per + 1) . ' OFFSET ' . (($page - 1) * $per));
$more = count($rows) > $per;
$rows = array_slice($rows, 0, $per);
$failed = (int) q_val("SELECT COUNT(*) FROM notification_outbox WHERE status = 'failed'");
$names = [
    'welcome' => 'Welcome', 'login_link' => 'Sign-in link', 'hours_added' => 'Hours added', 'membership_started' => 'Membership started',
    'membership_renewed' => 'Monthly refill', 'plan_changed' => 'Plan changed', 'membership_cancelled' => 'Membership cancelled',
    'payment_failed' => 'Payment failed', 'booking_confirmed' => 'Booking confirmed', 'booking_cancelled' => 'Booking cancelled',
    'booking_rescheduled' => 'Booking moved', 'reminder_24h' => 'Reminder, day before', 'reminder_2h' => 'Reminder, 2 hours before',
];

admin_start('Email log', 'logs', $admin);
echo headline('Emails', 'sent.');
?>
  <nav class="tabs" aria-label="Logs">
    <a href="<?= h(url('admin/webhooks.php')) ?>">Incoming (purchases)</a>
    <a href="<?= h(url('admin/notifications.php')) ?>" aria-current="page">Outgoing (emails)</a>
  </nav>
  <?php if (ghl_notify_url() === ''): ?>
    <p class="notice notice--error" style="margin-top:1rem">The GoHighLevel email address (BOOK_GHL_NOTIFY_URL) is not set, so messages wait here until it is.</p>
  <?php endif; ?>
  <?php if ($failed): ?>
    <form method="post" style="margin:1rem 0"><?= csrf_field() ?><input type="hidden" name="action" value="retry_all">
      <button class="btn btn--sm btn--quiet" type="submit">Retry <?= $failed ?> failed</button></form>
  <?php endif; ?>
  <ul class="rows log">
    <?php foreach ($rows as $r): ?>
      <li>
        <span class="rows__main">
          <strong><?= h($names[$r['event']] ?? $r['event']) ?>, <?= h($r['full_name'] ?: $r['email']) ?></strong>
          <span class="small muted"><?= h(dt($r['created_at'])->format('M j, Y g:i a')) ?><?= $r['sent_at'] ? ', sent ' . h(dt($r['sent_at'])->format('g:i a')) : '' ?><?= (int) $r['attempts'] > 1 ? ', ' . (int) $r['attempts'] . ' tries' : '' ?><?= $r['last_error'] && $r['status'] !== 'sent' ? ': ' . h($r['last_error']) : '' ?></span>
        </span>
        <span class="rows__side">
          <?= status_pill($r['status']) ?>
          <?php if ($r['status'] !== 'sent'): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <button class="btn btn--sm btn--quiet" type="submit">Send now</button></form>
          <?php endif; ?>
        </span>
      </li>
    <?php endforeach; ?>
    <?php if (!$rows): ?><li><span class="muted">No messages yet.</span></li><?php endif; ?>
  </ul>
  <?= pager($page, $more) ?>
<?php
page_end();
