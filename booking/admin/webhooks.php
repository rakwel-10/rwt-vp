<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/* Everything GoHighLevel sent to the portal, newest first. */
$admin = require_admin();
$page = max(1, (int) ($_GET['p'] ?? 1));
$only = in_array($_GET['status'] ?? '', ['ok', 'duplicate', 'rejected', 'error'], true) ? $_GET['status'] : '';
$per = 40;
$rows = q_all('SELECT * FROM webhook_logs' . ($only ? ' WHERE status = ?' : '') . ' ORDER BY id DESC LIMIT ' . ($per + 1) . ' OFFSET ' . (($page - 1) * $per),
              $only ? [$only] : []);
$more = count($rows) > $per;
$rows = array_slice($rows, 0, $per);

admin_start('Incoming log', 'logs', $admin);
echo headline('From', 'GoHighLevel.');
?>
  <nav class="tabs" aria-label="Logs">
    <a href="<?= h(url('admin/webhooks.php')) ?>" aria-current="page">Incoming (purchases)</a>
    <a href="<?= h(url('admin/notifications.php')) ?>">Outgoing (emails)</a>
  </nav>
  <p class="small" style="margin:1rem 0">Show:
    <?php foreach (['' => 'All', 'ok' => 'Applied', 'duplicate' => 'Duplicates', 'rejected' => 'Rejected', 'error' => 'Errors'] as $k => $label): ?>
      <a href="<?= h(url('admin/webhooks.php' . ($k ? '?status=' . $k : ''))) ?>"<?= $k === $only ? ' aria-current="true" style="font-weight:600"' : '' ?>><?= $label ?></a>&nbsp;
    <?php endforeach; ?>
  </p>
  <ul class="rows log">
    <?php foreach ($rows as $r):
        $body = json_decode($r['payload'], true) ?: [];
        $f = $body ? wh_parse($body) : ['email' => '', 'tier' => '']; ?>
      <li>
        <details>
          <summary>
            <span class="rows__main">
              <strong><?= h($r['event_type'] ?: 'Unknown') ?><?= $f['tier'] ? ', ' . h($f['tier']) : '' ?><?= $f['email'] ? ', ' . h($f['email']) : '' ?></strong>
              <span class="small muted"><?= h(dt($r['created_at'])->format('M j, Y g:i:s a')) ?>, HTTP <?= (int) $r['http_status'] ?><?= $r['error_message'] ? ': ' . h($r['error_message']) : '' ?></span>
            </span>
            <?= status_pill($r['status']) ?>
          </summary>
          <pre class="json"><?= h(json_encode($body ?: $r['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre>
        </details>
      </li>
    <?php endforeach; ?>
    <?php if (!$rows): ?><li><span class="muted">Nothing received yet.</span></li><?php endif; ?>
  </ul>
  <?= pager($page, $more, $only ? ['status' => $only] : []) ?>
<?php
page_end();
