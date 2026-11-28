<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

/* A profile photo: your own, or anyone's for staff. */
$me = current_user();
$id = (int) ($_GET['id'] ?? 0);
if (!$me || ($id !== (int) $me['id'] && $me['role'] !== 'admin')) {
    http_response_code(404);
    exit;
}
$u = $id === (int) $me['id'] ? $me : user_by_id($id);
$file = $u && $u['avatar_file'] ? AVATAR_DIR . '/' . basename((string) $u['avatar_file']) : '';
if ($file === '' || !is_file($file)) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
readfile($file);
