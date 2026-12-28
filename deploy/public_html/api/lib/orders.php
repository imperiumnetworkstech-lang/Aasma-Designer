<?php
declare(strict_types=1);

const PENDING_MINUTES = 20;
const GUEST_COD_HOLD = '2037-12-31 00:00:00'; // far-future next_attempt_at = waiting for a human

/** Run $fn after the HTTP response has been flushed to the client (PHP-FPM / LiteSpeed). */
function after_response(callable $fn): void {
    register_shutdown_function(function () use ($fn) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { $fn(); } catch (Throwable $e) { error_log('[asma] after_response: ' . $e->getMessage()); }
    });
}

function order_event(int $orderId, string $status, string $message, string $source = 'system', ?string $location = null, ?string $at = null): void {
    q('INSERT INTO order_events (order_id, status, message, location, source, occurred_at) VALUES (?,?,?,?,?,?)',
        [$orderId, $status, mb_substr($message, 0, 255), $location, $source, $at ?: now()]);
}

function new_order_no(): string {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($i = 0; $i < 10; $i++) {
        $s = '';
        for ($j = 0; $j < 5; $j++) $s .= $chars[random_int(0, strlen($chars) - 1)];
        $no = 'AS' . gmdate('ymd') . $s;
        if (!val('SELECT 1 FROM orders WHERE order_no = ?', [$no])) return $no;
    }
    fail('Could not generate order number', 500);
}

/* ======================= CHECKOUT ======================= */

function create_checkout(array $user, array $items, ?string $couponCode, int $addressId, string $idemKey, string $method = 'online', bool $useWallet = false): array {
    if (!uuid_v4_valid($idemKey)) fail('Invalid request', 422);
    if (!in_array($method, ['online', 'cod'], true)) fail('Invalid payment method', 422);
    $codCfg = cod_info();
    if ($method === 'cod' && !$codCfg['enabled']) fail('Cash on delivery is not available right now. Please pay online.', 422);

    // 1. Idempotency: same key => same order, never a second charge.
    $existing = row('SELECT * FROM orders WHERE user_id = ? AND idem_key = ?', [$user['id'], $idemKey]);
    if ($existing) return checkout_payload($existing);

    $addr = row('SELECT * FROM addresses WHERE id = ? AND user_id = ? AND is_deleted = 0', [$addressId, $user['id']]);
    if (!$addr) fail('Please select a delivery address', 422);
    $guest = is_guest($user);
    $svc = dlv_check_pincode($addr['pincode']);
    if ($svc['serviceable'] === false && !($method === 'cod' && ($svc['cod'] ?? false))) fail($svc['message'], 422);
    if ($method === 'cod') {
        if (($svc['cod'] ?? null) !== true) fail(($svc['cod'] ?? null) === null ? 'Could not verify cash on delivery for your pincode right now. Please try again or pay online.' : 'Cash on delivery is not available for your pincode. Please pay online.', 422);
        // anti-abuse: a customer can have at most 2 unfinished COD orders at a time
        if ((int) val("SELECT COUNT(*) FROM orders WHERE user_id = ? AND payment_method = 'cod' AND status IN ('confirmed','packed','shipped','out_for_delivery')", [$user['id']]) >= 2
            || ($guest && (int) val("SELECT COUNT(*) FROM orders WHERE ship_phone = ? AND payment_method = 'cod' AND status IN ('confirmed','packed','shipped','out_for_delivery')", [$addr['phone']]) >= 2)) // guests are counted by mobile number
            fail('You already have 2 Cash on Delivery orders in progress. Please pay online or wait until they are delivered.', 409);
    }

    // 2. Free stock held by this user's older unpaid attempts (e.g. page refresh with a new idempotency key).
    foreach (rows("SELECT id FROM orders WHERE user_id = ? AND status = 'pending_payment'", [$user['id']]) as $old) {
        reconcile_pending_order((int) $old['id'], true);
    }

    // 3. Reserve stock + create the order atomically.
    $order = tx(function () use ($user, $items, $couponCode, $addr, $idemKey, $method, $codCfg, $useWallet, $guest) {
        $priced = price_cart($items, $couponCode, (int) $user['id'], true);
        if (!$priced['lines']) fail('Your bag is empty', 422);
        if ($priced['issues']) fail('Some items in your bag changed. Please review your bag.', 409, ['issues' => $priced['issues']]);
        if ($priced['coupon_error']) fail($priced['coupon_error'], 422);
        if ($priced['coupon'] && (int) val("SELECT COUNT(*) FROM orders WHERE user_id = ? AND coupon_id = ? AND status = 'pending_payment' AND expires_at > UTC_TIMESTAMP()", [$user['id'], $priced['coupon']['id']]) > 0)
            fail('You have another unpaid order using this coupon', 409);
        if ($priced['coupon'] && $guest) { // guests have no account history, so coupon limits are checked against the delivery mobile number
            $c = row('SELECT per_user_limit, first_order_only FROM coupons WHERE id = ?', [$priced['coupon']['id']]);
            $done = "ship_phone = ? AND payment_status IN ('paid','cod_pending','cod_collected')";
            if ($c['first_order_only'] && val("SELECT 1 FROM orders WHERE $done LIMIT 1", [$addr['phone']])) fail('This coupon is valid on your first order only. Please remove it from your bag.', 422);
            if ((int) val("SELECT COUNT(*) FROM orders WHERE $done AND coupon_id = ?", [$addr['phone'], $priced['coupon']['id']]) >= (int) $c['per_user_limit']) fail('You have already used this coupon. Please remove it from your bag.', 422);
        }
        $isCod = $method === 'cod';
        $codFee = $isCod ? $codCfg['fee'] : 0;
        $grand = $priced['total'] + $codFee;
        // Optional AASMA wallet: spend store credit first. If it covers everything the order is paid instantly; otherwise the rest is paid online / on delivery.
        $walletUsed = 0; $fullWallet = false;
        if ($useWallet) {
            $bal = (int) val('SELECT wallet_balance FROM users WHERE id = ? FOR UPDATE', [$user['id']]);
            if ($bal >= $priced['total'] && $priced['total'] >= 100) { $isCod = false; $codFee = 0; $grand = $priced['total']; $walletUsed = $grand; $fullWallet = true; }
            else {
                $walletUsed = min($bal, $grand);
                if ($grand - $walletUsed > 0 && $grand - $walletUsed < 100) $walletUsed = max(0, $grand - 100); // gateway minimum is Rs 1
            }
        }
        $instant = $isCod || $fullWallet; // no payment gateway involved
        if ($grand < 100) fail('Invalid order amount', 422);
        if ($isCod && $grand > $codCfg['max']) fail('Cash on delivery is available for orders up to ' . money($codCfg['max']) . '. Please pay online.', 422);

        foreach ($priced['lines'] as $l) {
            $st = q('UPDATE product_variants SET stock = stock - ? WHERE id = ? AND stock >= ?', [$l['qty'], $l['variant_id'], $l['qty']]);
            if ($st->rowCount() !== 1) fail('Sorry, ' . $l['title'] . ' (' . $l['size'] . ($l['sleeve'] ? ', ' . $l['sleeve'] : '') . ') just went out of stock', 409);
        }
        $orderNo = new_order_no();
        q('INSERT INTO orders (order_no, user_id, idem_key, status, payment_status, payment_method, subtotal, discount, shipping_fee, cod_fee, total, wallet_used, coupon_id, coupon_code,
                ship_name, ship_phone, ship_pincode, ship_line1, ship_line2, ship_city, ship_state, expires_at, placed_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $orderNo, $user['id'], $idemKey, $instant ? 'confirmed' : 'pending_payment', $isCod ? 'cod_pending' : ($fullWallet ? 'paid' : 'pending'), $isCod ? 'cod' : 'online',
            $priced['subtotal'], $priced['discount'], $priced['shipping_fee'], $codFee, $grand, $walletUsed,
            $priced['coupon']['id'] ?? null, $priced['coupon']['code'] ?? null,
            $addr['name'], $addr['phone'], $addr['pincode'], $addr['line1'], $addr['line2'], $addr['city'], $addr['state'],
            $instant ? null : in_minutes(PENDING_MINUTES), $instant ? now() : null,
        ]);
        $oid = insert_id();
        if ($walletUsed > 0) wallet_apply((int) $user['id'], -$walletUsed, 'order_payment', 'Used on order ' . $orderNo, 'ord:' . $oid . ':pay', $oid);
        foreach ($priced['lines'] as $l) {
            q('INSERT INTO order_items (order_id, product_id, variant_id, title, brand, size, color, image, mrp, price, qty) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$oid, $l['product_id'], $l['variant_id'], $l['title'], $l['brand'], $l['size'] . ($l['sleeve'] !== '' ? ' · ' . $l['sleeve'] : ''), $l['color'], $l['image'], $l['mrp'], $l['price'], $l['qty']]);
        }
        if ($instant) {
            if (!empty($priced['coupon'])) {
                q('INSERT IGNORE INTO coupon_usages (coupon_id, user_id, order_id) VALUES (?,?,?)', [$priced['coupon']['id'], $user['id'], $oid]);
                q('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?', [$priced['coupon']['id']]);
            }
            // Guest COD has no verified phone and no money yet: hold the parcel until the team calls the customer and presses "Create Delhivery shipment".
            $hold = $guest && $isCod;
            q('INSERT IGNORE INTO shipments (order_id, status, next_attempt_at, last_error) VALUES (?, ?, ?, ?)', [$oid, 'queued', $hold ? GUEST_COD_HOLD : now(), $hold ? 'Guest COD: call the customer to confirm, then press Create Delhivery shipment' : null]);
            order_event($oid, 'confirmed', $fullWallet ? 'Order placed. Paid ' . money($grand) . ' from your AASMA wallet'
                : 'Order placed. Pay ' . money($grand - $walletUsed) . ' in cash/UPI on delivery' . ($walletUsed > 0 ? ' (' . money($walletUsed) . ' paid from your wallet)' : ''));
        } else {
            order_event($oid, 'pending_payment', 'Order created, waiting for payment');
        }
        return row('SELECT * FROM orders WHERE id = ?', [$oid]);
    });

    if ($order['payment_method'] === 'cod' || $order['payment_status'] === 'paid') { // no gateway involved: confirm + hand to Delhivery after the response
        $oid = (int) $order['id'];
        after_response(function () use ($oid) { post_payment_tasks($oid); });
        return checkout_payload($order);
    }

    // 4. Create the Razorpay order OUTSIDE the transaction (network call). Amount comes from our DB row only.
    try {
        $rz = rzp_create_order((int) $order['total'] - (int) $order['wallet_used'], $order['order_no'], ['order_no' => $order['order_no'], 'user_id' => (string) $user['id']]);
    } catch (Throwable $e) {
        reconcile_pending_order((int) $order['id'], true, true); // give the stock back immediately
        throw $e;
    }
    q('UPDATE orders SET rzp_order_id = ? WHERE id = ?', [$rz['id'], $order['id']]);
    $order['rzp_order_id'] = $rz['id'];
    return checkout_payload($order);
}

function checkout_payload(array $o): array {
    if (($o['payment_method'] ?? 'online') === 'cod') return ['cod' => true, 'order_no' => $o['order_no']];
    if ($o['payment_status'] === 'paid') return ['already_paid' => true, 'order_no' => $o['order_no']];
    if ($o['status'] !== 'pending_payment' || !$o['rzp_order_id']) fail('This checkout session has expired. Please try again.', 409);
    return [
        'order_no' => $o['order_no'], 'amount' => (int) $o['total'] - (int) $o['wallet_used'], 'currency' => 'INR',
        'rzp_order_id' => $o['rzp_order_id'], 'key_id' => env('RAZORPAY_KEY_ID'),
        'prefill' => ['name' => $o['ship_name'], 'contact' => $o['ship_phone']],
    ];
}

/* ======================= PAYMENT CONFIRMATION (single funnel) ======================= */

/**
 * Called by BOTH the browser verify endpoint and the Razorpay webhook (and the reconcile cron).
 * Safe to call any number of times, concurrently, in any order.
 */
function mark_paid(string $rzpOrderId, string $paymentId, int $amountPaise, ?string $method, string $source): array {
    $refund = null; $result = 'noop'; $orderRow = null;

    tx(function () use ($rzpOrderId, $paymentId, $amountPaise, $method, $source, &$refund, &$result, &$orderRow) {
        $o = row('SELECT * FROM orders WHERE rzp_order_id = ? FOR UPDATE', [$rzpOrderId]);
        if (!$o) { $result = 'unknown_order'; error_log("[asma] payment $paymentId for unknown rzp order $rzpOrderId"); return; }
        $orderRow = $o;
        if (val('SELECT 1 FROM payments WHERE rzp_payment_id = ?', [$paymentId])) { $result = 'already_processed'; return; }

        if ((int) $o['total'] - (int) $o['wallet_used'] !== $amountPaise) { // tampered / mismatched amount: never fulfil, refund
            q('INSERT INTO payments (order_id, rzp_order_id, rzp_payment_id, amount, status, method, note) VALUES (?,?,?,?,?,?,?)',
                [$o['id'], $rzpOrderId, $paymentId, $amountPaise, 'captured', $method, 'amount mismatch']);
            order_event((int) $o['id'], 'payment_mismatch', 'Payment amount mismatch - refund initiated', $source);
            $refund = ['payment_id' => $paymentId, 'amount' => $amountPaise, 'status' => 'late_refunded', 'reason' => 'amount mismatch'];
            $result = 'mismatch'; return;
        }
        if ($o['payment_status'] === 'paid') { // second payment on an already-paid order => refund the extra one
            q('INSERT INTO payments (order_id, rzp_order_id, rzp_payment_id, amount, status, method, note) VALUES (?,?,?,?,?,?,?)',
                [$o['id'], $rzpOrderId, $paymentId, $amountPaise, 'captured', $method, 'duplicate payment']);
            order_event((int) $o['id'], 'duplicate_payment', 'Duplicate payment detected - automatic refund initiated', $source);
            $refund = ['payment_id' => $paymentId, 'amount' => $amountPaise, 'status' => 'duplicate_refunded', 'reason' => 'duplicate payment'];
            $result = 'duplicate'; return;
        }
        if ($o['status'] !== 'pending_payment') { // order expired/cancelled before the money arrived
            // (a wallet-assisted order already had its wallet part returned on expiry, so it is never revived: the late payment is refunded)
            if ((int) $o['wallet_used'] > 0 || !revive_order_stock((int) $o['id'])) {
                q('INSERT INTO payments (order_id, rzp_order_id, rzp_payment_id, amount, status, method, note) VALUES (?,?,?,?,?,?,?)',
                    [$o['id'], $rzpOrderId, $paymentId, $amountPaise, 'captured', $method, 'late payment, no stock']);
                order_event((int) $o['id'], 'late_payment', 'Payment arrived after order expired and items are unavailable - refund initiated', $source);
                $refund = ['payment_id' => $paymentId, 'amount' => $amountPaise, 'status' => 'late_refunded', 'reason' => 'late payment, stock unavailable'];
                $result = 'late_refund'; return;
            }
        }
        q("UPDATE orders SET status = 'confirmed', payment_status = 'paid', placed_at = ?, expires_at = NULL WHERE id = ?", [now(), $o['id']]);
        q('INSERT INTO payments (order_id, rzp_order_id, rzp_payment_id, amount, status, method) VALUES (?,?,?,?,?,?)',
            [$o['id'], $rzpOrderId, $paymentId, $amountPaise, 'captured', $method]);
        if ($o['coupon_id']) {
            q('INSERT IGNORE INTO coupon_usages (coupon_id, user_id, order_id) VALUES (?,?,?)', [$o['coupon_id'], $o['user_id'], $o['id']]);
            q('UPDATE coupons SET used_count = used_count + 1 WHERE id = ?', [$o['coupon_id']]);
        }
        q('INSERT IGNORE INTO shipments (order_id, status, next_attempt_at) VALUES (?, ?, ?)', [$o['id'], 'queued', now()]);
        order_event((int) $o['id'], 'confirmed', 'Payment received. Order confirmed', $source);
        $result = 'paid';
    });

    if ($refund && $orderRow) {
        $r = rzp_refund($refund['payment_id'], $refund['amount'], $refund['reason'], 'rf_' . substr($refund['payment_id'], -20));
        q('UPDATE payments SET status = ?, rzp_refund_id = ? WHERE rzp_payment_id = ?', [$refund['status'], $r['id'] ?? null, $refund['payment_id']]);
        if (!$r) error_log("[asma] REFUND FAILED for payment {$refund['payment_id']} - handle manually in Razorpay dashboard");
    }
    return ['result' => $result, 'order' => $orderRow];
}

/** Re-take stock for an expired/cancelled order that just received money. Must run inside a transaction. */
function revive_order_stock(int $orderId): bool {
    $o = row('SELECT stock_released FROM orders WHERE id = ?', [$orderId]);
    $items = rows('SELECT variant_id, qty FROM order_items WHERE order_id = ?', [$orderId]);
    if ($o && !$o['stock_released']) return true; // stock was never given back
    foreach ($items as $i) { // check everything first (row-locked) so we never leave a partial reservation
        $have = val('SELECT stock FROM product_variants WHERE id = ? FOR UPDATE', [$i['variant_id']]);
        if ($have === null || (int) $have < (int) $i['qty']) return false;
    }
    foreach ($items as $i) q('UPDATE product_variants SET stock = stock - ? WHERE id = ?', [$i['qty'], $i['variant_id']]);
    q('UPDATE orders SET stock_released = 0 WHERE id = ?', [$orderId]);
    return true;
}

/** Called after browser returns from the Razorpay popup. Verifies the signature AND re-fetches the payment from Razorpay. */
function verify_checkout(array $user, string $orderNo, string $rzpOrderId, string $paymentId, string $signature): array {
    $o = row('SELECT * FROM orders WHERE order_no = ? AND user_id = ?', [$orderNo, $user['id']]);
    if (!$o || $o['rzp_order_id'] !== $rzpOrderId) fail('Order not found', 404);
    if (!rzp_verify_checkout_signature($rzpOrderId, $paymentId, $signature)) fail('Payment verification failed', 400);

    $p = rzp_fetch_payment($paymentId); // never trust the browser's amount/status
    if (!$p || ($p['order_id'] ?? '') !== $rzpOrderId) fail('Payment verification failed', 400);
    $p = rzp_capture_if_authorized($p);
    if (($p['status'] ?? '') !== 'captured') fail('Payment is not completed yet. If money was deducted it will be refunded automatically.', 402);

    $res = mark_paid($rzpOrderId, $paymentId, (int) $p['amount'], $p['method'] ?? null, 'razorpay');
    $fresh = row('SELECT * FROM orders WHERE id = ?', [$o['id']]);
    if ($res['result'] === 'paid') {
        $oid = (int) $o['id'];
        after_response(function () use ($oid) { post_payment_tasks($oid); });
    }
    if ($fresh['payment_status'] !== 'paid') fail('We could not confirm this order. Your payment will be refunded within 5-7 days.', 409);
    return ['order_no' => $fresh['order_no'], 'status' => $fresh['status']];
}

function post_payment_tasks(int $orderId): void {
    $o = row('SELECT * FROM orders WHERE id = ?', [$orderId]);
    if (!$o) return;
    send_order_mail($o, 'Order confirmed', $o['payment_method'] === 'cod'
        ? 'Thank you for shopping with AASMA! Your Cash on Delivery order is confirmed. Please keep ' . money(max(0, (int) $o['total'] - (int) $o['wallet_used'])) . ' ready when it arrives.'
        : 'Thank you for shopping with AASMA! We have received your payment and will ship your order soon.');
    if (val('SELECT 1 FROM shipments WHERE order_id = ? AND next_attempt_at = ?', [$orderId, GUEST_COD_HOLD])) {
        alert_support('Confirm guest COD order ' . $o['order_no'], '<p>Please call <b>' . htmlspecialchars($o['ship_name']) . '</b> on <b>' . htmlspecialchars($o['ship_phone']) . '</b> to confirm order <b>'
            . htmlspecialchars($o['order_no']) . '</b> (' . money((int) $o['total']) . ' cash on delivery).</p><p>Delhivery is NOT booked yet. After the customer confirms, open the order in the admin and press <b>Create / retry Delhivery shipment</b>. If they do not want it, press <b>Cancel order</b>.</p>');
        return;
    }
    ship_order($orderId);
}

/* ======================= SHIPPING (Delhivery) ======================= */

function ship_order(int $orderId): void {
    // Claim the job: only one worker can flip next_attempt_at forward. Prevents concurrent double-create.
    $claimed = q("UPDATE shipments SET attempts = attempts + 1, next_attempt_at = ? WHERE order_id = ? AND status = 'queued' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())",
        [in_minutes(5), $orderId])->rowCount();
    if ($claimed !== 1) return;

    $o = row('SELECT * FROM orders WHERE id = ?', [$orderId]);
    if (!$o || !in_array($o['payment_status'], ['paid', 'cod_pending'], true) || in_array($o['status'], ['cancelled', 'delivered'], true)) {
        q("UPDATE shipments SET status = 'failed', last_error = 'order not eligible' WHERE order_id = ?", [$orderId]); return;
    }
    $items = rows('SELECT oi.*, p.weight_grams FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ?', [$orderId]);
    $res = dlv_create_shipment($o, $items);

    if (isset($res['waybill'])) {
        if (val('SELECT status FROM orders WHERE id = ?', [$orderId]) === 'cancelled') { // customer cancelled while the shipment was being created: do not leave a live parcel behind
            dlv_cancel($res['waybill']);
            q("UPDATE shipments SET status = 'failed', waybill = ?, last_error = 'order cancelled' WHERE order_id = ?", [$res['waybill'], $orderId]);
            return;
        }
        q("UPDATE shipments SET status = 'created', waybill = ?, last_error = NULL, courier_status = 'Manifested' WHERE order_id = ?", [$res['waybill'], $orderId]);
        q("UPDATE orders SET status = 'packed' WHERE id = ? AND status = 'confirmed'", [$orderId]);
        order_event($orderId, 'packed', 'Shipment created with Delhivery. AWB ' . $res['waybill'], 'delhivery');
        send_order_mail($o, 'Order packed', 'Your order is packed and ready. Delhivery will pick it up shortly (AWB ' . $res['waybill'] . '). We will keep you updated at every step.');
        return;
    }
    $att = (int) val('SELECT attempts FROM shipments WHERE order_id = ?', [$orderId]);
    $retry = ($res['retry'] ?? false) && $att < 8;
    $delay = min(240, 5 * (2 ** $att)); // exponential backoff, minutes
    q('UPDATE shipments SET status = ?, last_error = ?, next_attempt_at = ? WHERE order_id = ?',
        [$retry ? 'queued' : 'failed', $res['error'] ?? 'unknown', in_minutes($delay), $orderId]);
    if (!$retry) error_log("[asma] Delhivery shipment FAILED for order {$o['order_no']}: " . ($res['error'] ?? ''));
}

/** Apply a tracking update (poll or webhook). Status only moves forward; events are de-duplicated. */
function apply_tracking(int $orderId, string $courierStatus, string $statusType, array $scans, string $source = 'delhivery'): void {
    $rank = ['confirmed' => 1, 'packed' => 2, 'shipped' => 3, 'out_for_delivery' => 4, 'delivered' => 5, 'rto' => 5];
    foreach (array_reverse($scans) as $sc) { // oldest first
        if (empty($sc['time']) || $sc['status'] === '') continue;
        $at = gmdate('Y-m-d H:i:s', (int) strtotime($sc['time'] . ' Asia/Kolkata'));
        if (val('SELECT 1 FROM order_events WHERE order_id = ? AND occurred_at = ? AND message = ?', [$orderId, $at, mb_substr($sc['status'] . ($sc['detail'] ? ' - ' . $sc['detail'] : ''), 0, 255)])) continue;
        order_event($orderId, 'tracking', $sc['status'] . ($sc['detail'] ? ' - ' . $sc['detail'] : ''), $source, $sc['location'] ?: null, $at);
    }
    q('UPDATE shipments SET courier_status = ?, last_synced_at = ? WHERE order_id = ?', [$courierStatus, now(), $orderId]);
    notify_tracking_milestone($orderId, $courierStatus, $statusType, $scans);
    $new = dlv_map_status($courierStatus, $statusType);
    $o = row('SELECT * FROM orders WHERE id = ?', [$orderId]);
    if ($new === 'cancelled' && $o) { // the parcel was cancelled at Delhivery before pickup: cancel the order here too (refund, restock, customer email)
        if (in_array($o['status'], ['confirmed', 'packed'], true)) {
            try { cancel_paid_order($orderId, 'system', 'shipment cancelled'); } catch (Throwable $e) { error_log('[asma] auto-cancel after Delhivery cancel failed: ' . $e->getMessage()); }
        }
        return;
    }
    if ($o) { // things that need a human: tell the team once
        $txt = strtolower($courierStatus . ' ' . ($scans[0]['status'] ?? ''));
        foreach (['lost' => 'LOST', 'damage' => 'DAMAGED', 'misrout' => 'MISROUTED', 'shipment held' => 'HELD', 'not received from client' => 'NOT PICKED (missed or cancelled at Delhivery)'] as $needle => $label)
            if (strpos($txt, $needle) !== false && q('INSERT IGNORE INTO webhook_events (source, event_id) VALUES (?,?)', ['alert', $orderId . ':' . $label])->rowCount() === 1)
                alert_support('Parcel ' . $label . ': order ' . $o['order_no'], '<p>Delhivery reports order <b>' . htmlspecialchars($o['order_no']) . '</b> as <b>' . htmlspecialchars($courierStatus) . '</b>. Please follow up with Delhivery and the customer.</p>');
        // an undelivered parcel that has physically come back: put the stock back; nothing was collected on COD
        if ($new === 'rto' && !$o['stock_released'] && preg_match('/rto.*(deliver|receiv)|returned to (seller|origin|shipper)|rto-?\s*delivered/', $txt)) {
            release_stock($orderId);
            if ($o['payment_method'] === 'cod') q("UPDATE orders SET payment_status = 'cod_cancelled' WHERE id = ? AND payment_status = 'cod_pending'", [$orderId]);
            order_event($orderId, 'rto', 'The parcel is back at the AASMA warehouse', 'delhivery');
            if ($o['payment_method'] !== 'cod') alert_support('Refund needed: undelivered parcel back, order ' . $o['order_no'], '<p>Order <b>' . htmlspecialchars($o['order_no']) . '</b> came back undelivered and was paid online. Open it in the admin and press <b>Refund customer (undelivered)</b>.</p>');
        }
    }
    if (!$new || !$o || ($rank[$new] ?? 0) <= ($rank[$o['status']] ?? 0)) return;
    q('UPDATE orders SET status = ? WHERE id = ?', [$new, $orderId]);
    if ($new === 'delivered') { // the return window is counted from the real delivery time (Delhivery's scan), not from when we noticed
        $at = now();
        foreach ($scans as $sc) if (strtolower((string) $sc['status']) === 'delivered' && !empty($sc['time'])) { $at = gmdate('Y-m-d H:i:s', (int) strtotime($sc['time'] . ' Asia/Kolkata')); break; }
        q('UPDATE orders SET delivered_at = COALESCE(delivered_at, ?) WHERE id = ?', [$at, $orderId]);
    }
    if ($new === 'delivered' && $o['payment_method'] === 'cod') q("UPDATE orders SET payment_status = 'cod_collected' WHERE id = ? AND payment_status = 'cod_pending'", [$orderId]);
    $labels = ['shipped' => 'Your order has been shipped', 'out_for_delivery' => 'Out for delivery today', 'delivered' => 'Your order has been delivered', 'rto' => 'Delivery failed - returning to seller'];
    order_event($orderId, $new, $labels[$new] ?? $new, $source);
    if ($new === 'rto') {
        $to = (string) (setting('support_email', '') ?: env('MAIL_FROM', ''));
        if ($to !== '') send_mail($to, 'Undelivered parcel returning: order ' . $o['order_no'], mail_layout('Parcel is returning to you (RTO)',
            '<p>Order <b>' . htmlspecialchars($o['order_no']) . '</b> could not be delivered and is on its way back.</p><p>' . ($o['payment_method'] === 'cod' ? 'It was Cash on Delivery, so nothing was collected.' : 'The customer paid online: once the parcel is back, open the order in the admin and press <b>Refund customer</b>.') . '</p>'));
    }
    if ($new === 'rto') send_order_mail($o, 'Delivery attempt failed', 'We could not deliver your order and it is being returned to AASMA. If you still want it, please contact us or place a new order.');
}

/**
 * E-mail the customer when the parcel reaches a new stage: picked up -> in transit -> out for delivery -> delivered.
 * Only the furthest stage reached is mailed (never a burst of old ones), and each stage is mailed at most once per order.
 */
function notify_tracking_milestone(int $orderId, string $courierStatus, string $statusType, array $scans): void {
    $texts = [strtolower($courierStatus)];
    foreach ($scans as $sc) $texts[] = strtolower((string) ($sc['status'] ?? ''));
    $has = function (array $needles) use ($texts): bool {
        foreach ($texts as $t) foreach ($needles as $n) if ($t !== '' && strpos($t, $n) !== false) return true;
        return false;
    };
    $reached = [
        'picked_up' => $has(['picked up', 'pickup done']),
        'in_transit' => $has(['in transit', 'reached at']),
        'out_for_delivery' => $has(['out for delivery', 'dispatched']),
        'delivered' => $statusType === 'DL' || strtolower($courierStatus) === 'delivered',
    ];
    $copy = [
        'picked_up' => ['Order picked up', 'Good news - your order has been picked up by Delhivery and is on its way.'],
        'in_transit' => ['Order in transit', 'Your order is in transit and moving towards your city.'],
        'out_for_delivery' => ['Out for delivery', 'Your order is out for delivery today. Please keep your phone handy.'],
        'delivered' => ['Order delivered', 'Your order has been delivered. We hope you love it! You can return it within the return window if it is not right.'],
    ];
    $top = null;
    foreach (array_keys($copy) as $k) if ($reached[$k]) $top = $k; // furthest stage reached
    if ($top === null) return;
    $o = row('SELECT * FROM orders WHERE id = ?', [$orderId]);
    if (!$o || $o['status'] === 'cancelled') return;
    $isNew = false;
    foreach (array_keys($copy) as $k) { // claim every stage up to the furthest one so older ones are never mailed later
        $ins = q('INSERT IGNORE INTO webhook_events (source, event_id) VALUES (?,?)', ['notify', $orderId . ':' . $k])->rowCount();
        if ($k === $top) { if ($ins === 1) $isNew = true; break; }
    }
    if ($isNew) send_order_mail($o, $copy[$top][0], $copy[$top][1]);
}

function sync_order_tracking(int $orderId): ?string {
    $s = row("SELECT waybill FROM shipments WHERE order_id = ? AND status = 'created'", [$orderId]);
    if (!$s || !$s['waybill']) return null;
    $t = dlv_track($s['waybill']);
    if (!$t) return null;
    // Delhivery does not always use the word "Cancelled" as the main status: also look at its instruction text and the newest scan
    $st = $t['status'];
    $latest = strtolower(($t['scans'][0]['status'] ?? '') . ' ' . ($t['scans'][0]['detail'] ?? '') . ' ' . ($t['instructions'] ?? ''));
    if (stripos($st, 'cancel') === false && strpos($latest, 'cancel') !== false && strpos($latest, 'reschedul') === false) $st = 'Cancelled';
    apply_tracking($orderId, $st, $t['status_type'], $t['scans']);
    return $st . ' [type ' . ($t['status_type'] ?: '-') . ', code ' . ($t['status_code'] ?: ($t['scans'][0]['code'] ?? '-')) . ']' . (($t['instructions'] ?? '') !== '' ? ' - ' . $t['instructions'] : '');
}

/**
 * Someone refunded a captured payment straight from the Razorpay dashboard. Keep AASMA in step: mark the payment refunded and, if the whole
 * amount went back and the parcel has not left yet, cancel the order too (stock back, wallet back, customer emailed).
 */
function handle_external_refund(string $paymentId, int $refundPaise): void {
    $p = row('SELECT * FROM payments WHERE rzp_payment_id = ?', [$paymentId]);
    if (!$p || $p['status'] !== 'captured') return;
    $o = row('SELECT * FROM orders WHERE id = ?', [$p['order_id']]);
    if (!$o) return;
    $full = $refundPaise >= (int) $p['amount'];
    if (!$full) { order_event((int) $o['id'], 'refund_processed', 'A partial refund of ' . money($refundPaise) . ' was issued to your original payment method', 'razorpay'); return; }
    q("UPDATE payments SET status = 'refunded' WHERE id = ? AND status = 'captured'", [$p['id']]);
    if (in_array($o['status'], ['confirmed', 'packed'], true) && $o['payment_status'] === 'paid') {
        try { cancel_paid_order((int) $o['id'], 'admin', 'refunded by AASMA'); } catch (Throwable $e) { error_log('[asma] cancel after dashboard refund: ' . $e->getMessage()); }
    }
    q("UPDATE orders SET payment_status = 'refunded' WHERE id = ? AND payment_status IN ('paid','refund_pending')", [$o['id']]);
    if ($o['status'] !== 'cancelled') order_event((int) $o['id'], 'refunded', 'Refund of ' . money($refundPaise) . ' issued to your original payment method', 'razorpay'); // (our own refunds already logged theirs)
}

/* ======================= EXPIRY / CANCEL / REFUND ======================= */

function release_stock(int $orderId): void {
    tx(function () use ($orderId) {
        $o = row('SELECT stock_released FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if (!$o || $o['stock_released']) return;
        foreach (rows('SELECT variant_id, qty FROM order_items WHERE order_id = ?', [$orderId]) as $i)
            q('UPDATE product_variants SET stock = stock + ? WHERE id = ?', [$i['qty'], $i['variant_id']]);
        q('UPDATE orders SET stock_released = 1 WHERE id = ?', [$orderId]);
    });
}

/**
 * For an unpaid order: ask Razorpay whether money actually arrived (webhook may be delayed). If yes, confirm it;
 * otherwise (when expired or $force) cancel it and release the stock.
 */
function reconcile_pending_order(int $orderId, bool $force = false, bool $skipRzp = false): void {
    $o = row("SELECT * FROM orders WHERE id = ? AND status = 'pending_payment'", [$orderId]);
    if (!$o) return;
    if (!$force && strtotime($o['expires_at'] . ' UTC') > time()) return;

    if ($o['rzp_order_id'] && !$skipRzp) {
        $r = rzp_call('GET', '/orders/' . rawurlencode($o['rzp_order_id']) . '/payments');
        foreach (($r['data']['items'] ?? []) as $p) {
            if (($p['status'] ?? '') === 'authorized') $p = rzp_capture_if_authorized($p);
            if (($p['status'] ?? '') === 'captured') {
                $res = mark_paid($o['rzp_order_id'], $p['id'], (int) $p['amount'], $p['method'] ?? null, 'razorpay');
                if ($res['result'] === 'paid') post_payment_tasks($orderId);
                return;
            }
        }
    }
    $changed = q("UPDATE orders SET status = 'cancelled', payment_status = 'failed' WHERE id = ? AND status = 'pending_payment'", [$orderId])->rowCount();
    if ($changed) { release_stock($orderId); refund_wallet_for_order($orderId); order_event($orderId, 'cancelled', 'Payment not completed. Order cancelled'); }
}

function cancel_paid_order(int $orderId, string $actor, string $reason): void {
    $o = tx(function () use ($orderId) {
        $o = row('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if (!$o || !in_array($o['payment_status'], ['paid', 'cod_pending'], true) || !in_array($o['status'], ['confirmed', 'packed'], true)) fail('This order can no longer be cancelled', 409);
        q("UPDATE orders SET status = 'cancelled', payment_status = ? WHERE id = ?", [$o['payment_method'] === 'cod' ? 'cod_cancelled' : 'refund_pending', $orderId]);
        return $o;
    });
    $s = row('SELECT * FROM shipments WHERE order_id = ?', [$orderId]);
    if ($s && $s['waybill']) dlv_cancel($s['waybill']);
    q("UPDATE shipments SET status = 'failed', last_error = 'order cancelled' WHERE order_id = ? AND status <> 'created'", [$orderId]);
    release_stock($orderId);
    refund_wallet_for_order($orderId);
    // give a single-use coupon back: a cancelled order must not use up the customer's coupon
    if (q('DELETE FROM coupon_usages WHERE order_id = ?', [$orderId])->rowCount() > 0 && $o['coupon_id']) q('UPDATE coupons SET used_count = GREATEST(0, used_count - 1) WHERE id = ?', [$o['coupon_id']]);
    order_event($orderId, 'cancelled', "Order cancelled ($reason)", $actor === 'admin' ? 'admin' : 'system');
    send_order_mail($o, 'Order cancelled', 'Your order has been cancelled' . ($actor === 'admin' ? ' by AASMA' : '') . '.' . ((int) $o['wallet_used'] > 0 ? ' ' . money((int) $o['wallet_used']) . ' has been returned to your AASMA wallet.' : '')
        . ($o['payment_method'] !== 'cod' && (int) $o['total'] - (int) $o['wallet_used'] > 0 ? ' Your payment will be refunded to the original payment method in 5-7 working days.' : ''));
    if ($o['payment_method'] !== 'cod') refund_order($orderId, $actor); // COD: nothing was collected, so nothing to refund
}

function refund_order(int $orderId, string $actor = 'admin'): bool {
    $p = row("SELECT * FROM payments WHERE order_id = ? AND status = 'captured' AND note IS NULL ORDER BY id LIMIT 1", [$orderId]);
    if (!$p) {
        if ((int) val('SELECT wallet_used FROM orders WHERE id = ?', [$orderId]) > 0 && !val('SELECT 1 FROM payments WHERE order_id = ?', [$orderId])) { // paid entirely from the wallet, which was already credited back
            q("UPDATE orders SET payment_status = 'refunded' WHERE id = ?", [$orderId]);
            return true;
        }
        return false;
    }
    $r = rzp_refund($p['rzp_payment_id'], (int) $p['amount'], 'order cancelled', 'rf_' . substr($p['rzp_payment_id'], -20));
    if (!$r) return false;
    q("UPDATE payments SET status = 'refunded', rzp_refund_id = ? WHERE id = ?", [$r['id'] ?? null, $p['id']]);
    q("UPDATE orders SET payment_status = 'refunded' WHERE id = ?", [$orderId]);
    order_event($orderId, 'refunded', 'Refund of ' . money((int) $p['amount']) . ' initiated to your original payment method', $actor === 'admin' ? 'admin' : 'razorpay');
    $o = row('SELECT * FROM orders WHERE id = ?', [$orderId]);
    send_order_mail($o, 'Refund initiated', 'Your refund has been initiated and will reach your account in 5-7 working days.');
    return true;
}
