<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

if (current_user()) {
    redirect(after_login_path());
}

$error = null;
$sent = false;
$devLink = null;
$email = '';

if (is_post()) {
    csrf_check();
    $email = trim((string) post('email'));
    try {
        $devLink = request_login_link($email);
        $sent = true;
    } catch (UserError $e) {
        $error = $e->getMessage();
    }
}

page_start('Sign in', ['page_class' => 'page--narrow']);

if ($sent): ?>
  <?= headline('Check your', 'email.') ?>
  <p class="lede">If <strong><?= h($email) ?></strong> has Lounge hours with us, a sign-in link is on its way. It works once, for <?= setting_int('login_link_minutes', 20) ?> minutes.</p>
  <p class="muted small">Nothing arriving? Check your spam folder, and make sure this is the email you used at checkout.</p>
  <?php if ($devLink): ?>
    <p class="notice notice--info">Local testing only: <a href="<?= h($devLink) ?>">open the sign-in link</a></p>
  <?php endif; ?>
  <p><a href="<?= h(url('login.php')) ?>">Use a different email</a></p>
<?php else: ?>
  <?= headline('Book your', 'Lounge time.') ?>
  <p class="lede">Enter the email you used at checkout and we'll send you a link to sign in. No password needed.</p>
  <?php if ($error): ?><p class="notice notice--error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <form method="post" class="panel" novalidate>
    <?= csrf_field() ?>
    <label class="field">
      <span class="field__label">Email</span>
      <input type="email" name="email" value="<?= h($email) ?>" autocomplete="email" inputmode="email" required autofocus>
    </label>
    <button type="submit" class="btn btn--wide">Email me a sign-in link</button>
  </form>
  <p class="muted small" style="margin-top:1.5rem">Just bought a pass or membership? We've already emailed you a link to choose your first visit.</p>
<?php endif;

page_end();
