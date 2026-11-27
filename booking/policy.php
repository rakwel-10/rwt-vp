<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$page = q_row('SELECT * FROM policy_pages WHERE slug = ?', [(string) ($_GET['slug'] ?? '')]);
if (!$page) {
    message_page('Not found', 'Page not', 'found.', '<p><a href="' . h(url('')) . '">Back to the booking portal</a></p>', current_user(), 404);
}
page_start($page['title'], ['user' => current_user()]);
echo headline($page['title']);
echo '<p class="muted small">Last updated ' . h(dt($page['updated_at'])->format('F j, Y')) . '</p>';
// Policy HTML is written by admins in Admin > Policies.
echo '<div class="prose">' . $page['content'] . '</div>';
page_end();
