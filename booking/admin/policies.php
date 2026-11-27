<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require_once APP_DIR . '/lib/admin.php';

/* The four policy pages guests agree to. Simple HTML: <p>, <h2>, <ul><li>, <strong>, <a>. */
$admin = require_admin();
$pages = q_all('SELECT * FROM policy_pages ORDER BY FIELD(slug, "rules", "refund-policy", "terms", "privacy")');
$slug = (string) ($_GET['slug'] ?? $_POST['slug'] ?? ($pages[0]['slug'] ?? 'rules'));
$page = q_row('SELECT * FROM policy_pages WHERE slug = ?', [$slug]);
if (!$page) {
    redirect('admin/policies.php');
}

if (is_post()) {
    admin_action(function () use ($slug) {
        $title = trim((string) post('title'));
        $content = (string) post('content');
        if ($title === '' || trim(strip_tags($content)) === '') {
            throw new UserError('A policy needs a title and some text.');
        }
        // Keep the markup policies need; drop anything else (scripts, styles, event handlers).
        $content = strip_tags($content, '<p><h2><h3><ul><ol><li><strong><em><a><br>');
        $content = preg_replace('/\s+on\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $content);
        $content = preg_replace('/href\s*=\s*([\'"])\s*javascript:[^\'"]*\1/i', 'href="#"', $content);
        q('UPDATE policy_pages SET title = ?, content = ?, updated_at = ? WHERE slug = ?', [mb_substr($title, 0, 120), $content, ts(), $slug]);
        return 'Saved. Guests see the new text straight away.';
    }, 'admin/policies.php?slug=' . rawurlencode($slug));
}

admin_start('Policies', 'settings', $admin);
echo headline('Policy', 'pages.');
?>
  <nav class="tabs" aria-label="Policies">
    <?php foreach ($pages as $p): ?>
      <a href="<?= h(url('admin/policies.php?slug=' . rawurlencode($p['slug']))) ?>"<?= $p['slug'] === $slug ? ' aria-current="page"' : '' ?>><?= h($p['title']) ?></a>
    <?php endforeach; ?>
  </nav>
  <form method="post" class="stack" style="margin-top:1.5rem;max-width:52rem">
    <?= csrf_field() ?><input type="hidden" name="slug" value="<?= h($slug) ?>">
    <label class="field"><span class="field__label">Title</span><input type="text" name="title" value="<?= h($page['title']) ?>" maxlength="120"></label>
    <label class="field"><span class="field__label">Text</span>
      <textarea name="content" rows="24" class="mono"><?= h($page['content']) ?></textarea>
      <span class="field__hint">Paragraphs in &lt;p&gt;, headings in &lt;h2&gt;, lists in &lt;ul&gt;&lt;li&gt;. Last saved <?= h(dt($page['updated_at'])->format('M j, Y g:i a')) ?>.</span></label>
    <div class="actions">
      <button class="btn" type="submit">Save</button>
      <a class="btn btn--quiet" href="<?= h(url('policy.php?slug=' . rawurlencode($slug))) ?>" target="_blank" rel="noopener">View as guests see it</a>
    </div>
  </form>
<?php
page_end();
