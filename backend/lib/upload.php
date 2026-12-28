<?php
declare(strict_types=1);

/** Secure image upload: validates real MIME, decodes + re-encodes via GD (strips any embedded code/EXIF), random file name. */
function save_image_upload(array $file, string $subdir, int $maxWidth = 1600): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) fail('Upload failed', 400);
    if ($file['size'] > 8 * 1024 * 1024) fail('Image must be under 8 MB', 413);
    if (!is_uploaded_file($file['tmp_name'])) fail('Invalid upload', 400);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) fail('Only JPG, PNG or WebP images are allowed', 415);
    if ($info[0] * $info[1] > 40000000) fail('Image dimensions too large', 413);

    $src = match ($mime) { 'image/jpeg' => imagecreatefromjpeg($file['tmp_name']), 'image/png' => imagecreatefrompng($file['tmp_name']), default => imagecreatefromwebp($file['tmp_name']) };
    if (!$src) fail('Could not read image', 400);
    [$w, $h] = [imagesx($src), imagesy($src)];
    if ($w > $maxWidth) { $nh = (int) round($h * $maxWidth / $w); $dst = imagecreatetruecolor($maxWidth, $nh); imagealphablending($dst, false); imagesavealpha($dst, true); imagecopyresampled($dst, $src, 0, 0, 0, 0, $maxWidth, $nh, $w, $h); imagedestroy($src); $src = $dst; }

    $sub = preg_replace('/[^a-z0-9_-]/', '', $subdir);
    $dir = rtrim((string) env('UPLOAD_DIR', dirname(__DIR__, 2) . '/uploads'), '/') . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) fail('Upload folder not writable', 500);
    // Self-heal: make sure uploaded files can never run as code, even if the folder was recreated.
    $guard = dirname($dir) . '/.htaccess';
    if (!is_file($guard)) @file_put_contents($guard, "Options -Indexes -ExecCGI\n<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n<FilesMatch \"(?i)\\.(php|phtml|phar|pl|py|cgi|sh)$\">\n  Require all denied\n</FilesMatch>\n");
    $name = bin2hex(random_bytes(12)) . '.webp';
    if (!imagewebp($src, $dir . '/' . $name, 85)) fail('Could not save image', 500);
    imagedestroy($src);
    return '/uploads/' . $sub . '/' . $name;
}

/** Remove an uploaded image file from disk, but only if nothing else (product, category, banner) still uses it. */
function delete_upload_if_unused(string $url): void {
    if (!preg_match('#^/uploads/([a-z0-9_-]+)/([a-f0-9]+\.(webp|jpg|png))$#', $url, $m)) return;
    if (val('SELECT 1 FROM product_images WHERE url = ? LIMIT 1', [$url]) || val('SELECT 1 FROM categories WHERE image = ? OR size_chart = ? LIMIT 1', [$url, $url])
        || val('SELECT 1 FROM banners WHERE image = ? LIMIT 1', [$url]) || val('SELECT 1 FROM products WHERE size_chart = ? LIMIT 1', [$url])) return;
    $base = realpath(rtrim((string) env('UPLOAD_DIR', dirname(__DIR__, 2) . '/uploads'), '/'));
    if (!$base) return;
    $file = realpath($base . '/' . $m[1] . '/' . $m[2]);
    if ($file && strpos($file, $base) === 0 && is_file($file)) @unlink($file);
}

/** Product video: checked by real file type (not the name), random file name, stored where scripts can never run. Not re-encoded, so keep clips short. */
function save_video_upload(array $file): string {
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) fail('Video is larger than the server upload limit. Use a shorter or compressed clip (under 40 MB).', 413);
    if ($err !== UPLOAD_ERR_OK) fail('Upload failed', 400);
    if ($file['size'] > 40 * 1024 * 1024) fail('Video must be under 40 MB', 413);
    if (!is_uploaded_file($file['tmp_name'])) fail('Invalid upload', 400);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'][$mime] ?? null;
    if (!$ext) fail('Only MP4, WebM or MOV videos are allowed', 415);
    $dir = rtrim((string) env('UPLOAD_DIR', dirname(__DIR__, 2) . '/uploads'), '/') . '/videos';
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) fail('Upload folder not writable', 500);
    $guard = dirname($dir) . '/.htaccess';
    if (!is_file($guard)) @file_put_contents($guard, "Options -Indexes -ExecCGI\n<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n<FilesMatch \"(?i)\\.(php|phtml|phar|pl|py|cgi|sh)$\">\n  Require all denied\n</FilesMatch>\n");
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) fail('Could not save video', 500);
    return '/uploads/videos/' . $name;
}

function delete_video_if_unused(?string $url): void {
    if (!$url || !preg_match('#^/uploads/videos/([a-f0-9]+\.(mp4|webm|mov))$#', $url, $m)) return;
    if (val('SELECT 1 FROM products WHERE video = ? LIMIT 1', [$url])) return;
    $base = realpath(rtrim((string) env('UPLOAD_DIR', dirname(__DIR__, 2) . '/uploads'), '/'));
    if (!$base) return;
    $file = realpath($base . '/videos/' . $m[1]);
    if ($file && strpos($file, $base) === 0 && is_file($file)) @unlink($file);
}
