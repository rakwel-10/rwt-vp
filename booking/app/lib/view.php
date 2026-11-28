<?php
declare(strict_types=1);

/*
 * Page frame shared by every portal page.
 *   page_start('Book a visit', ['user' => $user, 'nav' => 'book']);
 *   ... page body ...
 *   page_end();
 */

function asset(string $file): string
{
    $path = dirname(APP_DIR) . '/assets/' . $file;
    $v = is_file($path) ? substr(md5_file($path), 0, 8) : '0';
    return url('assets/' . $file . '?v=' . $v);
}

function page_start(string $title, array $o = []): void
{
    $user = $o['user'] ?? null;
    $nav = $o['nav'] ?? '';
    $admin = !empty($o['admin']);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h($title) ?> · Radiant Wave Lounge</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Albert+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;1,6..72,400;1,6..72,500&display=swap">
<link rel="stylesheet" href="<?= h(asset('booking.css')) ?>">
<?php if (!empty($o['head'])) echo $o['head']; ?>
</head>
<body class="<?= $admin ? 'is-admin' : '' ?> <?= h($o['body_class'] ?? '') ?>">
<a class="skip" href="#main">Skip to content</a>
<div class="app">
<header class="bar">
  <a class="mark" href="<?= h(url($user ? ($admin ? 'admin/' : 'dashboard.php') : 'login.php')) ?>">
    Radiant Wave <em>Lounge</em><?php if ($admin): ?> <span class="mark__tag">Admin</span><?php endif; ?>
  </a>
  <?php if ($user): ?>
  <nav class="nav" aria-label="Main">
    <?php if ($admin): ?>
      <?= nav_link('admin/', 'Schedule', $nav === 'schedule') ?>
      <?= nav_link('admin/clients.php', 'Clients', $nav === 'clients') ?>
      <?= nav_link('admin/blackouts.php', 'Closures', $nav === 'closures') ?>
      <?= nav_link('admin/webhooks.php', 'Logs', $nav === 'logs') ?>
      <?= nav_link('admin/settings.php', 'Settings', $nav === 'settings') ?>
      <?= nav_link('dashboard.php', 'Guest view', false) ?>
    <?php else: ?>
      <?= nav_link('dashboard.php', 'My hours', $nav === 'dashboard') ?>
      <?= nav_link('book.php', 'Book a visit', $nav === 'book') ?>
      <?= nav_link('my-bookings.php', 'My visits', $nav === 'visits') ?>
      <?php if ($user['role'] === 'admin'): ?><?= nav_link('admin/', 'Admin', false) ?><?php endif; ?>
    <?php endif; ?>
    <form method="post" action="<?= h(url('logout.php')) ?>" class="nav__out">
      <?= csrf_field() ?><button type="submit">Sign out</button>
    </form>
  </nav>
  <?php endif; ?>
</header>
<main id="main" class="page <?= h($o['page_class'] ?? '') ?>">
<?php
    if ($f = flash()) {
        echo '<p class="notice notice--' . h($f['kind']) . '" role="status">' . h($f['msg']) . '</p>';
    }
}

function nav_link(string $path, string $label, bool $current): string
{
    return '<a href="' . h(url($path)) . '"' . ($current ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
}

function page_end(array $o = []): void
{
    ?>
</main>
<footer class="foot">
  <p>Radiant Wave Lounge, 7110 Forest Road, Suite 103, Richmond, Virginia</p>
  <p>
    <a href="<?= h(url('policy.php?slug=rules')) ?>">Lounge rules</a>
    <a href="<?= h(url('policy.php?slug=refund-policy')) ?>">Cancellations &amp; refunds</a>
    <a href="<?= h(url('policy.php?slug=terms')) ?>">Terms</a>
    <a href="<?= h(url('policy.php?slug=privacy')) ?>">Privacy</a>
    <a href="mailto:hello@radiantwave.com">hello@radiantwave.com</a>
  </p>
</footer>
</div>
<?php foreach ($o['scripts'] ?? [] as $s): ?>
<script src="<?= h(asset($s)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

/** Headline with the closing phrase in bronze italic: headline('Book a', 'visit') */
function headline(string $plain, string $accent = '', string $tag = 'h1'): string
{
    return "<$tag class=\"head\">" . h($plain) . ($accent !== '' ? ' <em>' . h($accent) . '</em>' : '') . "</$tag>";
}

/** A simple full page with one message, for errors and confirmations. */
function message_page(string $title, string $plain, string $accent, string $bodyHtml, ?array $user = null, int $status = 200): never
{
    http_response_code($status);
    page_start($title, ['user' => $user, 'page_class' => 'page--narrow']);
    echo headline($plain, $accent);
    echo $bodyHtml;
    page_end();
    exit;
}
