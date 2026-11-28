<?php
declare(strict_types=1);

/*
 * Profile photos. Uploads are re-drawn as a 320 px square JPEG (which also
 * drops camera metadata such as location) and kept in app/storage/avatars,
 * which the web cannot reach; avatar.php serves them to signed-in users.
 * Without a photo, the person's initials stand in.
 */

const AVATAR_DIR = APP_DIR . '/storage/avatars';
const AVATAR_SIZE = 320;
const AVATAR_MAX_BYTES = 8 * 1024 * 1024;

function initials(array $u): string
{
    $words = preg_split('/\s+/', trim((string) ($u['full_name'] ?? ''))) ?: [];
    $words = array_values(array_filter($words, fn($w) => $w !== ''));
    if (!$words) {
        return mb_strtoupper(mb_substr((string) ($u['email'] ?? '?'), 0, 1));
    }
    $first = mb_substr($words[0], 0, 1);
    $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

/** The round photo, or initials when there is none. */
function avatar_html(array $u, string $size = ''): string
{
    $cls = 'avatar' . ($size !== '' ? ' avatar--' . $size : '');
    if (!empty($u['avatar_file'])) {
        return '<img class="' . $cls . '" src="' . h(url('avatar.php?id=' . (int) $u['id'] . '&v=' . substr(md5((string) $u['avatar_file']), 0, 8))) . '" alt="">';
    }
    return '<span class="' . $cls . ' avatar--initials" aria-hidden="true">' . h(initials($u)) . '</span>';
}

/** Save an uploaded photo for this person, replacing any earlier one. */
function save_avatar(array $u, array $file): void
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new UserError('Choose a photo first.');
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) $file['size'] > AVATAR_MAX_BYTES) {
        throw new UserError('That photo is too large. Use one under 8 MB.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new UserError('The photo did not upload. Try again.');
    }
    if (!function_exists('imagecreatefromstring')) {
        throw new UserError('Photo uploads are not available on this server yet.');
    }
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
        throw new UserError('Use a JPG, PNG or WebP photo.');
    }
    if ($info[0] * $info[1] > 40_000_000) {
        throw new UserError('That photo is too large. Use a smaller one.');
    }
    $src = @imagecreatefromstring((string) file_get_contents($file['tmp_name']));
    if (!$src) {
        throw new UserError('That file could not be read as a photo.');
    }
    // Phones store "which way is up" separately; apply it before cropping.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (int) (@exif_read_data($file['tmp_name'])['Orientation'] ?? 1);
        $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($angle) {
            $src = imagerotate($src, $angle, 0) ?: $src;
        }
    }
    $w = imagesx($src);
    $hgt = imagesy($src);
    $side = min($w, $hgt);
    $dst = imagecreatetruecolor(AVATAR_SIZE, AVATAR_SIZE);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 242, 235, 224));
    imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($hgt - $side, 2), AVATAR_SIZE, AVATAR_SIZE, $side, $side);

    if (!is_dir(AVATAR_DIR)) {
        @mkdir(AVATAR_DIR, 0755, true);
    }
    $name = (int) $u['id'] . '-' . bin2hex(random_bytes(6)) . '.jpg';
    if (!imagejpeg($dst, AVATAR_DIR . '/' . $name, 86)) {
        throw new UserError('The photo could not be saved. Try again.');
    }
    $old = (string) ($u['avatar_file'] ?? '');
    q('UPDATE users SET avatar_file = ?, updated_at = ? WHERE id = ?', [$name, ts(), $u['id']]);
    if ($old !== '') {
        @unlink(AVATAR_DIR . '/' . basename($old));
    }
}

function remove_avatar(array $u): void
{
    $old = (string) ($u['avatar_file'] ?? '');
    q('UPDATE users SET avatar_file = NULL, updated_at = ? WHERE id = ?', [ts(), $u['id']]);
    if ($old !== '') {
        @unlink(AVATAR_DIR . '/' . basename($old));
    }
}
