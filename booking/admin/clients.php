<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/* Clients: search, and add someone by hand (optionally with a package). */
$admin = require_admin();

if (is_post() && post('action') === 'add') {
    $newId = 0;
    admin_action(function () use (&$newId) {
        $email = normalize_email((string) post('email'));
        if (user_by_email($email)) {
            throw new UserError($email . ' is already a client.');
        }
        [$u] = tx(fn() => upsert_user_from_ghl([
            'email' => $email, 'full_name' => trim((string) post('full_name')), 'phone' => post('phone'),
        ]));
        $newId = (int) $u['id'];
        $tier = (string) post('tier');
        $msg = 'Added ' . ($u['full_name'] ?: $email) . '.';
        if ($tier !== '') {
            $msg .= ' ' . admin_event($u, 'purchase', $tier) . '. A welcome email with a sign-in link is on its way.';
        }
        return $msg;
    }, 'admin/clients.php?q=' . rawurlencode((string) post('email')));
}

$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['p'] ?? 1));
$per = 50;
$where = '1';
$args = [];
if ($q !== '') {
    $where = '(u.full_name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $args = [$like, $like, $like];
}
$rows = q_all("SELECT u.*,
                 (SELECT COALESCE(SUM(credits_remaining),0) FROM credit_wallets w
                   WHERE w.user_id = u.id AND (w.expires_at IS NULL OR w.expires_at >= ?)
                     AND (w.source_type <> 'membership' OR u.membership_status = 'active')) AS hours,
                 (SELECT COUNT(*) FROM bookings b WHERE b.user_id = u.id AND b.status = 'confirmed'
                   AND b.booking_date >= ?) AS upcoming
               FROM users u WHERE $where ORDER BY u.created_at DESC LIMIT " . ($per + 1) . ' OFFSET ' . (($page - 1) * $per),
              array_merge([ts(), now()->format('Y-m-d')], $args));
$more = count($rows) > $per;
$rows = array_slice($rows, 0, $per);

admin_start('Clients', 'clients', $admin);
echo headline('Clients', '');
?>
  <div class="split">
    <section>
      <form method="get" class="search">
        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Name, email or phone" aria-label="Search clients">
        <button class="btn btn--quiet" type="submit">Search</button>
        <?php if ($q !== ''): ?><a class="btn btn--quiet" href="<?= h(url('admin/clients.php')) ?>">Clear</a><?php endif; ?>
      </form>
      <ul class="rows">
        <?php foreach ($rows as $u): $unl = tier_is_unlimited(active_membership($u)); ?>
          <li>
            <span class="rows__main">
              <a href="<?= h(url('admin/client-view.php?id=' . (int) $u['id'])) ?>"><strong><?= h($u['full_name'] ?: '(no name)') ?></strong></a>
              <span class="small muted"><?= h($u['email']) ?><?= $u['phone'] ? ', ' . h($u['phone']) : '' ?></span>
            </span>
            <span class="rows__side">
              <?php if ($u['role'] === 'admin'): ?><span class="pill pill--dark">Admin</span><?php endif; ?>
              <?php if (!(int) $u['is_active']): ?><span class="pill pill--warn">Paused</span><?php endif; ?>
              <span class="pill"><?= h(plan_label($u)) ?></span>
              <span class="pill"><?= $unl ? 'Unlimited' : hours_label((int) $u['hours']) ?></span>
              <?php if ((int) $u['upcoming']): ?><span class="pill pill--ok"><?= (int) $u['upcoming'] ?> upcoming</span><?php endif; ?>
            </span>
          </li>
        <?php endforeach; ?>
        <?php if (!$rows): ?><li><span class="muted"><?= $q !== '' ? 'No client matches “' . h($q) . '”.' : 'No clients yet.' ?></span></li><?php endif; ?>
      </ul>
      <?= pager($page, $more, $q !== '' ? ['q' => $q] : []) ?>
    </section>

    <aside class="panel">
      <h2 class="side__h">Add a client</h2>
      <form method="post" class="stack">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <label class="field"><span class="field__label">Full name</span><input type="text" name="full_name" required maxlength="160"></label>
        <label class="field"><span class="field__label">Email</span><input type="email" name="email" required></label>
        <label class="field"><span class="field__label">Phone</span><input type="text" name="phone" maxlength="40"></label>
        <label class="field"><span class="field__label">Package</span>
          <select name="tier">
            <option value="">None for now</option>
            <?php foreach (tiers() as $t): ?><option value="<?= h($t['slug']) ?>"><?= h($t['name']) ?></option><?php endforeach; ?>
          </select>
          <span class="field__hint">Adds the package's hours (or starts the membership) and emails a welcome sign-in link.</span>
        </label>
        <button class="btn btn--wide" type="submit">Add client</button>
      </form>
    </aside>
  </div>
<?php
page_end();
