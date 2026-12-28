<?php
declare(strict_types=1);
/** /sitemap.xml and /robots.txt (routed here by the root .htaccess). Built from the database so new products appear automatically. */
require __DIR__ . '/lib/bootstrap.php';

$a = rtrim((string) env('APP_URL', ''), '/');
$origin = strpos($a, 'https://') === 0 ? $a : 'https://' . preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));

if (($_GET['f'] ?? '') === 'robots') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /api/\nDisallow: /bag\nDisallow: /checkout\nDisallow: /orders\nDisallow: /order-success\nDisallow: /account\nDisallow: /login\nDisallow: /wishlist\nDisallow: /search\n\nSitemap: $origin/sitemap.xml\n";
    exit;
}

$x = fn($s) => htmlspecialchars((string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
$add = function (string $path, ?string $mod = null, string $freq = 'weekly', string $prio = '0.6') use (&$out, $origin, $x) {
    $out .= '<url><loc>' . $x($origin . $path) . '</loc>' . ($mod ? '<lastmod>' . gmdate('Y-m-d', (int) strtotime($mod)) . '</lastmod>' : '') . "<changefreq>$freq</changefreq><priority>$prio</priority></url>\n";
};
$add('/', null, 'daily', '1.0');
foreach (rows('SELECT slug FROM categories WHERE is_active = 1 ORDER BY sort_order, id') as $c) $add('/shop/' . $c['slug'], null, 'daily', '0.8');
foreach (rows('SELECT slug, updated_at FROM products WHERE is_active = 1 ORDER BY id DESC LIMIT 5000') as $p) $add('/p/' . $p['slug'], $p['updated_at'], 'weekly', '0.7');
foreach (['contact', 'shipping', 'returns', 'privacy', 'terms'] as $pg) $add('/page/' . $pg, null, 'yearly', '0.3');
$out .= '</urlset>';
header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
echo $out;
