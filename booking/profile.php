<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/* Your profile: photo, name and phone. Email stays fixed (it links the account to purchases). */
$user = require_login();
$isAdmin = $user['role'] === 'admin';

if (is_post()) {
    csrf_check();
    try {
        $act = post('action');
        if ($act === 'photo') {
            save_avatar($user, $_FILES['photo'] ?? []);
            flash('Photo updated.');
        } elseif ($act === 'remove_photo') {
            remove_avatar($user);
            flash('Photo removed.');
        } elseif ($act === 'details') {
            $name = trim(preg_replace('/\s+/', ' ', (string) post('full_name')));
            $phone = trim((string) post('phone'));
            if ($name === '' || mb_strlen($name) > 160) {
                throw new UserError('Enter your full name.');
            }
            if ($phone !== '' && !preg_match('/^[0-9+().\s-]{7,40}$/', $phone)) {
                throw new UserError('Enter a phone number using digits, spaces, + or dashes.');
            }
            q('UPDATE users SET full_name = ?, phone = ?, updated_at = ? WHERE id = ?', [$name, $phone !== '' ? $phone : null, ts(), $user['id']]);
            flash('Profile saved.');
        }
    } catch (UserError $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('profile.php');
}

page_start('Profile', ['user' => $user, 'nav' => 'profile', 'admin' => $isAdmin, 'page_class' => 'page--narrow page--top']);
?>
  <div class="profile__head">
    <?= avatar_html($user, 'xl') ?>
    <div>
      <h1 class="head" style="margin:0 0 .35rem"><?= h($user['full_name'] ?: 'Your profile') ?></h1>
      <p class="muted" style="margin:0"><?= h($user['email']) ?><?= $isAdmin ? ', staff account' : '' ?></p>
    </div>
  </div>

  <section class="panel profile__block">
    <h2 class="side__h">Photo</h2>
    <form method="post" enctype="multipart/form-data" class="profile__photo">
      <?= csrf_field() ?><input type="hidden" name="action" value="photo">
      <input type="hidden" name="MAX_FILE_SIZE" value="<?= AVATAR_MAX_BYTES ?>">
      <label class="field" style="margin:0"><span class="field__label">Choose a photo</span>
        <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required>
        <span class="field__hint">JPG, PNG or WebP, under 8 MB. It is cropped to a square from the centre.</span></label>
      <p class="actions" style="margin:1rem 0 0"><button class="btn btn--sm" type="submit">Upload photo</button></p>
    </form>
    <?php if ($user['avatar_file']): ?>
      <form method="post" style="margin-top:.75rem"><?= csrf_field() ?><input type="hidden" name="action" value="remove_photo">
        <button class="linkbtn small" type="submit">Remove photo</button></form>
    <?php endif; ?>
  </section>

  <section class="panel profile__block">
    <h2 class="side__h">Details</h2>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="details">
      <label class="field"><span class="field__label">Full name</span>
        <input type="text" name="full_name" value="<?= h($user['full_name']) ?>" maxlength="160" required autocomplete="name"></label>
      <label class="field"><span class="field__label">Phone (optional)</span>
        <input type="tel" name="phone" value="<?= h((string) $user['phone']) ?>" maxlength="40" autocomplete="tel"></label>
      <label class="field"><span class="field__label">Email</span>
        <input type="email" value="<?= h($user['email']) ?>" disabled>
        <span class="field__hint">Your email links your account to your purchases. To change it, write to <?= h((string) setting('contact_email', 'hello@radiantwave.com')) ?>.</span></label>
      <button class="btn btn--sm" type="submit">Save profile</button>
    </form>
  </section>
<?php
page_end();
