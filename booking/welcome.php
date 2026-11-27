<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/* First sign-in: agree to the Lounge policies once, before booking. */
$user = require_login();
if ($user['policy_accepted_at']) {
    redirect(after_login_path());
}

$error = null;
if (is_post()) {
    csrf_check();
    if (post('agree') !== '1') {
        $error = 'Tick the box to agree before continuing.';
    } else {
        q('UPDATE users SET policy_accepted_at = ?, updated_at = ? WHERE id = ?', [ts(), ts(), $user['id']]);
        redirect(after_login_path());
    }
}

page_start('Welcome', ['user' => $user, 'page_class' => 'page--narrow']);
?>
  <?= headline('One thing before', 'your first visit.') ?>
  <p class="lede">Please read how visits, cancellations and your hours work. You only need to do this once.</p>
  <ul class="rows" style="margin-bottom:2rem">
    <li><a href="<?= h(url('policy.php?slug=rules')) ?>" target="_blank" rel="noopener">Lounge rules</a></li>
    <li><a href="<?= h(url('policy.php?slug=refund-policy')) ?>" target="_blank" rel="noopener">Cancellations and refunds</a></li>
    <li><a href="<?= h(url('policy.php?slug=terms')) ?>" target="_blank" rel="noopener">Terms of use</a></li>
    <li><a href="<?= h(url('policy.php?slug=privacy')) ?>" target="_blank" rel="noopener">Privacy</a></li>
  </ul>
  <?php if ($error): ?><p class="notice notice--error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label class="check"><input type="checkbox" name="agree" value="1"> <span>I have read and agree to the Lounge rules, cancellation policy, terms and privacy policy.</span></label>
    <button type="submit" class="btn btn--wide">Agree and continue</button>
  </form>
<?php
page_end();
