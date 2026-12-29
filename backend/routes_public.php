<?php
declare(strict_types=1);

/* ======================= AUTH (OTP) ======================= */

function parse_identifier(string $raw): array {
    $raw = trim($raw);
    if (filter_var($raw, FILTER_VALIDATE_EMAIL)) return ['email', strtolower($raw)];
    $p = normalize_phone($raw);
    if ($p) return ['phone', $p];
    fail('Enter a valid email or 10-digit mobile number', 422);
}
/** Mobile OTP is only offered when an SMS provider is configured (or in local debug mode). */
function sms_enabled(): bool { return (env('MSG91_AUTH_KEY') && env('MSG91_OTP_TEMPLATE_ID')) || env('APP_DEBUG_OTP', '0') === '1'; }
function require_channel(string $channel): void { if ($channel === 'phone' && !sms_enabled()) fail('Mobile login is not available yet. Please continue with your email address.', 422); }
/**
 * One mobile number may belong to several accounts (each with its own email), so a mobile login needs the email to pick one.
 * Email left empty: fine when only one account uses the number, or for the one account on it that has no email.
 */
function phone_account(string $phone, string $email): ?array {
    $all = rows('SELECT * FROM users WHERE phone = ? ORDER BY id', [$phone]);
    if ($email !== '') { foreach ($all as $u) if (strtolower((string) $u['email']) === $email) return $u; return null; }
    if (count($all) <= 1) return $all[0] ?? null;
    foreach ($all as $u) if (!$u['email']) return $u;
    fail('More than one account uses this mobile number. Please enter the email of the account you want to open.', 409, ['need_email' => true]);
}
function email_input(array $b): string {
    $e = strtolower(trim((string) (str_field($b, 'email', 190, false) ?? '')));
    if ($e !== '' && !filter_var($e, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address', 422);
    return $e;
}
/** Account rules for mobile login / sign up. Returns the account to open (null = create a new one). */
function mobile_auth_rules(string $phone, string $email, string $mode): ?array {
    if ($mode === 'signup') {
        if ($email !== '' && val('SELECT 1 FROM users WHERE email = ?', [$email])) fail('An account with this email already exists. Please login instead.', 409);
        if ($email === '' && val('SELECT 1 FROM users WHERE phone = ?', [$phone])) fail('An account with this mobile number already exists. Please login instead, or add a different email to create another account.', 409);
        return null;
    }
    $u = phone_account($phone, $email);
    if (!$u) fail($email !== '' ? 'No account found with this mobile number and email. Check both, or sign up first.' : 'No account found with this mobile number. Please sign up first.', 404);
    if ($u['is_blocked']) fail('This account has been suspended. Contact support.', 403);
    return $u;
}
/** An account without an email is identified by its number alone, so it cannot share it. */
function phone_taken(string $phone, array $u): bool { return !$u['email'] && val('SELECT 1 FROM users WHERE phone = ? AND id <> ?', [$phone, $u['id']]); }
/** Until migration 010 has run the database still refuses a shared number: say so clearly instead of "Something went wrong". */
function unique_guard(callable $fn) {
    try { return $fn(); } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) fail('This mobile number or email is already used by another account', 409);
        throw $e;
    }
}
function otp_hash(string $id, string $code): string { return hash_hmac('sha256', $id . '|' . $code, (string) env('APP_SECRET', 'change-me')); }

route('POST', '/auth/otp/send', function () {
    $b0 = body();
    [$channel, $id] = parse_identifier(str_field($b0, 'identifier', 190));
    require_channel($channel);
    $mode = $b0['mode'] ?? null;
    if ($channel === 'email' && in_array($mode, ['login', 'signup'], true)) {
        $exists = (bool) val('SELECT 1 FROM users WHERE email = ?', [$id]);
        if ($mode === 'login' && !$exists) fail('No account found with this email. Please sign up first.', 404);
        if ($mode === 'signup' && $exists) fail('An account with this email already exists. Please login instead.', 409);
    }
    rate_limit('otp_ip:' . client_ip(), 20, 3600);
    rate_limit('otp_id:' . $id, 5, 3600);
    $last = val('SELECT created_at FROM otps WHERE identifier = ? ORDER BY id DESC LIMIT 1', [$id]);
    if ($last && strtotime($last . ' UTC') > time() - 45) fail('Please wait a few seconds before requesting another OTP', 429);

    $code = (string) random_int(100000, 999999);
    q('UPDATE otps SET used = 1 WHERE identifier = ? AND used = 0', [$id]); // invalidate older codes
    q('INSERT INTO otps (identifier, channel, code_hash, expires_at) VALUES (?,?,?,?)', [$id, $channel, otp_hash($id, $code), in_minutes(10)]);

    $sent = $channel === 'email' ? send_otp_mail($id, $code) : send_sms_otp($id, $code);
    $out = ['sent' => true, 'channel' => $channel];
    if (env('APP_DEBUG_OTP', '0') === '1') $out['dev_otp'] = $code; // NEVER enable in production
    elseif (!$sent) fail('We could not send the OTP right now. Please try again.', 502);
    json_out($out);
});

route('POST', '/auth/otp/verify', function () {
    [$channel, $id] = parse_identifier(str_field(body(), 'identifier', 190));
    $code = str_field(body(), 'code', 6);
    $mode = body()['mode'] ?? null;
    rate_limit('otpv_ip:' . client_ip(), 30, 3600);
    rate_limit('otpv_id:' . $id, 15, 3600);
    if (!preg_match('/^\d{6}$/', $code)) fail('Enter the 6-digit OTP', 422);
    $newName = null; $newPhone = null;
    if ($mode === 'signup') { // validate profile fields BEFORE the OTP is consumed
        $newName = str_field(body(), 'name', 120);
        $newPhone = normalize_phone(str_field(body(), 'phone', 20));
        if (!$newPhone) fail('Enter a valid 10-digit mobile number', 422);
    }

    $loginEmail = $channel === 'phone' ? email_input(body()) : '';
    $user = unique_guard(fn() => tx(function () use ($id, $channel, $code, $mode, $newName, $newPhone, $loginEmail) {
        $o = row('SELECT * FROM otps WHERE identifier = ? AND used = 0 AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1 FOR UPDATE', [$id]);
        if (!$o) fail('OTP expired. Please request a new one.', 400);
        if ((int) $o['attempts'] >= 5) { q('UPDATE otps SET used = 1 WHERE id = ?', [$o['id']]); fail('Too many wrong attempts. Request a new OTP.', 429); }
        if (!hash_equals($o['code_hash'], otp_hash($id, $code))) {
            q('UPDATE otps SET attempts = attempts + 1 WHERE id = ?', [$o['id']]);
            fail('Incorrect OTP', 400);
        }
        q('UPDATE otps SET used = 1 WHERE id = ?', [$o['id']]);
        $col = $channel; $verCol = $channel . '_verified_at';
        $u = $col === 'phone' ? phone_account($id, $loginEmail) : row('SELECT * FROM users WHERE email = ? FOR UPDATE', [$id]);
        if (!$u) {
            if ($mode === 'login') fail('No account found with this email. Please sign up first.', 404);
            if ($col === 'phone') q("INSERT INTO users (name, phone, $verCol, last_login_at) VALUES (?,?,?,?)", [$newName, $id, now(), now()]);
            else q("INSERT INTO users (name, phone, $col, $verCol, last_login_at) VALUES (?,?,?,?,?)", [$newName, $newPhone, $id, now(), now()]);
            $u = row('SELECT * FROM users WHERE id = ?', [insert_id()]);
        } else {
            if ($u['is_blocked']) fail('This account has been suspended. Contact support.', 403);
            q("UPDATE users SET $verCol = COALESCE($verCol, ?), last_login_at = ? WHERE id = ?", [now(), now(), $u['id']]);
        }
        return $u;
    }));
    session_start_for('user', (int) $user['id']);
    json_out(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$user['id']]))]);
});

function public_user(array $u): array {
    return ['id' => (int) $u['id'], 'is_guest' => is_guest($u), 'contact_email' => $u['email'] ?: ($u['guest_email'] ?? null), 'name' => $u['name'], 'email' => $u['email'], 'phone' => $u['phone'], 'gender' => $u['gender'],
            'email_verified' => (bool) $u['email_verified_at'], 'phone_verified' => (bool) $u['phone_verified_at'],
            'loyalty_points' => (int) ($u['loyalty_points'] ?? 0), 'wallet_balance' => (int) ($u['wallet_balance'] ?? 0)];
}

route('GET', '/auth/me', function () {
    $u = current_user();
    json_out(['user' => $u ? public_user($u) : null]);
});
route('POST', '/auth/logout', function () { session_end_for('user'); json_out(['ok' => true]); });

route('PUT', '/auth/profile', function () {
    $u = require_user(); $b = body();
    $name = str_field($b, 'name', 120);
    $gender = $b['gender'] ?? null; if (!in_array($gender, ['female', 'male', 'other', null], true)) fail('Invalid gender', 422);
    q('UPDATE users SET name = ?, gender = ? WHERE id = ?', [$name, $gender, $u['id']]);
    $rawPhone = trim((string) ($b['phone'] ?? ''));
    if ($rawPhone !== '' && is_guest($u)) fail('Please sign up to save your mobile number', 422); // a guest must verify by OTP before owning a number
    if ($rawPhone !== '' && $rawPhone !== (string) $u['phone']) {
        $ph = normalize_phone($rawPhone);
        if (!$ph) fail('Enter a valid 10-digit mobile number', 422);
        if (phone_taken($ph, $u)) fail('This mobile number is already used by another account', 409);
        unique_guard(fn() => q('UPDATE users SET phone = ?, phone_verified_at = NULL WHERE id = ?', [$ph, $u['id']]));
    }
    json_out(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$u['id']]))]);
});

/* ---------- Guest checkout ----------
 * A guest is a users row with NO email and NO phone, owned only by this browser's session cookie.
 * It is never matched to an existing account by phone number, because the number is not verified. */
route('POST', '/auth/guest', function () {
    if (current_user()) fail('You are already signed in', 409);
    rate_limit('guest_ip:' . client_ip(), 10, 3600);
    [$n, $ph, $pin, $l1, $l2, $city, $st, $type] = address_input();
    $email = strtolower(trim((string) (str_field(body(), 'email', 190, false) ?? '')));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address or leave it empty', 422);
    [$uid, $aid] = tx(function () use ($n, $ph, $pin, $l1, $l2, $city, $st, $type, $email) {
        q('INSERT INTO users (name, last_login_at) VALUES (?,?)', [$n, now()]);
        $uid = insert_id();
        if ($email !== '' && has_guest_email()) q('UPDATE users SET guest_email = ? WHERE id = ?', [$email, $uid]);
        q('INSERT INTO addresses (user_id, name, phone, pincode, line1, line2, city, state, type, is_default) VALUES (?,?,?,?,?,?,?,?,?,1)', [$uid, $n, $ph, $pin, $l1, $l2, $city, $st, $type]);
        return [$uid, insert_id()];
    });
    session_start_for('user', $uid);
    json_out(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$uid])), 'address_id' => $aid], 201);
});

/** Find a guest order again on another phone/browser: needs the order number AND the delivery mobile number. */
route('POST', '/orders/track', function () {
    rate_limit('track_ip:' . client_ip(), 10, 900);
    $no = strtoupper(str_field(body(), 'order_no', 24)); $ph = normalize_phone(str_field(body(), 'phone', 20));
    if (!$ph) fail('Enter a valid 10-digit mobile number', 422);
    rate_limit('track_no:' . $no, 10, 3600);
    $o = row('SELECT o.user_id, o.ship_phone, u.email, u.phone FROM orders o JOIN users u ON u.id = o.user_id WHERE o.order_no = ? AND u.is_blocked = 0', [$no]);
    if (!$o || $o['ship_phone'] !== $ph) fail('No order found with that order number and mobile number', 404);
    $me = current_user();
    if ($me && (int) $me['id'] === (int) $o['user_id']) json_out(['user' => public_user($me), 'order_no' => $no]);
    if (!is_guest($o)) fail('This order belongs to an AASMA account. Please login to see it.', 403);
    if ($me && !is_guest($me)) fail('Please logout first, then track this guest order.', 409);
    session_start_for('user', (int) $o['user_id'], false);
    json_out(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$o['user_id']])), 'order_no' => $no]);
});

/* ---------- public store settings (nothing secret) ---------- */
route('GET', '/store/config', function () {
    $wa = normalize_phone((string) (setting('whatsapp_number', '') ?: setting('support_phone', '')));
    $px = (string) setting('meta_pixel_id', ''); $ga = (string) setting('ga4_id', '');
    json_out(['free_shipping_min' => (int) setting('free_shipping_min', '79900'), 'shipping_fee' => (int) setting('shipping_fee', '9900'), 'cod' => cod_info(),
        'promo_text' => trim((string) setting('promo_text', '')), 'whatsapp' => $wa ? '91' . $wa : null, 'meta_pixel_id' => preg_match('/^\d{5,20}$/', $px) ? $px : null, 'ga4_id' => preg_match('/^G-[A-Z0-9]{4,20}$/', $ga) ? $ga : null]);
});

/* ---------- Google sign-in (Google Identity Services ID token) ---------- */
function msg91_widget_enabled(): bool { return (bool) (env('MSG91_AUTH_KEY') && env('MSG91_WIDGET_ID') && env('MSG91_WIDGET_TOKEN')); }
route('GET', '/auth/config', function () {
    json_out(['google_client_id' => env('GOOGLE_CLIENT_ID') ?: null,
        'msg91' => msg91_widget_enabled() ? ['widgetId' => env('MSG91_WIDGET_ID'), 'tokenAuth' => env('MSG91_WIDGET_TOKEN')] : null]); // the secret auth key never leaves the server
});

/** Look for the verified mobile number inside MSG91's reply (or inside the signed token itself). */
function msg91_find_mobile($data): ?string {
    if (!is_array($data)) return null;
    foreach ($data as $k => $v) {
        if (is_array($v)) { $r = msg91_find_mobile($v); if ($r) return $r; continue; }
        if (is_scalar($v) && in_array(strtolower((string) $k), ['mobile', 'mobilenumber', 'mobile_number', 'identifier', 'phone', 'contact', 'number'], true)) {
            $d = normalize_phone((string) $v); if ($d) return $d;
        }
    }
    return null;
}
function msg91_jwt_payload(string $jwt): array {
    $p = explode('.', $jwt); if (count($p) !== 3) return [];
    $j = json_decode((string) base64_decode(strtr($p[1], '-_', '+/')), true);
    return is_array($j) ? $j : [];
}

/** Asked before the SMS goes out, so a missing or wrong email is caught without wasting an OTP. */
route('POST', '/auth/mobile/check', function () {
    $b = body();
    rate_limit('mcheck_ip:' . client_ip(), 40, 3600);
    $phone = normalize_phone(str_field($b, 'phone', 20));
    if (!$phone) fail('Enter a valid 10-digit mobile number', 422);
    rate_limit('mcheck_ph:' . $phone, 15, 3600);
    mobile_auth_rules($phone, email_input($b), ($b['mode'] ?? 'login') === 'signup' ? 'signup' : 'login');
    json_out(['ok' => true]);
});

/**
 * Mobile OTP through the MSG91 widget. The browser talks to MSG91 to send/verify the code and receives a signed access token;
 * HERE we re-verify that token with our secret auth key (never trust the browser), check it was issued for the mobile number being
 * logged into, make sure it can only be used once, and only then start the session.
 */
route('POST', '/auth/msg91', function () {
    if (!msg91_widget_enabled()) fail('Mobile login is not available yet. Please continue with your email address.', 422);
    $b = body();
    rate_limit('msg91_ip:' . client_ip(), 30, 3600);
    $token = str_field($b, 'access_token', 4000);
    $phone = normalize_phone(str_field($b, 'phone', 20));
    if (!$phone) fail('Enter a valid 10-digit mobile number', 422);
    $mode = ($b['mode'] ?? 'login') === 'signup' ? 'signup' : 'login';
    $name = $mode === 'signup' ? str_field($b, 'name', 120) : null;
    $email = email_input($b);
    // account rules first, so a wrong tab does not burn the customer's OTP
    mobile_auth_rules($phone, $email, $mode);

    $r = http_json('POST', 'https://control.msg91.com/api/v5/widget/verifyAccessToken', [
        'headers' => ['Content-Type: application/json', 'Accept: application/json'],
        'body' => json_encode(['authkey' => env('MSG91_AUTH_KEY'), 'access-token' => $token]), 'timeout' => 15,
    ]);
    $d = is_array($r['data']) ? $r['data'] : [];
    if (!$r['ok'] || strtolower((string) ($d['type'] ?? '')) !== 'success') {
        error_log('[asma] MSG91 token check failed: HTTP ' . $r['status'] . ' ' . substr((string) $r['raw'], 0, 300));
        $why = is_scalar($d['message'] ?? null) ? (string) $d['message'] : (is_scalar($d['error'] ?? null) ? (string) $d['error'] : '');
        $why = mb_substr((string) preg_replace('/[^\w .,:\-\/]/u', '', $why), 0, 80); // MSG91's own reason (e.g. AuthenticationFailure), so a wrong key is easy to spot
        fail('Could not verify the OTP' . ($why !== '' ? ' (MSG91: ' . $why . ')' : ' (HTTP ' . $r['status'] . ')') . '. Please try again.', 400);
    }
    $verified = msg91_find_mobile($d) ?? msg91_find_mobile(msg91_jwt_payload($token));
    // MSG91's verifyAccessToken puts the verified number in `message` (e.g. "919359867249")
    if (!$verified && isset($d['message']) && is_scalar($d['message']) && preg_match('/^\+?\d{10,15}$/', trim((string) $d['message']))) $verified = normalize_phone((string) $d['message']);
    if (!$verified) {
        error_log('[asma] MSG91 reply does not say which number was verified. Reply keys: ' . implode(',', array_keys($d)));
        $diag = 'reply keys: ' . (implode(',', array_keys($d)) ?: 'none') . '; msg: ' . mb_substr((string) preg_replace('/[^\w .,:\-]/u', '', is_scalar($d['message'] ?? null) ? (string) $d['message'] : ''), 0, 60)
            . '; token jwt keys: ' . (implode(',', array_keys(msg91_jwt_payload($token))) ?: 'not a jwt'); // TEMPORARY diagnostic, contains no secrets
        fail('We could not confirm which mobile number was verified (' . $diag . '). Please use email login or contact support.', 502);
    }
    if ($verified !== $phone) fail('This OTP was verified for a different mobile number', 400);
    if (q('INSERT IGNORE INTO webhook_events (source, event_id) VALUES (?,?)', ['msg91', hash('sha256', $token)])->rowCount() === 0) fail('This OTP was already used. Please request a new one.', 400);

    $user = unique_guard(fn() => tx(function () use ($phone, $mode, $name, $email) {
        $u = mobile_auth_rules($phone, $email, $mode);
        if (!$u) {
            q('INSERT INTO users (name, phone, email, phone_verified_at, last_login_at) VALUES (?,?,?,?,?)', [$name, $phone, $email ?: null, now(), now()]);
            return row('SELECT * FROM users WHERE id = ?', [insert_id()]);
        }
        q('UPDATE users SET phone_verified_at = COALESCE(phone_verified_at, ?), last_login_at = ? WHERE id = ?', [now(), now(), $u['id']]);
        return $u;
    }));
    session_start_for('user', (int) $user['id']);
    json_out(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$user['id']]))]);
});

route('POST', '/auth/google', function () {
    $cid = (string) env('GOOGLE_CLIENT_ID', '');
    if ($cid === '') fail('Google sign-in is not enabled', 404);
    rate_limit('google_ip:' . client_ip(), 30, 3600);
    $cred = str_field(body(), 'credential', 4096);
    if (!preg_match('/^[A-Za-z0-9_\-\.]+$/', $cred)) fail('Invalid Google token', 400);
    $r = http_json('GET', 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($cred), ['timeout' => 10]);
    $t = $r['data'] ?? null;
    // Google verifies signature + expiry; we also check audience, issuer and verified email.
    if (!$r['ok'] || !is_array($t) || ($t['aud'] ?? '') !== $cid
        || !in_array($t['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
        || ($t['email_verified'] ?? '') !== 'true' || empty($t['email']) || (int) ($t['exp'] ?? 0) < time())
        fail('Google sign-in failed. Please try again.', 401);
    $email = strtolower((string) $t['email']);
    $gname = mb_substr((string) ($t['name'] ?? ''), 0, 120) ?: null;
    $user = tx(function () use ($email, $gname) {
        $u = row('SELECT * FROM users WHERE email = ? FOR UPDATE', [$email]);
        if (!$u) {
            q('INSERT INTO users (name, email, email_verified_at, last_login_at) VALUES (?,?,?,?)', [$gname, $email, now(), now()]);
            return row('SELECT * FROM users WHERE id = ?', [insert_id()]);
        }
        if ($u['is_blocked']) fail('This account has been suspended. Contact support.', 403);
        q('UPDATE users SET email_verified_at = COALESCE(email_verified_at, ?), last_login_at = ?, name = COALESCE(name, ?) WHERE id = ?', [now(), now(), $gname, $u['id']]);
        return $u;
    });
    session_start_for('user', (int) $user['id']);
    json_out(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$user['id']]))]);
});

/* ---------- loyalty points (granted by admin) ---------- */
route('GET', '/loyalty', function () {
    $u = require_user();
    json_out(['balance' => (int) val('SELECT loyalty_points FROM users WHERE id = ?', [$u['id']]),
        'history' => rows('SELECT points, reason, created_at FROM loyalty_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$u['id']])]);
});

/* ---------- AASMA wallet (store credit from returns; spendable at checkout) ---------- */
route('GET', '/wallet', function () {
    $u = require_user();
    json_out(['balance' => wallet_balance((int) $u['id']),
        'history' => rows('SELECT amount, balance_after, kind, reason, created_at FROM wallet_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$u['id']])]);
});

/* Add + verify the OTHER contact (phone if signed up with email and vice versa). */
route('POST', '/auth/link/send', function () {
    $u = require_user();
    [$channel, $id] = parse_identifier(str_field(body(), 'identifier', 190));
    require_channel($channel);
    if ($channel === 'phone' ? phone_taken($id, $u) : val('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$id, $u['id']])) fail('This ' . $channel . ' is already linked to another account', 409);
    rate_limit('link_u:' . $u['id'], 5, 3600);
    $code = (string) random_int(100000, 999999);
    q('UPDATE otps SET used = 1 WHERE identifier = ? AND used = 0', [$id]);
    q('INSERT INTO otps (identifier, channel, code_hash, expires_at) VALUES (?,?,?,?)', [$id, $channel, otp_hash($id, $code), in_minutes(10)]);
    $sent = $channel === 'email' ? send_otp_mail($id, $code) : send_sms_otp($id, $code);
    $out = ['sent' => true];
    if (env('APP_DEBUG_OTP', '0') === '1') $out['dev_otp'] = $code; elseif (!$sent) fail('Could not send OTP', 502);
    json_out($out);
});
route('POST', '/auth/link/verify', function () {
    $u = require_user();
    [$channel, $id] = parse_identifier(str_field(body(), 'identifier', 190));
    $code = str_field(body(), 'code', 6);
    tx(function () use ($u, $channel, $id, $code) {
        $o = row('SELECT * FROM otps WHERE identifier = ? AND used = 0 AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1 FOR UPDATE', [$id]);
        if (!$o || (int) $o['attempts'] >= 5) fail('OTP expired. Please request a new one.', 400);
        if (!hash_equals($o['code_hash'], otp_hash($id, $code))) { q('UPDATE otps SET attempts = attempts + 1 WHERE id = ?', [$o['id']]); fail('Incorrect OTP', 400); }
        q('UPDATE otps SET used = 1 WHERE id = ?', [$o['id']]);
        if ($channel === 'phone' ? phone_taken($id, $u) : val('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$id, $u['id']])) fail('Already linked to another account', 409);
        q("UPDATE users SET $channel = ?, {$channel}_verified_at = ? WHERE id = ?", [$id, now(), $u['id']]);
    });
    json_out(['user' => public_user(row('SELECT * FROM users WHERE id = ?', [$u['id']]))]);
});

/* ======================= CATALOG ======================= */

function category_tree(): array {
    $all = rows('SELECT id, parent_id, name, slug, image FROM categories WHERE is_active = 1 ORDER BY sort_order, name');
    $byParent = [];
    foreach ($all as $c) $byParent[(int) ($c['parent_id'] ?? 0)][] = $c;
    $build = function ($pid) use (&$build, $byParent) {
        return array_map(fn($c) => ['id' => (int) $c['id'], 'name' => $c['name'], 'slug' => $c['slug'], 'image' => $c['image'], 'children' => $build((int) $c['id'])], $byParent[$pid] ?? []);
    };
    return $build(0);
}

function category_ids_with_children(int $id): array {
    $ids = [$id]; $frontier = [$id];
    while ($frontier) {
        $in = implode(',', array_fill(0, count($frontier), '?'));
        $kids = array_map('intval', array_column(rows("SELECT id FROM categories WHERE parent_id IN ($in)", $frontier), 'id'));
        $frontier = array_diff($kids, $ids); $ids = array_merge($ids, $frontier);
    }
    return $ids;
}

function product_card(array $p): array {
    $mrp = (int) $p['mrp']; $price = (int) $p['price'];
    return ['id' => (int) $p['id'], 'slug' => $p['slug'], 'title' => $p['title'], 'brand' => $p['brand'], 'color' => $p['color'],
        'mrp' => $mrp, 'price' => $price, 'discount_percent' => $mrp > $price ? (int) round(($mrp - $price) * 100 / $mrp) : 0,
        'rating' => (float) $p['rating_avg'], 'rating_count' => (int) $p['rating_count'],
        'images' => array_slice(array_filter(explode('|', (string) ($p['imgs'] ?? ''))), 0, 2),
        'sizes' => array_values(array_unique(array_filter(explode(',', (string) ($p['sizes'] ?? ''))))), 'in_stock' => (int) ($p['total_stock'] ?? 0) > 0];
}

const CARD_SELECT = "p.*, (SELECT GROUP_CONCAT(url ORDER BY sort_order, id SEPARATOR '|') FROM product_images WHERE product_id = p.id) imgs,
    (SELECT GROUP_CONCAT(size ORDER BY id SEPARATOR ',') FROM product_variants WHERE product_id = p.id AND stock > 0) sizes,
    (SELECT COALESCE(SUM(stock),0) FROM product_variants WHERE product_id = p.id) total_stock";

route('GET', '/home', function () {
    $banners = rows("SELECT id, title, image, link, position FROM banners WHERE is_active = 1 ORDER BY sort_order, id");
    $new = rows('SELECT ' . CARD_SELECT . ' FROM products p WHERE p.is_active = 1 ORDER BY p.created_at DESC LIMIT 12');
    $feat = rows('SELECT ' . CARD_SELECT . ' FROM products p WHERE p.is_active = 1 AND p.is_featured = 1 ORDER BY p.updated_at DESC LIMIT 12');
    $deals = rows('SELECT ' . CARD_SELECT . ' FROM products p WHERE p.is_active = 1 AND p.mrp > p.price ORDER BY (p.mrp - p.price) / p.mrp DESC LIMIT 12');
    $coupons = rows("SELECT code, title, min_order FROM coupons WHERE is_active = 1 AND (starts_at IS NULL OR starts_at <= UTC_TIMESTAMP()) AND (ends_at IS NULL OR ends_at >= UTC_TIMESTAMP()) ORDER BY id DESC LIMIT 6");
    json_out(['banners' => $banners, 'new' => array_map('product_card', $new), 'featured' => array_map('product_card', $feat), 'deals' => array_map('product_card', $deals),
              'categories' => category_tree(), 'coupons' => $coupons,
              'settings' => ['free_shipping_min' => (int) setting('free_shipping_min', '79900'), 'shipping_fee' => (int) setting('shipping_fee', '9900')]]);
});

route('GET', '/categories', fn() => json_out(['categories' => category_tree()]));

route('GET', '/products', function () {
    $g = $_GET; $where = ['p.is_active = 1']; $params = [];
    if (!empty($g['category'])) {
        $c = row('SELECT id, name, slug FROM categories WHERE slug = ? AND is_active = 1', [(string) $g['category']]);
        if (!$c) json_out(['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'facets' => ['sizes' => [], 'colors' => [], 'brands' => []], 'category' => null]);
        if ($c['slug'] === 'new-arrivals') { $g['sort'] = $g['sort'] ?? 'new'; } // virtual collection: every live product, newest first
        else { $ids = category_ids_with_children((int) $c['id']);
        $where[] = 'p.category_id IN (' . implode(',', $ids) . ')'; }
    }
    if (!empty($g['q'])) {
        $term = mb_substr(trim((string) $g['q']), 0, 60);
        $where[] = '(p.title LIKE ? OR p.brand LIKE ? OR p.color LIKE ? OR p.category_id IN (SELECT id FROM categories WHERE name LIKE ?))';
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%'; array_push($params, $like, $like, $like, $like);
    }
    if (!empty($g['min'])) { $where[] = 'p.price >= ?'; $params[] = (int) $g['min'] * 100; }
    if (!empty($g['max'])) { $where[] = 'p.price <= ?'; $params[] = (int) $g['max'] * 100; }
    foreach (['color' => 'p.color', 'brand' => 'p.brand'] as $key => $col) {
        if (!empty($g[$key])) { $vals = array_slice(array_filter(explode(',', (string) $g[$key])), 0, 10); $where[] = "$col IN (" . implode(',', array_fill(0, count($vals), '?')) . ')'; array_push($params, ...$vals); }
    }
    if (!empty($g['size'])) { $vals = array_slice(array_filter(explode(',', (string) $g['size'])), 0, 10);
        $where[] = 'EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.stock > 0 AND v.size IN (' . implode(',', array_fill(0, count($vals), '?')) . '))'; array_push($params, ...$vals); }
    if (!empty($g['discount'])) { $where[] = '(p.mrp - p.price) * 100 >= ? * p.mrp'; $params[] = (int) $g['discount']; }
    if (!empty($g['rating'])) { $where[] = 'p.rating_avg >= ?'; $params[] = (float) $g['rating']; }

    $sorts = ['new' => 'p.created_at DESC', 'price_asc' => 'p.price ASC', 'price_desc' => 'p.price DESC', 'discount' => '(p.mrp - p.price) / p.mrp DESC', 'rating' => 'p.rating_avg DESC, p.rating_count DESC', 'popular' => 'p.is_featured DESC, p.rating_count DESC'];
    $order = $sorts[$g['sort'] ?? 'popular'] ?? $sorts['popular'];
    $page = max(1, (int) ($g['page'] ?? 1)); $per = 24;
    $w = implode(' AND ', $where);
    $total = (int) val("SELECT COUNT(*) FROM products p WHERE $w", $params);
    $items = rows('SELECT ' . CARD_SELECT . " FROM products p WHERE $w ORDER BY $order, p.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params);

    $facets = [
        'colors' => array_column(rows("SELECT DISTINCT p.color FROM products p WHERE $w AND p.color IS NOT NULL ORDER BY p.color", $params), 'color'),
        'brands' => array_column(rows("SELECT DISTINCT p.brand FROM products p WHERE $w ORDER BY p.brand", $params), 'brand'),
        'sizes' => array_column(rows("SELECT DISTINCT v.size FROM product_variants v JOIN products p ON p.id = v.product_id WHERE $w AND v.stock > 0 ORDER BY FIELD(v.size,'XS','S','M','L','XL','XXL','3XL','4XL'), v.size", $params), 'size'),
    ];
    json_out(['items' => array_map('product_card', $items), 'total' => $total, 'page' => $page, 'pages' => (int) ceil($total / $per), 'facets' => $facets, 'category' => $c ?? null]);
});

/** Old rows left over from switching sleeve options on/off must not show up: keep only the group (plain sizes OR sleeve+size) that is actually in use. */
function live_variants(array $vs): array {
    $plain = array_values(array_filter($vs, fn($v) => ($v['sleeve'] ?? '') === ''));
    $sl = array_values(array_filter($vs, fn($v) => ($v['sleeve'] ?? '') !== ''));
    if (!$plain || !$sl) return $vs;
    $has = fn($g) => (bool) array_filter($g, fn($v) => (int) $v['stock'] > 0);
    if ($has($plain) && $has($sl)) return $vs;
    return ($has($sl) && !$has($plain)) ? $sl : $plain;
}

route('GET', '/products/{slug}', function ($a) {
    $p = row('SELECT p.*, c.name category_name, c.slug category_slug, c.size_chart cat_chart FROM products p JOIN categories c ON c.id = p.category_id WHERE p.slug = ? AND p.is_active = 1', [$a['slug']]);
    if (!$p) fail('Product not found', 404);
    $images = array_column(rows('SELECT url FROM product_images WHERE product_id = ? ORDER BY sort_order, id', [$p['id']]), 'url');
    $variants = rows("SELECT id, size, sleeve, stock FROM product_variants WHERE product_id = ? ORDER BY FIELD(size,'XS','S','M','L','XL','XXL','3XL','4XL'), FIELD(sleeve,'','Sleeveless','Short Sleeves','3/4 Sleeves','Full Sleeves'), id", [$p['id']]);
    $variants = live_variants($variants);
    $reviews = rows("SELECT r.rating, r.title, r.body, r.created_at, COALESCE(u.name, 'AASMA Customer') name FROM reviews r JOIN users u ON u.id = r.user_id WHERE r.product_id = ? AND r.status = 'approved' ORDER BY r.created_at DESC LIMIT 30", [$p['id']]);
    $dist = array_fill(1, 5, 0);
    foreach (rows("SELECT rating, COUNT(*) c FROM reviews WHERE product_id = ? AND status = 'approved' GROUP BY rating", [$p['id']]) as $d) $dist[(int) $d['rating']] = (int) $d['c'];
    $similar = rows('SELECT ' . CARD_SELECT . ' FROM products p WHERE p.is_active = 1 AND p.category_id = ? AND p.id <> ? ORDER BY p.is_featured DESC, p.created_at DESC LIMIT 12', [$p['category_id'], $p['id']]);
    $details = [];
    foreach (preg_split('/\r?\n/', (string) $p['details']) as $line) { if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $details[] = ['k' => trim($k), 'v' => trim($v)]; } }
    $colors = [];
    if (!empty($p['style_code'])) {
        foreach (rows("SELECT p2.slug, p2.color, p2.id, (SELECT url FROM product_images WHERE product_id = p2.id ORDER BY sort_order, id LIMIT 1) image,
                       (SELECT COALESCE(SUM(stock),0) FROM product_variants WHERE product_id = p2.id) stock
                       FROM products p2 WHERE p2.style_code = ? AND p2.is_active = 1 ORDER BY p2.id", [$p['style_code']]) as $c)
            $colors[] = ['slug' => $c['slug'], 'color' => $c['color'], 'image' => $c['image'], 'in_stock' => (int) $c['stock'] > 0, 'current' => (int) $c['id'] === (int) $p['id']];
    }
    $card = product_card($p + ['imgs' => implode('|', $images)]);
    $card['images'] = $images;
    $card['video'] = ($p['video'] ?? null) ?: null; // tolerant until migration 008 has been run
    json_out(['product' => $card + [
        'description' => $p['description'], 'details' => $details, 'category' => ['name' => $p['category_name'], 'slug' => $p['category_slug']],
        'size_chart' => $p['size_chart'] ?: ($p['cat_chart'] ?: '/img/size-chart/size-chart.png'), 'gst_percent' => (float) $p['gst_percent'],
        'variants' => array_map(fn($v) => ['id' => (int) $v['id'], 'size' => $v['size'], 'sleeve' => $v['sleeve'], 'stock' => (int) $v['stock']], $variants),
        'reviews' => $reviews, 'rating_distribution' => $dist, 'colors' => count($colors) > 1 ? $colors : [],
    ], 'similar' => array_map('product_card', $similar)]);
});

route('GET', '/pincode/{pin}', function ($a) {
    rate_limit('pin:' . client_ip(), 60, 600);
    json_out(dlv_check_pincode($a['pin']));
});

/* ======================= BAG PRICING (public) ======================= */
route('POST', '/cart/price', function () {
    $b = body(); $u = current_user();
    $items = is_array($b['items'] ?? null) ? $b['items'] : [];
    json_out(price_cart($items, isset($b['coupon']) ? (string) $b['coupon'] : null, $u ? (int) $u['id'] : null));
});

/* ======================= WISHLIST ======================= */
route('GET', '/wishlist', function () {
    $u = require_user();
    $items = rows('SELECT ' . CARD_SELECT . ' FROM wishlist w JOIN products p ON p.id = w.product_id WHERE w.user_id = ? AND p.is_active = 1 ORDER BY w.created_at DESC', [$u['id']]);
    json_out(['items' => array_map('product_card', $items)]);
});
route('GET', '/wishlist/ids', function () {
    $u = current_user();
    json_out(['ids' => $u ? array_map('intval', array_column(rows('SELECT product_id FROM wishlist WHERE user_id = ?', [$u['id']]), 'product_id')) : []]);
});
route('POST', '/wishlist/{id}', function ($a) {
    $u = require_user();
    if (!val('SELECT 1 FROM products WHERE id = ?', [(int) $a['id']])) fail('Not found', 404);
    q('INSERT IGNORE INTO wishlist (user_id, product_id) VALUES (?,?)', [$u['id'], (int) $a['id']]); json_out(['ok' => true]);
});
route('DELETE', '/wishlist/{id}', function ($a) {
    $u = require_user(); q('DELETE FROM wishlist WHERE user_id = ? AND product_id = ?', [$u['id'], (int) $a['id']]); json_out(['ok' => true]);
});

/* ======================= ADDRESSES ======================= */
function address_input(): array {
    $b = body();
    $phone = normalize_phone(str_field($b, 'phone', 20)); if (!$phone) fail('Enter a valid 10-digit mobile number', 422);
    $pin = str_field($b, 'pincode', 6); if (!preg_match('/^[1-9]\d{5}$/', $pin)) fail('Enter a valid 6-digit pincode', 422);
    $type = $b['type'] ?? 'home'; if (!in_array($type, ['home', 'work', 'other'], true)) $type = 'home';
    return [str_field($b, 'name', 120), $phone, $pin, str_field($b, 'line1', 255), str_field($b, 'line2', 255, false), str_field($b, 'city', 100), str_field($b, 'state', 100), $type, !empty($b['is_default']) ? 1 : 0];
}
route('GET', '/addresses', function () {
    $u = require_user();
    json_out(['items' => rows('SELECT id, name, phone, pincode, line1, line2, city, state, type, is_default FROM addresses WHERE user_id = ? AND is_deleted = 0 ORDER BY is_default DESC, id DESC', [$u['id']])]);
});
route('POST', '/addresses', function () {
    $u = require_user(); [$n, $ph, $pin, $l1, $l2, $city, $st, $type, $def] = address_input();
    if ((int) val('SELECT COUNT(*) FROM addresses WHERE user_id = ? AND is_deleted = 0', [$u['id']]) >= 10) fail('You can save up to 10 addresses', 422);
    if ($def || !val('SELECT 1 FROM addresses WHERE user_id = ? AND is_deleted = 0', [$u['id']])) { q('UPDATE addresses SET is_default = 0 WHERE user_id = ?', [$u['id']]); $def = 1; }
    q('INSERT INTO addresses (user_id, name, phone, pincode, line1, line2, city, state, type, is_default) VALUES (?,?,?,?,?,?,?,?,?,?)', [$u['id'], $n, $ph, $pin, $l1, $l2, $city, $st, $type, $def]);
    json_out(['id' => insert_id()], 201);
});
route('PUT', '/addresses/{id}', function ($a) {
    $u = require_user(); [$n, $ph, $pin, $l1, $l2, $city, $st, $type, $def] = address_input();
    if (!val('SELECT 1 FROM addresses WHERE id = ? AND user_id = ? AND is_deleted = 0', [$a['id'], $u['id']])) fail('Not found', 404);
    if ($def) q('UPDATE addresses SET is_default = 0 WHERE user_id = ?', [$u['id']]);
    q('UPDATE addresses SET name=?, phone=?, pincode=?, line1=?, line2=?, city=?, state=?, type=?, is_default=? WHERE id = ? AND user_id = ?', [$n, $ph, $pin, $l1, $l2, $city, $st, $type, $def, $a['id'], $u['id']]);
    json_out(['ok' => true]);
});
route('DELETE', '/addresses/{id}', function ($a) {
    $u = require_user(); q('UPDATE addresses SET is_deleted = 1, is_default = 0 WHERE id = ? AND user_id = ?', [$a['id'], $u['id']]); json_out(['ok' => true]); // soft delete: old orders keep their copy
});

/* ======================= CHECKOUT / ORDERS ======================= */
route('POST', '/checkout/create', function () {
    $u = require_user(); $b = body();
    rate_limit('checkout:' . $u['id'], 20, 600);
    $items = is_array($b['items'] ?? null) ? $b['items'] : [];
    json_out(create_checkout($u, $items, isset($b['coupon']) ? (string) $b['coupon'] : null, int_field($b, 'address_id', 1), str_field($b, 'idempotency_key', 36), (string) ($b['payment_method'] ?? 'online'), !empty($b['use_wallet'])));
});
route('POST', '/checkout/verify', function () {
    $u = require_user(); $b = body();
    rate_limit('verify:' . $u['id'], 30, 600);
    json_out(verify_checkout($u, str_field($b, 'order_no', 24), str_field($b, 'razorpay_order_id', 40), str_field($b, 'razorpay_payment_id', 40), str_field($b, 'razorpay_signature', 128)));
});

function order_summary(array $o): array {
    $items = rows('SELECT oi.id, oi.product_id, oi.title, oi.brand, oi.size, oi.color, oi.image, oi.mrp, oi.price, oi.qty, (SELECT slug FROM products WHERE id = oi.product_id) slug FROM order_items oi WHERE order_id = ?', [$o['id']]);
    return ['order_no' => $o['order_no'], 'status' => $o['status'], 'payment_status' => $o['payment_status'], 'subtotal' => (int) $o['subtotal'], 'discount' => (int) $o['discount'],
        'shipping_fee' => (int) $o['shipping_fee'], 'cod_fee' => (int) ($o['cod_fee'] ?? 0), 'wallet_used' => (int) ($o['wallet_used'] ?? 0), 'payment_method' => $o['payment_method'] ?? 'online', 'total' => (int) $o['total'], 'coupon_code' => $o['coupon_code'], 'placed_at' => $o['placed_at'], 'delivered_at' => $o['delivered_at'] ?? null, 'created_at' => $o['created_at'], 'items' => $items,
        'address' => ['name' => $o['ship_name'], 'phone' => $o['ship_phone'], 'pincode' => $o['ship_pincode'], 'line1' => $o['ship_line1'], 'line2' => $o['ship_line2'], 'city' => $o['ship_city'], 'state' => $o['ship_state']]];
}

route('GET', '/orders', function () {
    $u = require_user();
    $os = rows("SELECT * FROM orders WHERE user_id = ? AND (payment_status <> 'pending' OR status = 'pending_payment') AND NOT (status = 'cancelled' AND payment_status = 'failed') ORDER BY id DESC LIMIT 50", [$u['id']]);
    json_out(['items' => array_map('order_summary', $os)]);
});

/** Polled by the order page every few seconds => the "real-time" tracking experience. */
route('GET', '/orders/{no}', function ($a) {
    $u = require_user();
    $o = row('SELECT * FROM orders WHERE order_no = ? AND user_id = ?', [$a['no'], $u['id']]);
    if (!$o) fail('Order not found', 404);
    $sum = order_summary($o);
    $sum['events'] = rows('SELECT status, message, location, source, occurred_at FROM order_events WHERE order_id = ? ORDER BY occurred_at, id', [$o['id']]);
    $s = row('SELECT waybill, courier_status, status shipment_status FROM shipments WHERE order_id = ?', [$o['id']]);
    $sum['shipment'] = $s && $s['waybill'] ? ['waybill' => $s['waybill'], 'courier' => 'Delhivery', 'courier_status' => $s['courier_status'], 'track_url' => 'https://www.delhivery.com/track-v2/package/' . $s['waybill']] : null;
    $sum['can_cancel'] = in_array($o['payment_status'], ['paid', 'cod_pending'], true) && in_array($o['status'], ['confirmed', 'packed'], true);
    $sum['reviewable'] = $o['status'] === 'delivered';
    $sum['return_window'] = return_window($o);
    $sum['returnable_items'] = $sum['return_window']['open'] ? array_values(array_filter(returnable_items((int) $o['id']), fn($i) => $i['qty_left'] > 0)) : [];
    $sum['can_return'] = count($sum['returnable_items']) > 0;
    $sum['returns'] = array_map('return_view', rows('SELECT * FROM returns WHERE order_id = ? ORDER BY id DESC', [$o['id']]));
    $sum['updated_at'] = $o['updated_at'];
    $sum['reviewed_product_ids'] = array_map('intval', array_column(rows('SELECT product_id FROM reviews WHERE user_id = ?', [$u['id']]), 'product_id'));
    // light-weight conditional response so polling is cheap
    $etag = '"' . md5(json_encode($sum)) . '"';
    header('ETag: ' . $etag);
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
    json_out($sum);
});

route('POST', '/orders/{no}/cancel', function ($a) {
    $u = require_user();
    $o = row('SELECT id FROM orders WHERE order_no = ? AND user_id = ?', [$a['no'], $u['id']]);
    if (!$o) fail('Order not found', 404);
    cancel_paid_order((int) $o['id'], 'user', 'cancelled by customer');
    json_out(['ok' => true]);
});

/* ======================= RETURNS ======================= */
route('POST', '/orders/{no}/return', function ($a) {
    $u = require_user(); $b = body();
    rate_limit('return:' . $u['id'], 10, 3600);
    $items = is_array($b['items'] ?? null) ? $b['items'] : [];
    json_out(create_return($u, (string) $a['no'], $items, str_field($b, 'reason', 80), str_field($b, 'comment', 500, false), int_field($b, 'address_id', 1, null, false), (string) ($b['resolution'] ?? 'wallet'), isset($b['upi_id']) ? trim((string) $b['upi_id']) : null), 201);
});
route('POST', '/returns/{id}/cancel', function ($a) {
    $u = require_user();
    $r = row('SELECT id FROM returns WHERE id = ? AND user_id = ?', [$a['id'], $u['id']]);
    if (!$r) fail('Return not found', 404);
    cancel_return((int) $r['id'], 'user');
    json_out(['ok' => true]);
});

/* ======================= REVIEWS ======================= */
route('POST', '/products/{id}/reviews', function ($a) {
    $u = require_user(); $b = body();
    $pid = (int) $a['id'];
    // only verified buyers whose order was delivered can review
    $oid = val("SELECT o.id FROM orders o JOIN order_items oi ON oi.order_id = o.id WHERE o.user_id = ? AND oi.product_id = ? AND o.status = 'delivered' LIMIT 1", [$u['id'], $pid]);
    if (!$oid) fail('You can review a product after it has been delivered to you', 403);
    $rating = int_field($b, 'rating', 1, 5);
    $status = setting('auto_approve_reviews', '0') === '1' ? 'approved' : 'pending';
    q('INSERT INTO reviews (product_id, user_id, order_id, rating, title, body, status) VALUES (?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE rating = VALUES(rating), title = VALUES(title), body = VALUES(body), status = VALUES(status), created_at = UTC_TIMESTAMP()',
        [$pid, $u['id'], $oid, $rating, str_field($b, 'title', 120, false), str_field($b, 'body', 2000, false), $status]);
    refresh_rating($pid);
    json_out(['ok' => true, 'status' => $status]);
});

function refresh_rating(int $pid): void {
    $r = row("SELECT COALESCE(AVG(rating),0) a, COUNT(*) c FROM reviews WHERE product_id = ? AND status = 'approved'", [$pid]);
    q('UPDATE products SET rating_avg = ?, rating_count = ? WHERE id = ?', [round((float) $r['a'], 2), (int) $r['c'], $pid]);
}
