<?php
declare(strict_types=1);

date_default_timezone_set('UTC'); // DB and API are UTC; the frontend formats in IST.
mb_internal_encoding('UTF-8');

/* ---------------- env ---------------- */
function env(string $key, $default = null) {
    static $vars = null;
    if ($vars === null) {
        $vars = [];
        // Prefer a file ABOVE public_html (never web-accessible); fall back to api/.env
        $candidates = [dirname(__DIR__, 3) . '/asma.env', dirname(__DIR__) . '/.env'];
        foreach ($candidates as $f) {
            if (!is_file($f)) continue;
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                [$k, $v] = explode('=', $line, 2);
                $vars[trim($k)] = trim(trim($v), "\"'");
            }
            break;
        }
    }
    return $vars[$key] ?? $default;
}

/* ---------------- errors / responses ---------------- */
class ApiError extends Exception {
    public int $status;
    public array $extra;
    public function __construct(string $message, int $status = 400, array $extra = []) {
        parent::__construct($message);
        $this->status = $status;
        $this->extra = $extra;
    }
}

function json_out($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail(string $message, int $status = 400, array $extra = []): void {
    throw new ApiError($message, $status, $extra);
}

set_exception_handler(function (Throwable $e) {
    if ($e instanceof ApiError) {
        json_out(['error' => $e->getMessage()] + $e->extra, $e->status);
    }
    error_log('[asma] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $debug = env('APP_DEBUG', '0') === '1';
    json_out(['error' => $debug ? $e->getMessage() : 'Something went wrong. Please try again.'], 500);
});
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return false;
    throw new ErrorException($str, 0, $no, $file, $line);
});
ini_set('display_errors', '0');
@header_remove('X-Powered-By');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(self)');
header('Cross-Origin-Opener-Policy: same-origin-allow-popups');
require __DIR__ . '/crypto.php';

/* ---------------- db ---------------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = 'mysql:host=' . env('DB_HOST', 'localhost') . ';dbname=' . env('DB_NAME') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
function row(string $sql, array $params = []): ?array {
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}
function rows(string $sql, array $params = []): array { return q($sql, $params)->fetchAll(); }
function val(string $sql, array $params = []) { $r = q($sql, $params)->fetchColumn(); return $r === false ? null : $r; }
function insert_id(): int { return (int) db()->lastInsertId(); }

/** Run $fn inside a transaction; retries once on deadlock. */
function tx(callable $fn) {
    static $depth = 0;
    if ($depth > 0) return $fn(); // already inside a transaction: join it (outer call commits / rolls back)
    for ($attempt = 0; ; $attempt++) {
        $pdo = db();
        $pdo->beginTransaction();
        $depth++;
        try {
            $res = $fn();
            $depth--;
            $pdo->commit();
            return $res;
        } catch (Throwable $e) {
            $depth = 0;
            if ($pdo->inTransaction()) $pdo->rollBack();
            $deadlock = $e instanceof PDOException && in_array((string) ($e->errorInfo[1] ?? ''), ['1213', '1205'], true);
            if ($deadlock && $attempt < 1) { usleep(150000); continue; }
            throw $e;
        }
    }
}

function now(): string { return gmdate('Y-m-d H:i:s'); }
function in_minutes(int $m): string { return gmdate('Y-m-d H:i:s', time() + $m * 60); }

function setting(string $key, $default = null) {
    static $cache = null;
    if ($cache === null) $cache = array_column(rows('SELECT k, v FROM settings'), 'v', 'k');
    return $cache[$key] ?? $default;
}

/* ---------------- request helpers ---------------- */
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; } // Hostinger sets REMOTE_ADDR to the real client IP

function body(): array {
    static $b = null;
    if ($b !== null) return $b;
    $raw = file_get_contents('php://input', false, null, 0, 1048577);
    if ($raw === false || $raw === '') return $b = [];
    if (strlen($raw) > 1048576) fail('Request too large', 413);
    $d = json_decode($raw, true);
    if (!is_array($d)) fail('Invalid JSON', 400);
    return $b = $d;
}

function str_field(array $src, string $k, int $max = 255, bool $required = true): ?string {
    $v = $src[$k] ?? null;
    if ($v === null || $v === '') { if ($required) fail("Missing field: $k", 422); return null; }
    if (!is_scalar($v)) fail("Invalid field: $k", 422);
    $v = trim((string) $v);
    if ($required && $v === '') fail("Missing field: $k", 422);
    if (mb_strlen($v) > $max) fail("Field too long: $k", 422);
    return $v;
}
function int_field(array $src, string $k, int $min = 0, ?int $max = null, bool $required = true): ?int {
    $v = $src[$k] ?? null;
    if ($v === null || $v === '') { if ($required) fail("Missing field: $k", 422); return null; }
    if (!is_numeric($v) || (int) $v != $v) fail("Invalid number: $k", 422);
    $v = (int) $v;
    if ($v < $min || ($max !== null && $v > $max)) fail("Out of range: $k", 422);
    return $v;
}

function slugify(string $s): string {
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-'));
    return $s === '' ? 'item' : substr($s, 0, 120);
}

function normalize_phone(string $p): ?string {
    $d = preg_replace('/\D+/', '', $p);
    if (strlen($d) === 12 && strpos($d, '91') === 0) $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    return preg_match('/^[6-9]\d{9}$/', $d) ? $d : null;
}

/* ---------------- rate limiting ---------------- */
function rate_limit(string $key, int $max, int $windowSeconds): void {
    $key = substr($key, 0, 190);
    $r = tx(function () use ($key, $max, $windowSeconds) {
        $row = row('SELECT hits, window_start FROM rate_limits WHERE k = ? FOR UPDATE', [$key]);
        if (!$row || strtotime($row['window_start'] . ' UTC') + $windowSeconds < time()) {
            q('REPLACE INTO rate_limits (k, hits, window_start) VALUES (?, 1, ?)', [$key, now()]);
            return true;
        }
        if ($row['hits'] >= $max) return false;
        q('UPDATE rate_limits SET hits = hits + 1 WHERE k = ?', [$key]);
        return true;
    });
    if (!$r) fail('Too many attempts. Please wait a while and try again.', 429);
}

/* ---------------- sessions ---------------- */
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}
function cookie_name(string $kind): string { return $kind === 'admin' ? 'asma_a' : 'asma_u'; }

/** Guest checkout user: no login identity at all (see POST /auth/guest). */
function is_guest(array $u): bool { return empty($u['email']) && empty($u['phone']); }
/** users.guest_email arrives with migration 009; everything else works without it. */
function has_guest_email(): bool { static $h = null; return $h ??= (bool) row("SHOW COLUMNS FROM users LIKE 'guest_email'"); }
/** A guest who logs in keeps their orders: both identities are proven (guest by cookie, account by OTP). */
function merge_guest(int $guestId, int $userId): void {
    tx(function () use ($guestId, $userId) {
        $g = row('SELECT * FROM users WHERE id = ? FOR UPDATE', [$guestId]);
        if (!$g || !is_guest($g) || (int) $g['wallet_balance'] > 0) return; // store credit stays with the guest order
        q('UPDATE orders SET user_id = ? WHERE user_id = ?', [$userId, $guestId]);
        q('UPDATE addresses SET user_id = ?, is_default = 0 WHERE user_id = ?', [$userId, $guestId]);
        q('UPDATE returns SET user_id = ? WHERE user_id = ?', [$userId, $guestId]);
        foreach (['coupon_usages', 'wishlist', 'reviews'] as $t) q("UPDATE IGNORE $t SET user_id = ? WHERE user_id = ?", [$userId, $guestId]);
    });
}

function session_start_for(string $kind, int $subjectId, bool $merge = true): void {
    if ($kind === 'user' && $merge && ($cur = current_user()) && (int) $cur['id'] !== $subjectId && is_guest($cur)) merge_guest((int) $cur['id'], $subjectId);
    $token = bin2hex(random_bytes(32));
    $ttl = $kind === 'admin' ? 8 * 3600 : 30 * 86400;
    // a fresh token on every login (no fixation); drop expired ones and keep only the newest few per account
    q('DELETE FROM sessions WHERE expires_at < UTC_TIMESTAMP()');
    q('DELETE FROM sessions WHERE kind = ? AND subject_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM sessions WHERE kind = ? AND subject_id = ? ORDER BY id DESC LIMIT ' . ($kind === 'admin' ? 2 : 9) . ') keep)',
      [$kind, $subjectId, $kind, $subjectId]);
    q('INSERT INTO sessions (token_hash, kind, subject_id, ip, user_agent, expires_at) VALUES (?,?,?,?,?,?)', [
        hash('sha256', $token), $kind, $subjectId, client_ip(), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        gmdate('Y-m-d H:i:s', time() + $ttl),
    ]);
    setcookie(cookie_name($kind), $token, [
        'expires' => time() + $ttl, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax',
    ]);
}
function session_end_for(string $kind): void {
    $t = $_COOKIE[cookie_name($kind)] ?? '';
    if ($t !== '') q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $t)]);
    setcookie(cookie_name($kind), '', ['expires' => time() - 3600, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
}
function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $t = $_COOKIE['asma_u'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/', $t)) return $u = null;
    $u = row("SELECT u.* FROM sessions s JOIN users u ON u.id = s.subject_id
              WHERE s.token_hash = ? AND s.kind = 'user' AND s.expires_at > UTC_TIMESTAMP() AND u.is_blocked = 0", [hash('sha256', $t)]);
    return $u;
}
function current_admin(): ?array {
    static $a = false;
    if ($a !== false) return $a;
    $t = $_COOKIE['asma_a'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/', $t)) return $a = null;
    $a = row("SELECT a.id, a.name, a.email FROM sessions s JOIN admins a ON a.id = s.subject_id
              WHERE s.token_hash = ? AND s.kind = 'admin' AND s.expires_at > UTC_TIMESTAMP()", [hash('sha256', $t)]);
    return $a;
}
function require_user(): array { $u = current_user(); if (!$u) fail('Please login to continue', 401); return $u; }
function require_admin(): array { $a = current_admin(); if (!$a) fail('Admin login required', 401); return $a; }

/* ---------------- CSRF / origin protection for state-changing requests ---------------- */
function csrf_guard(): void {
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($m, ['GET', 'HEAD', 'OPTIONS'], true)) return;
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'asma') fail('Bad request', 403);
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && env('APP_DEBUG', '0') !== '1') { // origin pinning is skipped only in local dev (Vite proxy)
        $host = parse_url($origin, PHP_URL_HOST);
        if ($host !== ($_SERVER['HTTP_HOST'] ?? '') && $host . ':' . parse_url($origin, PHP_URL_PORT) !== ($_SERVER['HTTP_HOST'] ?? '')) fail('Bad origin', 403);
    }
}

/* ---------------- misc ---------------- */
function money(int $paise): string { return 'Rs. ' . number_format($paise / 100, 2); }
function uuid_v4_valid(string $s): bool { return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s); }

function http_json(string $method, string $url, array $opts = []): array {
    $ch = curl_init($url);
    $headers = $opts['headers'] ?? [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $opts['timeout'] ?? 25,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if (isset($opts['userpwd'])) curl_setopt($ch, CURLOPT_USERPWD, $opts['userpwd']);
    if (isset($opts['body'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($resp === false) return ['ok' => false, 'status' => 0, 'error' => $err, 'data' => null, 'raw' => ''];
    $data = json_decode($resp, true);
    return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'error' => null, 'data' => $data, 'raw' => $resp];
}
