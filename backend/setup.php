<?php
declare(strict_types=1);
/**
 * ONE-TIME admin creation. Visit https://YOURDOMAIN/api/setup.php?key=SETUP_KEY (value from your env file).
 * Works only while NO admin exists. DELETE THIS FILE after use.
 */
require __DIR__ . '/lib/bootstrap.php';
$key = (string) env('SETUP_KEY', '');
if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) { http_response_code(404); exit('Not found'); }
if (val('SELECT 1 FROM admins LIMIT 1')) { http_response_code(403); exit('An admin already exists. Delete setup.php.'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim((string) ($_POST['email'] ?? ''))); $pw = (string) ($_POST['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pw) < 12 || !preg_match('/[a-z]/', $pw) || !preg_match('/[A-Z]/', $pw) || !preg_match('/\d/', $pw)) exit('Valid email and a password of 12+ characters with an uppercase letter, a lowercase letter and a number required.');
    q('INSERT INTO admins (name, email, password_hash) VALUES (?,?,?)', [trim((string) ($_POST['name'] ?? 'Admin')), $email, password_hash($pw, PASSWORD_DEFAULT)]);
    exit('Admin created. Now DELETE api/setup.php from the server, then log in at /admin.');
}
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><meta name="viewport" content="width=device-width"><title>AASMA setup</title>
<form method="post" style="max-width:340px;margin:60px auto;font-family:sans-serif;display:grid;gap:10px">
  <h3>Create AASMA admin</h3>
  <input name="name" placeholder="Name" required>
  <input name="email" type="email" placeholder="Email" required>
  <input name="password" type="password" placeholder="Password (12+ chars)" minlength="12" required>
  <button>Create admin</button>
</form>
