<?php
declare(strict_types=1);
/**
 * 1200x630 JPEG used for link previews (WhatsApp / Facebook / Google). The whole product photo is shown (never cropped) on a soft
 * blurred copy of itself, and the result is cached on disk. WebP product photos are converted because WhatsApp is unreliable with them.
 */
require __DIR__ . '/lib/bootstrap.php';

$slug = (string) ($_GET['s'] ?? '');
$root = dirname(__DIR__);
function share_fallback(): void { header('Location: /img/logo/aasma-logo.png', true, 302); exit; }
if (!preg_match('/^[A-Za-z0-9_\-]{1,230}$/', $slug)) share_fallback();

$url = val('SELECT i.url FROM product_images i JOIN products p ON p.id = i.product_id WHERE p.slug = ? AND p.is_active = 1 ORDER BY i.sort_order, i.id LIMIT 1', [$slug]);
if (!$url || !preg_match('#^/uploads/([a-z0-9_\-]+)/([a-f0-9]+\.(?:webp|jpg|png))$#', (string) $url)) share_fallback();
$src = $root . $url;
if (!is_file($src)) share_fallback();

$dir = $root . '/uploads/share';
if (!is_dir($dir)) @mkdir($dir, 0755, true);
$cache = $dir . '/' . md5($slug . '|' . filemtime($src)) . '.jpg';

if (!is_file($cache)) {
    $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
    $im = match ($ext) { 'webp' => @imagecreatefromwebp($src), 'png' => @imagecreatefrompng($src), default => @imagecreatefromjpeg($src) };
    if (!$im) share_fallback();
    $w = imagesx($im); $h = imagesy($im);
    $W = 1200; $H = 630;

    // blurred full-bleed background from the photo itself (tiny copy scaled up = cheap blur)
    $scale = max($W / $w, $H / $h); $cw = (int) ceil($W / $scale); $ch = (int) ceil($H / $scale);
    $small = imagecreatetruecolor(60, 32);
    imagecopyresampled($small, $im, 0, 0, (int) (($w - $cw) / 2), (int) (($h - $ch) / 2), 60, 32, $cw, $ch);
    $mid = imagescale($small, 300, 158, IMG_BICUBIC);
    for ($k = 0; $k < 4; $k++) imagefilter($mid, IMG_FILTER_GAUSSIAN_BLUR);
    $bg = imagescale($mid, $W, $H, IMG_BICUBIC);
    imagedestroy($mid);
    imagealphablending($bg, true);
    imagefilledrectangle($bg, 0, 0, $W - 1, $H - 1, imagecolorallocatealpha($bg, 255, 255, 255, 72)); // white veil

    // the whole photo, centred, full height
    $th = $H; $tw = (int) round($w * $th / $h);
    if ($tw > $W - 80) { $tw = $W - 80; $th = (int) round($h * $tw / $w); }
    imagecopyresampled($bg, $im, (int) (($W - $tw) / 2), (int) (($H - $th) / 2), 0, 0, $tw, $th, $w, $h);

    $tmp = $cache . '.' . bin2hex(random_bytes(4)) . '.tmp';
    imagejpeg($bg, $tmp, 82);
    @rename($tmp, $cache);
    imagedestroy($im); imagedestroy($small); imagedestroy($bg);
}
header('Content-Type: image/jpeg');
header('Cache-Control: public, max-age=2592000');
header('Content-Length: ' . filesize($cache));
readfile($cache);
