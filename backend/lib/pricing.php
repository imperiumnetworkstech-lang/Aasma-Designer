<?php
declare(strict_types=1);

/**
 * Server-side pricing. The client NEVER sends prices: only variant ids, quantities and a coupon code.
 * Everything is recomputed from the database here, both for display and at order creation.
 */
function cod_info(): array {
    return ['enabled' => setting('cod_enabled', '1') === '1', 'fee' => (int) setting('cod_fee', '0'), 'max' => (int) setting('cod_max_amount', '500000')];
}
const MAX_QTY_PER_LINE = 5;
const MAX_LINES = 20;

function price_cart(array $items, ?string $couponCode, ?int $userId, bool $forUpdate = false): array {
    if (!$items) return ['lines' => [], 'subtotal' => 0, 'mrp_total' => 0, 'discount' => 0, 'shipping_fee' => 0, 'total' => 0, 'coupon' => null, 'coupon_error' => null, 'issues' => [], 'cod' => cod_info()];
    if (count($items) > MAX_LINES) fail('Too many items in bag', 422);

    // merge duplicate variants
    $merged = [];
    foreach ($items as $it) {
        $vid = (int) ($it['variant_id'] ?? 0); $qty = (int) ($it['qty'] ?? 0);
        if ($vid <= 0 || $qty <= 0) continue;
        $merged[$vid] = min(MAX_QTY_PER_LINE, ($merged[$vid] ?? 0) + $qty);
    }
    $lines = []; $issues = []; $subtotal = 0; $mrpTotal = 0;
    foreach ($merged as $vid => $qty) {
        $r = row('SELECT v.id variant_id, v.size, v.sleeve, v.stock, p.id product_id, p.title, p.brand, p.color, p.slug, p.mrp, p.price, p.is_active,
                         (SELECT url FROM product_images WHERE product_id = p.id ORDER BY sort_order, id LIMIT 1) image
                  FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$vid]);
        if (!$r || !$r['is_active']) { $issues[] = ['variant_id' => $vid, 'issue' => 'unavailable']; continue; }
        $r['stock'] = (int) $r['stock'];
        if ($r['stock'] <= 0) { $issues[] = ['variant_id' => $vid, 'issue' => 'out_of_stock']; $r['qty'] = $qty; $r['available'] = false; }
        elseif ($qty > $r['stock']) { $issues[] = ['variant_id' => $vid, 'issue' => 'low_stock', 'stock' => $r['stock']]; $qty = $r['stock']; $r['qty'] = $qty; $r['available'] = true; }
        else { $r['qty'] = $qty; $r['available'] = true; }
        foreach (['mrp', 'price', 'qty', 'variant_id', 'product_id'] as $k) $r[$k] = (int) $r[$k];
        unset($r['is_active']);
        if ($r['available']) { $subtotal += $r['price'] * $r['qty']; $mrpTotal += $r['mrp'] * $r['qty']; }
        $lines[] = $r;
    }

    $coupon = null; $couponError = null; $discount = 0;
    if ($couponCode !== null && $couponCode !== '') {
        $res = evaluate_coupon($couponCode, $subtotal, $userId);
        if ($res['error']) $couponError = $res['error']; else { $coupon = $res['coupon']; $discount = $res['discount']; }
    }
    $afterDiscount = $subtotal - $discount;
    $freeMin = (int) setting('free_shipping_min', '79900');
    $shipping = ($subtotal === 0 || $afterDiscount >= $freeMin) ? 0 : (int) setting('shipping_fee', '9900');

    return [
        'lines' => $lines, 'mrp_total' => $mrpTotal, 'subtotal' => $subtotal, 'discount' => $discount,
        'shipping_fee' => $shipping, 'total' => $afterDiscount + $shipping,
        'coupon' => $coupon ? ['id' => (int) $coupon['id'], 'code' => $coupon['code'], 'title' => $coupon['title']] : null,
        'coupon_error' => $couponError, 'issues' => $issues,
        'free_shipping_min' => $freeMin, 'cod' => cod_info(),
    ];
}

function evaluate_coupon(string $code, int $subtotal, ?int $userId): array {
    $c = row('SELECT * FROM coupons WHERE code = ?', [strtoupper(trim($code))]);
    $err = fn(string $m) => ['error' => $m, 'coupon' => null, 'discount' => 0];
    if (!$c || !$c['is_active']) return $err('Invalid coupon code');
    $nowTs = time();
    if ($c['starts_at'] && strtotime($c['starts_at'] . ' UTC') > $nowTs) return $err('This coupon is not active yet');
    if ($c['ends_at'] && strtotime($c['ends_at'] . ' UTC') < $nowTs) return $err('This coupon has expired');
    if ($subtotal < (int) $c['min_order']) return $err('Add items worth ' . money((int) $c['min_order']) . ' or more to use this coupon');
    if ($c['usage_limit'] !== null && (int) $c['used_count'] >= (int) $c['usage_limit']) return $err('This coupon has reached its usage limit');
    if ($userId) {
        $used = (int) val('SELECT COUNT(*) FROM coupon_usages WHERE coupon_id = ? AND user_id = ?', [$c['id'], $userId]);
        if ($used >= (int) $c['per_user_limit']) return $err('You have already used this coupon');
        if ($c['first_order_only'] && (int) val("SELECT COUNT(*) FROM orders WHERE user_id = ? AND payment_status IN ('paid','cod_pending','cod_collected')", [$userId]) > 0)
            return $err('This coupon is valid on your first order only');
    } // guests can preview; the real checks re-run with the user id at checkout
    $d = $c['type'] === 'percent' ? intdiv($subtotal * (int) $c['value'], 100) : (int) $c['value'];
    if ($c['type'] === 'percent' && $c['max_discount'] !== null) $d = min($d, (int) $c['max_discount']);
    $d = min($d, max(0, $subtotal - 100)); // an order can never drop below Rs 1 (the payment gateway minimum), even with a 100% coupon
    return ['error' => null, 'coupon' => $c, 'discount' => $d];
}
