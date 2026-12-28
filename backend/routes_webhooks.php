<?php
declare(strict_types=1);

/**
 * Razorpay webhook. Configure in Razorpay Dashboard > Webhooks:
 *   URL: https://YOURDOMAIN/api/webhooks/razorpay   Events: payment.captured, payment.authorized, order.paid, payment.failed, refund.processed, refund.failed, payment.dispute.created
 * Signature is verified on the RAW body; duplicates are dropped by (source,event_id).
 */
route('POST', '/webhooks/razorpay', function () {
    $raw = file_get_contents('php://input');
    if (!rzp_verify_webhook_signature((string) $raw, $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '')) fail('Invalid signature', 400);
    $evt = json_decode((string) $raw, true);
    if (!is_array($evt)) fail('Bad payload', 400);

    $eventId = $_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? '';
    if ($eventId !== '') {
        $ins = q('INSERT IGNORE INTO webhook_events (source, event_id) VALUES (?,?)', ['razorpay', $eventId]);
        if ($ins->rowCount() === 0) json_out(['ok' => true, 'duplicate' => true]); // already handled
    }
    $type = $evt['event'] ?? '';
    $pay = $evt['payload']['payment']['entity'] ?? null;

    if (in_array($type, ['payment.captured', 'payment.authorized', 'order.paid'], true) && $pay) {
        if ($pay['status'] === 'authorized') $pay = rzp_capture_if_authorized($pay);
        if (($pay['status'] ?? '') === 'captured' && !empty($pay['order_id'])) {
            $res = mark_paid($pay['order_id'], $pay['id'], (int) $pay['amount'], $pay['method'] ?? null, 'razorpay');
            if ($res['result'] === 'paid') { $oid = (int) $res['order']['id']; after_response(function () use ($oid) { post_payment_tasks($oid); }); }
        }
    } elseif ($type === 'payment.failed' && $pay && !empty($pay['order_id'])) {
        $o = row('SELECT id FROM orders WHERE rzp_order_id = ?', [$pay['order_id']]);
        if ($o) order_event((int) $o['id'], 'payment_failed', 'A payment attempt failed: ' . mb_substr((string) ($pay['error_description'] ?? 'declined'), 0, 120), 'razorpay');
    } elseif ($type === 'refund.processed' || $type === 'refund.created') {
        $ref = $evt['payload']['refund']['entity'] ?? null;
        if ($ref && !empty($ref['payment_id'])) {
            $p = row('SELECT order_id, status, amount FROM payments WHERE rzp_payment_id = ?', [$ref['payment_id']]);
            if ($p && $p['status'] === 'captured') handle_external_refund((string) $ref['payment_id'], (int) ($ref['amount'] ?? 0)); // refunded from the Razorpay dashboard, not from AASMA
            elseif ($p && $type === 'refund.processed') order_event((int) $p['order_id'], 'refund_processed', 'Refund processed by the bank', 'razorpay');
        }
    } elseif ($type === 'refund.failed') {
        $ref = $evt['payload']['refund']['entity'] ?? null;
        $p = $ref ? row('SELECT p.order_id, o.order_no FROM payments p JOIN orders o ON o.id = p.order_id WHERE p.rzp_payment_id = ?', [$ref['payment_id'] ?? '']) : null;
        if ($p) {
            q("UPDATE orders SET payment_status = 'refund_pending' WHERE id = ? AND payment_status = 'refunded'", [$p['order_id']]);
            order_event((int) $p['order_id'], 'refund_failed', 'A refund could not be completed - AASMA is looking into it', 'razorpay');
            alert_support('Refund FAILED: order ' . $p['order_no'], '<p>Razorpay could not complete a refund for order <b>' . htmlspecialchars($p['order_no']) . '</b>. Open the order in the admin and press <b>Retry refund</b>, or refund it from the Razorpay dashboard.</p>');
        }
    } elseif (strpos($type, 'payment.dispute.') === 0) {
        $dp = $evt['payload']['dispute']['entity'] ?? [];
        alert_support('Payment dispute / chargeback raised', '<p>Razorpay event <b>' . htmlspecialchars($type) . '</b> for payment <b>' . htmlspecialchars((string) ($dp['payment_id'] ?? '?')) . '</b>. Respond in the Razorpay dashboard before the deadline.</p>');
    }
    json_out(['ok' => true]);
});

/**
 * Delhivery status webhook (push). Delhivery does not sign requests, so we require a secret token in the URL:
 *   https://YOURDOMAIN/api/webhooks/delhivery?token=DELHIVERY_WEBHOOK_TOKEN
 * and ALWAYS re-fetch the real status from Delhivery's tracking API instead of trusting the payload.
 */
route('POST', '/webhooks/delhivery', function () {
    $token = (string) ($_GET['token'] ?? '');
    $expected = (string) env('DELHIVERY_WEBHOOK_TOKEN', '');
    if ($expected === '' || !hash_equals($expected, $token)) fail('Forbidden', 403);
    $d = json_decode((string) file_get_contents('php://input'), true);
    $wb = $d['Shipment']['AWB'] ?? ($d['waybill'] ?? ($d['AWB'] ?? null));
    if (!$wb || !preg_match('/^[A-Za-z0-9]{6,30}$/', (string) $wb)) json_out(['ok' => true]);
    $s = row('SELECT order_id FROM shipments WHERE waybill = ?', [$wb]);
    if ($s) sync_order_tracking((int) $s['order_id']);
    json_out(['ok' => true]);
});
