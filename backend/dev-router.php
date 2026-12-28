<?php
// Local dev only:  php -S localhost:8000 dev-router.php   (never deploy this file)
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/api/(setup|cron)\.php$#', $path)) { require __DIR__ . '/' . basename($path); return true; }
if (strpos($path, '/api') === 0) { require __DIR__ . '/index.php'; return true; }
return false;
