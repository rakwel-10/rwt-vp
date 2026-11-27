<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/*
 * Opening a sign-in link. GET only shows a button; the POST behind it is
 * what uses the link up (mail scanners open links, people press buttons).
 */
$raw = (string) ($_GET['t'] ?? $_POST['t'] ?? '');

if (is_post()) {
    csrf_check();
    $user = consume_login_token($raw);
    if ($user) {
        sign_in($user);
        redirect(after_login_path($user['_redirect'] ?? null));
    }
}

$tok = find_login_token($raw);
if (!$tok) {
    message_page('Link expired', 'This link has', 'expired.',
        '<p class="lede">Sign-in links work once and only for a short time. Ask for a fresh one and it will arrive in a moment.</p>'
        . '<p><a class="btn" href="' . h(url('login.php')) . '">Send me a new link</a></p>', null, 410);
}

$name = trim(explode(' ', trim((string) $tok['full_name']))[0] ?? '');
page_start('Sign in', ['page_class' => 'page--narrow']);
?>
  <?= headline('Welcome' . ($name !== '' ? ", $name" : '') . '.', '') ?>
  <p class="lede"><?= $tok['purpose'] === 'welcome'
        ? 'Your Lounge hours are ready. Continue to choose your first visit.'
        : 'Continue to your Lounge hours and visits.' ?></p>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="t" value="<?= h($raw) ?>">
    <button type="submit" class="btn btn--wide">Continue as <?= h($tok['email']) ?></button>
  </form>
  <p class="muted small" style="margin-top:1.25rem">Not you? <a href="<?= h(url('login.php')) ?>">Sign in with a different email</a>.</p>
<?php
page_end();
