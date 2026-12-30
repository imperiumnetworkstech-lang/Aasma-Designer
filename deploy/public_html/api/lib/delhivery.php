<?php
declare(strict_types=1);

function dlv_base(): string {
    return env('DELHIVERY_ENV', 'production') === 'staging' ? 'https://staging-express.delhivery.com' : 'https://track.delhivery.com';
}
function dlv_headers(): array { return ['Authorization: Token ' . env('DELHIVERY_TOKEN'), 'Accept: application/json']; }

/** Delhivery's state code -> the state name used on addresses (null when unknown: the customer is asked instead). */
function state_name(string $code): ?string {
    return ['AP' => 'Andhra Pradesh', 'AR' => 'Arunachal Pradesh', 'AS' => 'Assam', 'BR' => 'Bihar', 'CG' => 'Chhattisgarh', 'CT' => 'Chhattisgarh', 'GA' => 'Goa', 'GJ' => 'Gujarat',
        'HR' => 'Haryana', 'HP' => 'Himachal Pradesh', 'JH' => 'Jharkhand', 'KA' => 'Karnataka', 'KL' => 'Kerala', 'MP' => 'Madhya Pradesh', 'MH' => 'Maharashtra', 'MN' => 'Manipur',
        'ML' => 'Meghalaya', 'MZ' => 'Mizoram', 'NL' => 'Nagaland', 'OR' => 'Odisha', 'OD' => 'Odisha', 'PB' => 'Punjab', 'RJ' => 'Rajasthan', 'SK' => 'Sikkim', 'TN' => 'Tamil Nadu',
        'TS' => 'Telangana', 'TG' => 'Telangana', 'TR' => 'Tripura', 'UP' => 'Uttar Pradesh', 'UK' => 'Uttarakhand', 'UT' => 'Uttarakhand', 'UA' => 'Uttarakhand', 'WB' => 'West Bengal',
        'DL' => 'Delhi', 'JK' => 'Jammu and Kashmir', 'LA' => 'Ladakh', 'CH' => 'Chandigarh', 'PY' => 'Puducherry', 'AN' => 'Andaman and Nicobar Islands',
        'DN' => 'Dadra and Nagar Haveli and Daman and Diu', 'DD' => 'Dadra and Nagar Haveli and Daman and Diu', 'DH' => 'Dadra and Nagar Haveli and Daman and Diu', 'LD' => 'Lakshadweep'][strtoupper(trim($code))] ?? null;
}

/** Is the pincode serviceable (prepaid) by Delhivery? Cached for 12h in the settings-like table via file cache. */
function dlv_check_pincode(string $pin): array {
    if (!preg_match('/^[1-9]\d{5}$/', $pin)) return ['serviceable' => false, 'message' => 'Enter a valid 6-digit pincode'];
    if (env('DELHIVERY_STUB') === '1') return ['serviceable' => true, 'cod' => true, 'city' => 'Test City', 'state' => 'TS', 'state_name' => 'Telangana', 'message' => 'Delivery available']; // local testing only
    $r = http_json('GET', dlv_base() . '/c/api/pin-codes/json/?filter_codes=' . $pin, ['headers' => dlv_headers(), 'timeout' => 10]);
    if (!$r['ok']) { error_log('[asma] Delhivery pincode check failed: HTTP ' . $r['status'] . ' ' . ($r['error'] ?? '') . ' ' . substr((string) $r['raw'], 0, 200)); return ['serviceable' => null, 'cod' => null, 'message' => 'Could not verify pincode right now']; }
    $pc = $r['data']['delivery_codes'][0]['postal_code'] ?? null;
    if (!$pc) return ['serviceable' => false, 'cod' => false, 'message' => 'Sorry, we do not deliver to this pincode yet'];
    $prepaid = ($pc['pre_paid'] ?? 'N') === 'Y';
    return [
        'serviceable' => $prepaid, 'cod' => ($pc['cod'] ?? 'N') === 'Y', 'city' => $pc['district'] ?? null, 'state' => $pc['state_code'] ?? null, 'state_name' => state_name((string) ($pc['state_code'] ?? '')),
        'message' => $prepaid ? 'Delivery available' : 'Sorry, prepaid delivery is not available for this pincode',
    ];
}

/**
 * Create the forward shipment. The Delhivery "order" field is our order_no, which Delhivery enforces as unique,
 * so even if our retry runs twice a duplicate parcel cannot be created.
 * Returns ['waybill' => string] or ['error' => string, 'retry' => bool].
 */
function dlv_create_shipment(array $order, array $items): array {
    $qty = array_sum(array_column($items, 'qty'));
    $desc = implode(', ', array_map(fn($i) => $i['title'] . ' (' . $i['size'] . ')', $items));
    $weight = 0;
    foreach ($items as $i) $weight += ((int) ($i['weight_grams'] ?? 500)) * (int) $i['qty'];
    $shipment = [
        'name' => $order['ship_name'],
        'add' => trim($order['ship_line1'] . ' ' . ($order['ship_line2'] ?? '')),
        'pin' => $order['ship_pincode'],
        'city' => $order['ship_city'],
        'state' => $order['ship_state'],
        'country' => 'India',
        'phone' => $order['ship_phone'],
        'order' => $order['order_no'],
        'payment_mode' => ($order['payment_method'] ?? 'online') === 'cod' ? 'COD' : 'Prepaid',
        'cod_amount' => ($order['payment_method'] ?? 'online') === 'cod' ? (string) round(($order['total'] - (int) ($order['wallet_used'] ?? 0)) / 100, 2) : '0',
        'total_amount' => (string) round($order['total'] / 100, 2),
        'order_date' => gmdate('Y-m-d H:i:s'),
        'products_desc' => mb_substr($desc, 0, 200),
        'quantity' => (string) $qty,
        'hsn_code' => '6204',
        'weight' => (string) max(100, $weight),
        'shipping_mode' => 'Surface',
        'address_type' => 'home',
        'seller_name' => env('SELLER_NAME', 'AASMA'),
        'seller_add' => env('SELLER_ADDRESS', ''),
        'seller_inv' => $order['order_no'],
        'return_name' => env('SELLER_NAME', 'AASMA'),
        'return_add' => env('RETURN_ADDRESS', ''),
        'return_pin' => env('RETURN_PIN', ''),
        'return_city' => env('RETURN_CITY', ''),
        'return_state' => env('RETURN_STATE', ''),
        'return_country' => 'India',
        'return_phone' => env('RETURN_PHONE', ''),
        'waybill' => '',
    ];
    $payload = ['shipments' => [$shipment], 'pickup_location' => ['name' => env('DELHIVERY_PICKUP_NAME')]];
    $r = http_json('POST', dlv_base() . '/api/cmu/create.json', [
        'headers' => array_merge(dlv_headers(), ['Content-Type: application/x-www-form-urlencoded']),
        'body' => http_build_query(['format' => 'json', 'data' => json_encode($payload, JSON_UNESCAPED_UNICODE)]),
        'timeout' => 30,
    ]);
    if ($r['status'] === 0) return ['error' => 'Network error: ' . $r['error'], 'retry' => true];
    if ($r['status'] >= 500 || $r['status'] === 429) return ['error' => 'Delhivery ' . $r['status'], 'retry' => true];
    $d = $r['data'] ?? [];
    $pkg = $d['packages'][0] ?? null;
    if ($pkg && !empty($pkg['waybill']) && ($pkg['status'] ?? '') !== 'Fail') return ['waybill' => (string) $pkg['waybill']];

    $remarks = is_array($pkg['remarks'] ?? null) ? implode('; ', $pkg['remarks']) : (string) ($pkg['remarks'] ?? ($d['rmk'] ?? $r['raw']));
    // Duplicate order id => parcel already exists at Delhivery; look the waybill up instead of failing.
    if (stripos($remarks, 'duplicate') !== false || stripos($remarks, 'already') !== false) {
        $wb = dlv_lookup_waybill_by_order($order['order_no']);
        if ($wb) return ['waybill' => $wb];
    }
    return ['error' => mb_substr($remarks, 0, 500), 'retry' => false];
}

function dlv_lookup_waybill_by_order(string $orderNo): ?string {
    $r = http_json('GET', dlv_base() . '/api/v1/packages/json/?ref_ids=' . rawurlencode($orderNo), ['headers' => dlv_headers(), 'timeout' => 15]);
    return $r['data']['ShipmentData'][0]['Shipment']['AWB'] ?? null;
}

/** Track a waybill. Returns ['status' => 'In Transit', 'scans' => [...]] or null. */
function dlv_track(string $waybill): ?array {
    $r = http_json('GET', dlv_base() . '/api/v1/packages/json/?waybill=' . rawurlencode($waybill) . '&verbose=2', ['headers' => dlv_headers(), 'timeout' => 15]);
    $s = $r['data']['ShipmentData'][0]['Shipment'] ?? null;
    if (!$s) return null;
    $scans = [];
    foreach (($s['Scans'] ?? []) as $sc) {
        $d = $sc['ScanDetail'] ?? [];
        $scans[] = ['status' => $d['Scan'] ?? '', 'detail' => $d['Instructions'] ?? '', 'location' => $d['ScannedLocation'] ?? '', 'time' => $d['ScanDateTime'] ?? null, 'code' => $d['StatusCode'] ?? ($d['ScanType'] ?? '')];
    }
    return ['status' => $s['Status']['Status'] ?? '', 'status_type' => $s['Status']['StatusType'] ?? '', 'instructions' => $s['Status']['Instructions'] ?? '', 'status_code' => $s['Status']['StatusCode'] ?? '', 'scans' => $scans];
}

/** Ask Delhivery to send a rider to collect parcels from the pickup location. Returns ['ok' => bool, 'already' => bool, 'error' => string]. */
function dlv_request_pickup(int $count, string $date, string $time): array {
    if (env('DELHIVERY_STUB') === '1') return ['ok' => true];
    $r = http_json('POST', dlv_base() . '/fm/request/new/', [
        'headers' => array_merge(dlv_headers(), ['Content-Type: application/json']),
        'body' => json_encode(['pickup_time' => $time, 'pickup_date' => $date, 'pickup_location' => env('DELHIVERY_PICKUP_NAME'), 'expected_package_count' => $count]),
        'timeout' => 20,
    ]);
    if ($r['status'] === 0) return ['ok' => false, 'error' => 'Network error: ' . $r['error']];
    $d = is_array($r['data']) ? $r['data'] : [];
    if (!empty($d['pickup_id'])) return ['ok' => true, 'id' => (string) $d['pickup_id']];
    $msg = (string) ($d['error'] ?? $d['message'] ?? $d['detail'] ?? $r['raw']);
    if (stripos($msg, 'already') !== false || stripos($msg, 'exist') !== false) return ['ok' => true, 'already' => true]; // a pickup is already booked for that day: the rider will take this parcel too
    error_log('[asma] Delhivery pickup request failed: HTTP ' . $r['status'] . ' ' . substr((string) $r['raw'], 0, 300));
    return ['ok' => false, 'error' => mb_substr($msg !== '' ? $msg : 'Delhivery rejected the pickup request', 0, 300)];
}

/** Cancel an un-picked-up shipment at Delhivery. */
function dlv_cancel(string $waybill): bool {
    $r = http_json('POST', dlv_base() . '/api/p/edit', [
        'headers' => array_merge(dlv_headers(), ['Content-Type: application/json']),
        'body' => json_encode(['waybill' => $waybill, 'cancellation' => 'true']),
    ]);
    return $r['ok'];
}

/** Map Delhivery status text/type to our order status (null = no change). */
function dlv_map_status(string $status, string $type = ''): ?string {
    $s = strtolower($status);
    if ($type === 'DL' || $s === 'delivered') return 'delivered';
    if ($type === 'CN' || strpos($s, 'cancel') !== false) return 'cancelled'; // cancelled in the Delhivery dashboard
    if ($type === 'RT' || strpos($s, 'rto') !== false || strpos($s, 'return') !== false) return 'rto';
    if (strpos($s, 'out for delivery') !== false || $s === 'dispatched') return 'out_for_delivery';
    if (in_array($s, ['manifested', 'not picked', 'picked up'], true)) return $s === 'picked up' ? 'shipped' : 'packed';
    if (in_array($s, ['in transit', 'pending', 'reached at destination hub'], true) || $type === 'UD') return 'shipped';
    return null;
}

/**
 * Book a REVERSE pickup: Delhivery collects from the customer's address and delivers to our registered warehouse
 * (DELHIVERY_PICKUP_NAME). Returns ['waybill' => ...] or ['error' => ..., 'retry' => bool].
 */
function dlv_create_return(array $order, array $ret, array $items): array {
    $qty = array_sum(array_column($items, 'qty'));
    $desc = implode(', ', array_map(fn($i) => $i['title'] . ' (' . $i['size'] . ')', $items));
    $weight = 0; $value = 0;
    foreach ($items as $i) { $weight += ((int) ($i['weight_grams'] ?? 500)) * (int) $i['qty']; $value += (int) $i['price'] * (int) $i['qty']; }
    $refNo = $order['order_no'] . '-R' . $ret['id']; // unique per return => Delhivery rejects duplicates
    $shipment = [
        'name' => $ret['pk_name'],
        'add' => trim($ret['pk_line1'] . ' ' . ($ret['pk_line2'] ?? '')),
        'pin' => $ret['pk_pincode'],
        'city' => $ret['pk_city'],
        'state' => $ret['pk_state'],
        'country' => 'India',
        'phone' => $ret['pk_phone'],
        'order' => $refNo,
        'payment_mode' => 'Pickup',
        'cod_amount' => '0',
        'total_amount' => (string) round($value / 100, 2),
        'order_date' => gmdate('Y-m-d H:i:s'),
        'products_desc' => mb_substr($desc, 0, 200),
        'quantity' => (string) $qty,
        'hsn_code' => '6204',
        'weight' => (string) max(100, $weight),
        'shipping_mode' => 'Surface',
        'address_type' => 'home',
        'seller_name' => env('SELLER_NAME', 'AASMA'),
        'seller_add' => env('SELLER_ADDRESS', ''),
        'seller_inv' => $refNo,
        'return_name' => env('SELLER_NAME', 'AASMA'),
        'return_add' => env('RETURN_ADDRESS', ''),
        'return_pin' => env('RETURN_PIN', ''),
        'return_city' => env('RETURN_CITY', ''),
        'return_state' => env('RETURN_STATE', ''),
        'return_country' => 'India',
        'return_phone' => env('RETURN_PHONE', ''),
        'waybill' => '',
    ];
    // For a reverse (Pickup) shipment the registered warehouse is where the parcel is delivered.
    $payload = ['shipments' => [$shipment], 'pickup_location' => ['name' => env('DELHIVERY_PICKUP_NAME')]];
    $r = http_json('POST', dlv_base() . '/api/cmu/create.json', [
        'headers' => array_merge(dlv_headers(), ['Content-Type: application/x-www-form-urlencoded']),
        'body' => http_build_query(['format' => 'json', 'data' => json_encode($payload, JSON_UNESCAPED_UNICODE)]),
        'timeout' => 30,
    ]);
    if ($r['status'] === 0) return ['error' => 'Network error: ' . $r['error'], 'retry' => true];
    if ($r['status'] >= 500 || $r['status'] === 429) return ['error' => 'Delhivery ' . $r['status'], 'retry' => true];
    $d = $r['data'] ?? [];
    $pkg = $d['packages'][0] ?? null;
    if ($pkg && !empty($pkg['waybill']) && ($pkg['status'] ?? '') !== 'Fail') return ['waybill' => (string) $pkg['waybill']];
    $remarks = is_array($pkg['remarks'] ?? null) ? implode('; ', $pkg['remarks']) : (string) ($pkg['remarks'] ?? ($d['rmk'] ?? $r['raw']));
    if (stripos($remarks, 'duplicate') !== false || stripos($remarks, 'already') !== false) {
        $wb = dlv_lookup_waybill_by_order($refNo);
        if ($wb) return ['waybill' => $wb];
    }
    return ['error' => mb_substr($remarks, 0, 500), 'retry' => false];
}

/** Map a Delhivery status on a REVERSE shipment to our return status (null = no change). */
function dlv_map_return_status(string $status, string $type = ''): ?string {
    $s = strtolower($status);
    if ($type === 'DL' || $s === 'delivered') return 'received';
    if ($type === 'CN' || strpos($s, 'cancel') !== false) return 'cancelled';
    if (strpos($s, 'picked up') !== false || strpos($s, 'pickup done') !== false || $type === 'PU') return 'picked_up';
    if (in_array($s, ['in transit', 'dispatched', 'pending', 'reached at destination hub'], true) || strpos($s, 'transit') !== false) return 'in_transit';
    if (in_array($s, ['manifested', 'open', 'scheduled', 'pickup scheduled', 'not picked'], true) || $type === 'PP') return 'pickup_scheduled';
    return null;
}
