<?php
declare(strict_types=1);
/**
 * Serves the React app's index.html with page-specific <head> tags filled in on the SERVER.
 * Why: WhatsApp, Facebook, Google and other crawlers do NOT run JavaScript, so without this every link would show the same
 * generic preview. Routed from the root .htaccess for: /  /p/{slug}  /shop/{slug}  /page/{slug}.
 */
require __DIR__ . '/lib/bootstrap.php';

function seo_origin(): string {
    $a = rtrim((string) env('APP_URL', ''), '/');
    if (strpos($a, 'https://') === 0) return $a;
    return 'https://' . preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
}
function seo_rs(int $paise): string { return '₹' . number_format($paise / 100, 0, '.', ','); }
function seo_clip(string $s, int $n): string {
    $s = trim(preg_replace('/\s+/', ' ', strip_tags($s)));
    return mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1), " ,.;:-") . '…' : $s;
}

$origin = seo_origin();
$path = rtrim((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'), '/') ?: '/';
$logo = $origin . '/img/logo/aasma-logo.png';
$freeMin = (int) setting('free_shipping_min', '79900');
$freeText = $freeMin > 0 ? 'Free delivery above ' . seo_rs($freeMin) : 'Free delivery on all orders';
$m = [
    'title' => 'AASMA - Elegance in every thread | Online Ethnic Wear Shopping',
    'desc' => 'Shop kurta sets, anarkalis and brocade collections online at AASMA. ' . $freeText . '.',
    'image' => $logo, 'img_w' => 0, 'img_h' => 0, 'type' => 'website', 'robots' => 'index,follow,max-image-preview:large',
    'url' => $origin . ($path === '/' ? '/' : $path), 'status' => 200, 'ld' => [], 'extra' => '',
];

if ($path === '/') {
    $m['ld'] = [
        ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'AASMA', 'url' => $origin, 'logo' => $logo],
        ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'AASMA', 'url' => $origin,
         'potentialAction' => ['@type' => 'SearchAction', 'target' => $origin . '/search?q={search_term_string}', 'query-input' => 'required name=search_term_string']],
    ];
} elseif (preg_match('#^/p/([A-Za-z0-9_\-]+)$#', $path, $mm)) {
    $p = row('SELECT p.*, c.name category_name, c.slug category_slug FROM products p JOIN categories c ON c.id = p.category_id WHERE p.slug = ? AND p.is_active = 1', [$mm[1]]);
    if (!$p) {
        $m['status'] = 404; $m['title'] = 'Product not found | AASMA'; $m['robots'] = 'noindex,nofollow'; $m['desc'] = 'This product is no longer available.';
    } else {
        $imgs = array_column(rows('SELECT url FROM product_images WHERE product_id = ? ORDER BY sort_order, id', [$p['id']]), 'url');
        $stock = (int) val('SELECT COALESCE(SUM(stock),0) FROM product_variants WHERE product_id = ?', [$p['id']]);
        $price = (int) $p['price']; $mrp = (int) $p['mrp'];
        $off = $mrp > $price ? (int) round(($mrp - $price) * 100 / $mrp) : 0;
        $m['title'] = $p['title'] . ' - ' . seo_rs($price) . ' | AASMA';
        $m['desc'] = seo_rs($price) . ($off ? " ({$off}% off)" : '') . ' · ' . seo_clip((string) ($p['description'] ?: $p['title'] . ' by ' . $p['brand']), 140) . ' · ' . $freeText . ' · Easy returns';
        $m['type'] = 'product';
        if ($imgs) { $m['image'] = $origin . '/api/share-image.php?s=' . rawurlencode($p['slug']) . '&v=' . strtotime((string) $p['updated_at']); $m['img_w'] = 1200; $m['img_h'] = 630; }
        $m['extra'] = '<meta property="product:price:amount" content="' . number_format($price / 100, 2, '.', '') . '"/><meta property="product:price:currency" content="INR"/>'
                    . '<meta property="product:availability" content="' . ($stock > 0 ? 'in stock' : 'out of stock') . '"/>';
        $ld = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $p['title'], 'image' => array_map(fn($u) => $origin . $u, $imgs),
            'description' => seo_clip((string) ($p['description'] ?: $p['title']), 500), 'sku' => (string) $p['id'], 'brand' => ['@type' => 'Brand', 'name' => $p['brand']],
            'offers' => ['@type' => 'Offer', 'url' => $origin . '/p/' . $p['slug'], 'priceCurrency' => 'INR', 'price' => number_format($price / 100, 2, '.', ''),
                'itemCondition' => 'https://schema.org/NewCondition', 'availability' => $stock > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock']];
        if (!empty($p['color'])) $ld['color'] = $p['color'];
        if ((int) $p['rating_count'] > 0) $ld['aggregateRating'] = ['@type' => 'AggregateRating', 'ratingValue' => (float) $p['rating_avg'], 'reviewCount' => (int) $p['rating_count']];
        $m['ld'] = [$ld, ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $origin . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $p['category_name'], 'item' => $origin . '/shop/' . $p['category_slug']],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $p['title'], 'item' => $origin . '/p/' . $p['slug']]]]];
    }
} elseif (preg_match('#^/shop/([A-Za-z0-9_\-]+)$#', $path, $mm)) {
    $c = row('SELECT * FROM categories WHERE slug = ? AND is_active = 1', [$mm[1]]);
    if (!$c) {
        $m['status'] = 404; $m['title'] = 'Page not found | AASMA'; $m['robots'] = 'noindex,nofollow';
    } else {
        $m['title'] = 'Buy ' . $c['name'] . ' Online | AASMA';
        $m['desc'] = 'Shop ' . $c['name'] . ' online at AASMA - latest designs, great prices and easy returns. ' . $freeText . '.';
        $top = row('SELECT p.slug, p.updated_at FROM products p JOIN categories cc ON cc.id = p.category_id WHERE p.is_active = 1 AND (cc.id = ? OR cc.parent_id = ?) AND EXISTS (SELECT 1 FROM product_images i WHERE i.product_id = p.id) ORDER BY p.is_featured DESC, p.created_at DESC LIMIT 1', [$c['id'], $c['id']]);
        if ($top) { $m['image'] = $origin . '/api/share-image.php?s=' . rawurlencode($top['slug']) . '&v=' . strtotime((string) $top['updated_at']); $m['img_w'] = 1200; $m['img_h'] = 630; }
        $m['ld'] = [['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $origin . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $c['name'], 'item' => $origin . '/shop/' . $c['slug']]]]];
    }
} elseif (preg_match('#^/page/([a-z]+)$#', $path, $mm)) {
    $pages = ['contact' => ['Contact Us', 'Get in touch with AASMA for order help, returns and product questions.'], 'shipping' => ['Shipping Policy', 'Delivery times, charges and tracking for AASMA orders.'],
        'returns' => ['Returns & Refunds', 'How to return an AASMA order and how refunds and wallet credit work.'], 'privacy' => ['Privacy Policy', 'How AASMA collects, uses and protects your personal information.'],
        'terms' => ['Terms of Use', 'The terms that apply when you shop at AASMA.']];
    if (isset($pages[$mm[1]])) { $m['title'] = $pages[$mm[1]][0] . ' | AASMA'; $m['desc'] = $pages[$mm[1]][1]; }
    else { $m['status'] = 404; $m['robots'] = 'noindex,nofollow'; $m['title'] = 'Page not found | AASMA'; }
}

$tpl = @file_get_contents(dirname(__DIR__) . '/index.html');
if ($tpl === false) { http_response_code(500); exit('index.html missing'); }
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

// drop the generic tags from the template, then add this page's own
$tpl = preg_replace('#<title>.*?</title>#is', '', $tpl);
$tpl = preg_replace('#<meta\s+(?:name|property)="(?:description|robots|og:[^"]*|twitter:[^"]*|product:[^"]*)"[^>]*>\s*#i', '', $tpl);
$tpl = preg_replace('#<link\s+rel="canonical"[^>]*>\s*#i', '', $tpl);

$tags = '<title>' . $e($m['title']) . '</title>'
    . '<meta name="description" content="' . $e($m['desc']) . '"/>'
    . '<meta name="robots" content="' . $e($m['robots']) . '"/>'
    . '<link rel="canonical" href="' . $e($m['url']) . '"/>'
    . '<meta property="og:site_name" content="AASMA"/><meta property="og:type" content="' . $e($m['type']) . '"/>'
    . '<meta property="og:title" content="' . $e($m['title']) . '"/><meta property="og:description" content="' . $e($m['desc']) . '"/>'
    . '<meta property="og:url" content="' . $e($m['url']) . '"/><meta property="og:image" content="' . $e($m['image']) . '"/>'
    . ($m['img_w'] ? '<meta property="og:image:width" content="' . $m['img_w'] . '"/><meta property="og:image:height" content="' . $m['img_h'] . '"/><meta property="og:image:type" content="image/jpeg"/>' : '')
    . '<meta name="twitter:card" content="summary_large_image"/><meta name="twitter:title" content="' . $e($m['title']) . '"/>'
    . '<meta name="twitter:description" content="' . $e($m['desc']) . '"/><meta name="twitter:image" content="' . $e($m['image']) . '"/>'
    . $m['extra'];
if ($m['ld']) $tags .= '<script type="application/ld+json" id="seo-jsonld">' . json_encode(count($m['ld']) === 1 ? $m['ld'][0] : $m['ld'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';

http_response_code($m['status']);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
echo preg_replace('#</head>#i', $tags . '</head>', $tpl, 1);
