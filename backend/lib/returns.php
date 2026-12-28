<?php
declare(strict_types=1);

/* ======================= RETURNS (customer return request -> Delhivery reverse pickup -> AASMA warehouse) ======================= */

const RETURN_REASONS = ['Size too small', 'Size too large', 'Product is damaged or defective', 'Wrong item received', 'Quality not as expected', 'Does not match the photos or description', 'Changed my mind'];
const RETURN_ACTIVE = ['requested', 'pickup_scheduled', 'picked_up', 'in_transit', 'received', 'refunded']; // statuses that "use up" the item quantity

function return_window_days(): int { return max(0, (int) setting('return_window_days', '7')); }

/** Return window state for an order. The clock starts at delivery (orders.delivered_at). */
function return_window(array $o): array {
    $days = return_window_days();
    if ($o['status'] !== 'delivered' || empty($o['delivered_at'])) return ['days' => $days, 'open' => false, 'deadline' => null, 'seconds_left' => 0];
    $deadline = strtotime($o['delivered_at'] . ' UTC') + $days * 86400;
    return ['days' => $days, 'open' => $days > 0 && $deadline > time(), 'deadline' => gmdate('Y-m-d H:i:s', $deadline), 'seconds_left' => max(0, $deadline - time())];
}

/** Items (and how many of each) the customer can still return. */
function returnable_items(int $orderId): array {
    $items = rows('SELECT oi.id, oi.product_id, oi.title, oi.brand, oi.size, oi.color, oi.image, oi.price, oi.qty,
            COALESCE((SELECT SUM(ri.qty) FROM return_items ri JOIN returns r ON r.id = ri.return_id WHERE ri.order_item_id = oi.id AND r.status IN (\'' . implode("','", RETURN_ACTIVE) . '\')), 0) AS returned
        FROM order_items oi WHERE oi.order_id = ?', [$orderId]);
    foreach ($items as &$i) { $i['id'] = (int) $i['id']; $i['qty_left'] = max(0, (int) $i['qty'] - (int) $i['returned']); }
    return $items;
}

function return_track_url(?string $wb): ?string { return $wb ? 'https://www.delhivery.com/track-v2/package/' . $wb : null; }

function return_view(array $r): array {
    $its = rows('SELECT ri.order_item_id, ri.qty, oi.title, oi.size, oi.image FROM return_items ri JOIN order_items oi ON oi.id = ri.order_item_id WHERE ri.return_id = ?', [$r['id']]);
    return ['id' => (int) $r['id'], 'status' => $r['status'], 'resolution' => $r['resolution'], 'upi_id' => dec($r['upi_id']), 'reason' => $r['reason'], 'comment' => $r['comment'], 'created_at' => $r['created_at'], 'received_at' => $r['received_at'],
        'waybill' => $r['waybill'], 'track_url' => return_track_url($r['waybill']), 'courier_status' => $r['courier_status'], 'refund_amount' => (int) $r['refund_amount'], 'last_error' => $r['last_error'],
        'can_cancel' => in_array($r['status'], ['requested', 'pickup_scheduled'], true),
        'pickup' => ['name' => $r['pk_name'], 'phone' => $r['pk_phone'], 'line1' => $r['pk_line1'], 'line2' => $r['pk_line2'], 'city' => $r['pk_city'], 'state' => $r['pk_state'], 'pincode' => $r['pk_pincode']],
        'items' => $its];
}

function create_return(array $user, string $orderNo, array $reqItems, string $reason, ?string $comment, ?int $addressId, string $resolution = 'wallet', ?string $upiId = null): array {
    if (!in_array($reason, RETURN_REASONS, true)) fail('Please choose a reason for the return', 422);
    if (!in_array($resolution, ['wallet', 'upi'], true)) fail('Please choose how you want your refund', 422);
    if ($resolution === 'upi') {
        if (!$upiId || !preg_match('/^[A-Za-z0-9._\-]{2,64}@[A-Za-z][A-Za-z0-9]{1,30}$/', $upiId)) fail('Please enter a valid UPI ID, for example name@okaxis', 422);
    } else $upiId = null;
    $o0 = row('SELECT id FROM orders WHERE order_no = ? AND user_id = ?', [$orderNo, $user['id']]);
    if (!$o0) fail('Order not found', 404);

    // pickup address: the delivery address of the order unless the customer picked another saved address
    if ($addressId) {
        $a = row('SELECT * FROM addresses WHERE id = ? AND user_id = ? AND is_deleted = 0', [$addressId, $user['id']]);
        if (!$a) fail('Please choose a valid pickup address', 422);
        $pk = ['name' => $a['name'], 'phone' => $a['phone'], 'pincode' => $a['pincode'], 'line1' => $a['line1'], 'line2' => $a['line2'], 'city' => $a['city'], 'state' => $a['state']];
    } else {
        $o = row('SELECT * FROM orders WHERE id = ?', [$o0['id']]);
        $pk = ['name' => $o['ship_name'], 'phone' => $o['ship_phone'], 'pincode' => $o['ship_pincode'], 'line1' => $o['ship_line1'], 'line2' => $o['ship_line2'], 'city' => $o['ship_city'], 'state' => $o['ship_state']];
    }
    $svc = dlv_check_pincode($pk['pincode']);
    if ($svc['serviceable'] === false) fail('Sorry, pickup is not available from pincode ' . $pk['pincode'] . '. Please choose another address.', 422);

    $retId = tx(function () use ($o0, $user, $reqItems, $reason, $comment, $pk, $resolution, $upiId) {
        $o = row('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$o0['id']]);
        if ($o['status'] !== 'delivered') fail('Only delivered orders can be returned', 409);
        $win = return_window($o);
        if (!$win['open']) fail('The ' . $win['days'] . '-day return window for this order has closed', 409);

        $avail = []; foreach (returnable_items((int) $o['id']) as $i) $avail[$i['id']] = $i;
        $picked = []; $refund = 0;
        foreach ($reqItems as $ri) {
            $iid = (int) ($ri['order_item_id'] ?? 0); $qty = (int) ($ri['qty'] ?? 0);
            if ($qty < 1) continue;
            if (!isset($avail[$iid])) fail('Invalid item selected', 422);
            if ($qty > $avail[$iid]['qty_left']) fail('You can return at most ' . $avail[$iid]['qty_left'] . ' of ' . $avail[$iid]['title'], 409);
            $picked[$iid] = ($picked[$iid] ?? 0) + $qty; $refund += (int) $avail[$iid]['price'] * $qty;
        }
        if (!$picked) fail('Select at least one item to return', 422);
        if ((int) $o['subtotal'] > 0 && (int) $o['discount'] > 0) $refund = (int) round($refund * ((int) $o['subtotal'] - (int) $o['discount']) / (int) $o['subtotal']); // customer only paid the discounted price
        $refund = min($refund, (int) $o['total']); // suggested amount; admin confirms the final figure

        q('INSERT INTO returns (order_id, user_id, status, reason, comment, resolution, upi_id, pk_name, pk_phone, pk_pincode, pk_line1, pk_line2, pk_city, pk_state, refund_amount, next_attempt_at)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [$o['id'], $user['id'], 'requested', $reason, $comment, $resolution, enc($upiId), $pk['name'], $pk['phone'], $pk['pincode'], $pk['line1'], $pk['line2'], $pk['city'], $pk['state'], $refund, now()]);
        $rid = insert_id();
        foreach ($picked as $iid => $qty) q('INSERT INTO return_items (return_id, order_item_id, qty) VALUES (?,?,?)', [$rid, $iid, $qty]);
        order_event((int) $o['id'], 'return', 'Return requested for ' . array_sum($picked) . ' item(s): ' . $reason, 'system');
        return $rid;
    });
    after_response(function () use ($retId) { book_return_pickup($retId); notify_support_new_return($retId); });
    return ['id' => $retId];
}

/** Ask Delhivery to collect the parcel. Claimed atomically so cron + request can never double-book. */
function book_return_pickup(int $retId): void {
    $claimed = q("UPDATE returns SET attempts = attempts + 1, next_attempt_at = ? WHERE id = ? AND status = 'requested' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())",
        [in_minutes(5), $retId])->rowCount();
    if ($claimed !== 1) return;
    $r = row('SELECT * FROM returns WHERE id = ?', [$retId]);
    $o = row('SELECT * FROM orders WHERE id = ?', [$r['order_id']]);
    $items = rows('SELECT oi.title, oi.size, oi.price, ri.qty, p.weight_grams FROM return_items ri JOIN order_items oi ON oi.id = ri.order_item_id JOIN products p ON p.id = oi.product_id WHERE ri.return_id = ?', [$retId]);
    $res = dlv_create_return($o, $r, $items);

    if (isset($res['waybill'])) {
        q("UPDATE returns SET status = 'pickup_scheduled', waybill = ?, last_error = NULL, courier_status = 'Manifested' WHERE id = ?", [$res['waybill'], $retId]);
        order_event((int) $o['id'], 'return', 'Return pickup booked with Delhivery (AWB ' . $res['waybill'] . '). They will collect from ' . $r['pk_city'] . ' and bring it back to AASMA', 'delhivery');
        send_order_mail($o, 'Return pickup scheduled', 'Your return pickup has been booked with Delhivery (AWB ' . $res['waybill'] . '). Please pack the item(s) with tags and keep them ready - the courier will collect them from ' . $r['pk_line1'] . ', ' . $r['pk_city'] . '.');
        return;
    }
    $retry = ($res['retry'] ?? false) && (int) $r['attempts'] < 8;
    $delay = min(240, 5 * (2 ** (int) $r['attempts']));
    q('UPDATE returns SET status = ?, last_error = ?, next_attempt_at = ? WHERE id = ?', [$retry ? 'requested' : 'failed', $res['error'] ?? 'unknown', in_minutes($delay), $retId]);
    if (!$retry) {
        error_log("[asma] Delhivery return pickup FAILED for order {$o['order_no']}: " . ($res['error'] ?? ''));
        order_event((int) $o['id'], 'return', 'We could not book the return pickup automatically. Our team will arrange it and contact you', 'system');
    }
}

/** Apply a Delhivery tracking update to a return. Status only moves forward. */
function sync_return_tracking(int $retId): void {
    $r = row('SELECT * FROM returns WHERE id = ?', [$retId]);
    if (!$r || !$r['waybill'] || !in_array($r['status'], ['pickup_scheduled', 'picked_up', 'in_transit'], true)) return;
    $t = dlv_track($r['waybill']);
    if (!$t) return;
    $rank = ['requested' => 0, 'pickup_scheduled' => 1, 'picked_up' => 2, 'in_transit' => 3, 'received' => 4];
    foreach (array_reverse($t['scans']) as $sc) { // oldest first, de-duplicated
        if (empty($sc['time']) || $sc['status'] === '') continue;
        $at = gmdate('Y-m-d H:i:s', (int) strtotime($sc['time'] . ' Asia/Kolkata'));
        $msg = mb_substr('Return: ' . $sc['status'] . ($sc['detail'] ? ' - ' . $sc['detail'] : ''), 0, 255);
        if (val('SELECT 1 FROM order_events WHERE order_id = ? AND occurred_at = ? AND message = ?', [$r['order_id'], $at, $msg])) continue;
        order_event((int) $r['order_id'], 'return', $msg, 'delhivery', $sc['location'] ?: null, $at);
    }
    q('UPDATE returns SET courier_status = ?, last_synced_at = ? WHERE id = ?', [$t['status'], now(), $retId]);
    $new = dlv_map_return_status($t['status'], $t['status_type']);
    if (!$new) return;
    if ($new === 'cancelled') { // Delhivery cancelled the pickup (e.g. customer unreachable): let ops follow up
        q("UPDATE returns SET status = 'failed', last_error = ? WHERE id = ?", ['Delhivery cancelled/closed the pickup (' . $t['status'] . ')', $retId]);
        return;
    }
    if (($rank[$new] ?? 0) <= ($rank[$r['status']] ?? 0)) return;
    $o = row('SELECT * FROM orders WHERE id = ?', [$r['order_id']]);
    if ($new === 'received') {
        q("UPDATE returns SET status = 'received', received_at = ? WHERE id = ? AND status <> 'received'", [now(), $retId]);
        order_event((int) $o['id'], 'return', 'Return received at the AASMA warehouse. Your refund will be processed after a quick quality check', 'delhivery');
        send_order_mail($o, 'Return received', 'We have received your returned item(s). Your refund will be processed after a quick quality check.');
        mark_order_returned_if_complete((int) $o['id']);
        return;
    }
    q('UPDATE returns SET status = ? WHERE id = ?', [$new, $retId]);
    $labels = ['pickup_scheduled' => 'Return pickup scheduled', 'picked_up' => 'Return picked up from you by Delhivery', 'in_transit' => 'Return is on its way to AASMA'];
    order_event((int) $o['id'], 'return', $labels[$new] ?? $new, 'delhivery');
    if (in_array($new, ['picked_up', 'in_transit'], true)) send_order_mail($o, $labels[$new], $labels[$new] . '. We will email you when it reaches us and again when your refund is processed.');
}

/** If every unit of every item has now come back, the order itself becomes "returned". */
function mark_order_returned_if_complete(int $orderId): void {
    foreach (returnable_items($orderId) as $i) if ($i['qty_left'] > 0) return;
    q("UPDATE orders SET status = 'returned' WHERE id = ? AND status = 'delivered'", [$orderId]);
}

function cancel_return(int $retId, string $actor): void {
    $r = row('SELECT * FROM returns WHERE id = ?', [$retId]);
    if (!$r || !in_array($r['status'], ['requested', 'pickup_scheduled'], true)) fail('This return can no longer be cancelled', 409);
    if ($r['waybill'] && !dlv_cancel($r['waybill'])) fail('Could not cancel the pickup at Delhivery. Please try again in a moment.', 502);
    q("UPDATE returns SET status = 'cancelled' WHERE id = ? AND status IN ('requested','pickup_scheduled')", [$retId]);
    order_event((int) $r['order_id'], 'return', 'Return request cancelled' . ($actor === 'admin' ? ' by AASMA' : ''), $actor === 'admin' ? 'admin' : 'system');
}

/**
 * Admin: items arrived and passed the quality check -> settle the refund the customer chose:
 *  - wallet: credited instantly to the customer's AASMA wallet (store credit, spendable on the next order)
 *  - upi:    AASMA pays the customer's UPI ID by hand, then confirms here (the app records it; it cannot move money itself)
 */
function complete_return_refund(int $retId, int $amountPaise, bool $restock): array {
    $r = row('SELECT * FROM returns WHERE id = ?', [$retId]);
    if (!$r) fail('Not found', 404);
    $o = row('SELECT * FROM orders WHERE id = ?', [$r['order_id']]);
    if ($r['status'] !== 'received') fail('The return must be received at the warehouse before it can be refunded', 409);
    $already = (int) val("SELECT COALESCE(SUM(refund_amount),0) FROM returns WHERE order_id = ? AND status = 'refunded'", [$o['id']]);
    if ($amountPaise < 0 || $already + $amountPaise > (int) $o['total']) fail('Refund amount exceeds what the customer paid for this order', 422);
    if ($r['resolution'] === 'upi') { // real money back to the customer can never exceed the cash they actually paid (the wallet part can only go back to the wallet)
        $cash = (int) $o['total'] - (int) $o['wallet_used'];
        $alreadyUpi = (int) val("SELECT COALESCE(SUM(refund_amount),0) FROM returns WHERE order_id = ? AND status = 'refunded' AND resolution = 'upi'", [$o['id']]);
        if ($alreadyUpi + $amountPaise > $cash) fail('UPI refund cannot exceed the cash the customer paid (' . money(max(0, $cash - $alreadyUpi)) . ' left). Part of this order was paid from their wallet, so ask them to take wallet credit instead.', 422);
    }

    tx(function () use ($retId, $amountPaise, $r, $o) { // status change and wallet credit succeed or fail together
        $claimed = q("UPDATE returns SET status = 'refunded', refund_amount = ? WHERE id = ? AND status = 'received'", [$amountPaise, $retId])->rowCount();
        if ($claimed !== 1) fail('This return was already refunded', 409);
        if ($r['resolution'] === 'wallet' && $amountPaise > 0)
            wallet_apply((int) $o['user_id'], $amountPaise, 'return_credit', 'Return of order ' . $o['order_no'], 'ret:' . $retId, (int) $o['id'], $retId);
    });

    if ($already + $amountPaise >= (int) $o['total']) q("UPDATE orders SET payment_status = 'refunded' WHERE id = ? AND payment_method = 'online'", [$o['id']]);
    if ($restock) foreach (rows('SELECT oi.variant_id, ri.qty FROM return_items ri JOIN order_items oi ON oi.id = ri.order_item_id WHERE ri.return_id = ?', [$retId]) as $i)
        q('UPDATE product_variants SET stock = stock + ? WHERE id = ?', [$i['qty'], $i['variant_id']]);
    $viaUpi = $r['resolution'] === 'upi';
    $upiPlain = dec($r['upi_id']);
    $msg = $viaUpi ? 'Refund of ' . money($amountPaise) . ' sent to your UPI ID ' . mask_upi($upiPlain) : money($amountPaise) . ' added to your AASMA wallet. Use it on your next order';
    order_event((int) $o['id'], 'refunded', $msg, 'admin');
    send_order_mail($o, $viaUpi ? 'Refund sent to your UPI' : 'Refund added to your wallet',
        $viaUpi ? 'We have sent ' . money($amountPaise) . ' to your UPI ID ' . mask_upi($upiPlain) . '. It should reflect in your account shortly.'
                : money($amountPaise) . ' has been added to your AASMA wallet. It will be applied automatically when you choose "Use wallet balance" at checkout.');
    return ['manual' => $viaUpi, 'upi_id' => $upiPlain];
}

/** Tell the shop owner a customer asked for a return (support e-mail from Admin > Settings, else MAIL_FROM). */
function notify_support_new_return(int $retId): void {
    $r = row('SELECT * FROM returns WHERE id = ?', [$retId]);
    if (!$r) return;
    $o = row('SELECT * FROM orders WHERE id = ?', [$r['order_id']]);
    $to = (string) (setting('support_email', '') ?: env('MAIL_FROM', ''));
    if ($to === '') return;
    $its = rows('SELECT ri.qty, oi.title, oi.size FROM return_items ri JOIN order_items oi ON oi.id = ri.order_item_id WHERE ri.return_id = ?', [$retId]);
    $h = fn($s) => htmlspecialchars((string) $s);
    $list = implode('', array_map(fn($i) => '<li>' . $h($i['title']) . ' (' . $h($i['size']) . ') x ' . (int) $i['qty'] . '</li>', $its));
    $link = rtrim((string) env('APP_URL', ''), '/') . '/admin/orders/' . $o['order_no'];
    send_mail($to, 'New return request: order ' . $o['order_no'], mail_layout('New return request',
        '<p>Customer <b>' . $h($o['ship_name']) . '</b> requested a return for order <b>' . $h($o['order_no']) . '</b>.</p><ul>' . $list . '</ul>'
        . '<p>Reason: ' . $h($r['reason']) . ($r['comment'] ? ' - ' . $h($r['comment']) : '') . '</p>'
        . '<p>Pickup from: ' . $h($r['pk_line1']) . ', ' . $h($r['pk_city']) . ' - ' . $h($r['pk_pincode']) . '</p>'
        . '<p>Delhivery pickup is booked automatically. <a href="' . $h($link) . '">Open the order</a> to follow it or approve the refund after the item arrives.</p>'));
}
