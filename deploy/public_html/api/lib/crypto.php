<?php
declare(strict_types=1);

/**
 * Field-level encryption for sensitive values stored in the database (AES-256-GCM, authenticated).
 * Key comes from ENC_KEY in the env file (falls back to APP_SECRET). Keep it secret and never change it,
 * or values encrypted with the old key can no longer be read.
 */
function enc_key(): string {
    $k = (string) (env('ENC_KEY') ?: env('APP_SECRET', ''));
    if (strlen($k) < 16) { error_log('[asma] ENC_KEY / APP_SECRET is missing or too short - set a long random value in your env file'); $k = 'asma-insecure-default-key-change-me'; }
    return hash_hkdf('sha256', $k, 32, 'asma-field-encryption-v1');
}

function enc(?string $plain): ?string {
    if ($plain === null || $plain === '') return $plain;
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('Encryption failed');
    return 'enc1:' . base64_encode($iv . $tag . $ct);
}

/** Decrypts values written by enc(); values stored before encryption was added are returned unchanged. */
function dec(?string $stored): ?string {
    if ($stored === null || strpos($stored, 'enc1:') !== 0) return $stored;
    $raw = base64_decode(substr($stored, 5), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? null : $p;
}

/** name@okaxis -> na••@okaxis (for emails, order timelines and logs). */
function mask_upi(?string $upi): string {
    if (!$upi || strpos($upi, '@') === false) return '';
    [$u, $h] = explode('@', $upi, 2);
    return substr($u, 0, 2) . str_repeat('*', max(2, strlen($u) - 2)) . '@' . $h;
}
