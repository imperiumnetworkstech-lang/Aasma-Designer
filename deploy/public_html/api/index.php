<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/notify.php';
require __DIR__ . '/lib/pricing.php';
require __DIR__ . '/lib/razorpay.php';
require __DIR__ . '/lib/delhivery.php';
require __DIR__ . '/lib/wallet.php';
require __DIR__ . '/lib/orders.php';
require __DIR__ . '/lib/returns.php';
require __DIR__ . '/lib/upload.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');

$GLOBALS['ROUTES'] = [];
function route(string $method, string $pattern, callable $handler): void {
    $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
    $GLOBALS['ROUTES'][] = [$method, $regex, $handler];
}

require __DIR__ . '/routes_public.php';
require __DIR__ . '/routes_webhooks.php';
require __DIR__ . '/routes_admin.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = preg_replace('#^.*?/api#', '', $path, 1); // works whether installed at /api or elsewhere
$path = '/' . trim($path, '/');

// Webhooks are server-to-server (no cookies / custom headers); everything else is CSRF-guarded.
if (strpos($path, '/webhooks/') !== 0) csrf_guard();

foreach ($GLOBALS['ROUTES'] as [$m, $regex, $handler]) {
    if ($m === $method && preg_match($regex, $path, $mm)) {
        $args = array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY);
        $handler($args);
        exit;
    }
}
fail('Not found', 404);
