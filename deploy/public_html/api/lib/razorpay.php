<?php
declare(strict_types=1);

const RZP_BASE = 'https://api.razorpay.com/v1';

function rzp_call(string $method, string $path, ?array $payload = null, ?string $idempotencyKey = null): array {
    $headers = ['Content-Type: application/json'];
    if ($idempotencyKey) $headers[] = 'X-Refund-Idempotency: ' . $idempotencyKey; // honoured on refund endpoints
    $r = http_json($method, RZP_BASE . $path, [
        'userpwd' => env('RAZORPAY_KEY_ID') . ':' . env('RAZORPAY_KEY_SECRET'),
        'headers' => $headers,
        'body' => $payload !== null ? json_encode($payload) : null,
    ]);
    if (!$r['ok']) error_log('[asma] razorpay ' . $method . ' ' . $path . ' -> ' . $r['status'] . ' ' . $r['raw']);
    return $r;
}

function rzp_create_order(int $amountPaise, string $receipt, array $notes): array {
    $r = rzp_call('POST', '/orders', ['amount' => $amountPaise, 'currency' => 'INR', 'receipt' => $receipt, 'notes' => $notes]);
    if (!$r['ok'] || empty($r['data']['id'])) fail('Could not start payment. Please try again.', 502);
    return $r['data'];
}

function rzp_fetch_payment(string $paymentId): ?array {
    $r = rzp_call('GET', '/payments/' . rawurlencode($paymentId));
    return $r['ok'] ? $r['data'] : null;
}

function rzp_capture_if_authorized(array $payment): array {
    // If the Razorpay account is NOT on auto-capture, capture explicitly for the exact order amount.
    if (($payment['status'] ?? '') === 'authorized') {
        $r = rzp_call('POST', '/payments/' . rawurlencode($payment['id']) . '/capture', ['amount' => $payment['amount'], 'currency' => 'INR']);
        if ($r['ok']) return $r['data'];
    }
    return $payment;
}

/** Full refund; idempotent through the receipt-bound X-Refund-Idempotency key. */
function rzp_refund(string $paymentId, int $amountPaise, string $reason, string $idemKey): ?array {
    $r = rzp_call('POST', '/payments/' . rawurlencode($paymentId) . '/refund',
        ['amount' => $amountPaise, 'speed' => 'normal', 'notes' => ['reason' => $reason], 'receipt' => substr($idemKey, 0, 40)], $idemKey);
    return $r['ok'] ? $r['data'] : null;
}

function rzp_verify_checkout_signature(string $rzpOrderId, string $paymentId, string $signature): bool {
    $expected = hash_hmac('sha256', $rzpOrderId . '|' . $paymentId, (string) env('RAZORPAY_KEY_SECRET'));
    return hash_equals($expected, $signature);
}

function rzp_verify_webhook_signature(string $rawBody, string $signature): bool {
    $expected = hash_hmac('sha256', $rawBody, (string) env('RAZORPAY_WEBHOOK_SECRET'));
    return $signature !== '' && hash_equals($expected, $signature);
}
