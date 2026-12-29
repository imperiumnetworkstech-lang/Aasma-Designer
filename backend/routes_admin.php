<?php
declare(strict_types=1);

/* ======================= ADMIN AUTH ======================= */
route('POST', '/admin/login', function () {
    $b = body();
    $email = strtolower(str_field($b, 'email', 190)); $pw = str_field($b, 'password', 200);
    rate_limit('adm_ip:' . client_ip(), 15, 900);
    rate_limit('adm_em:' . hash('sha256', $email), 20, 900);
    $a = row('SELECT * FROM admins WHERE email = ?', [$email]);
    if ($a && $a['locked_until'] && strtotime($a['locked_until'] . ' UTC') > time()) fail('Account temporarily locked. Try again later.', 429);
    $ok = $a && password_verify($pw, $a['password_hash']);
    if (!$ok) {
        if ($a) {
            $n = (int) $a['failed_attempts'] + 1;
            q('UPDATE admins SET failed_attempts = ?, locked_until = ? WHERE id = ?', [$n, $n >= 5 ? in_minutes(15) : null, $a['id']]);
        } else { password_verify($pw, '$2y$10$abcdefghijklmnopqrstuuJp8Xk5mXx0YwVqkM7bF3Zz8d9C1sZ1e'); } // equalise timing
        usleep(random_int(250000, 600000)); // slows password guessing
        fail('Invalid email or password', 401);
    }
    if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) q('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $a['id']]);
    q('UPDATE admins SET failed_attempts = 0, locked_until = NULL WHERE id = ?', [$a['id']]);
    session_start_for('admin', (int) $a['id']);
    json_out(['admin' => ['id' => (int) $a['id'], 'name' => $a['name'], 'email' => $a['email']]]);
});
route('GET', '/admin/me', fn() => json_out(['admin' => current_admin()]));
route('POST', '/admin/logout', function () { session_end_for('admin'); json_out(['ok' => true]); });

/* ======================= DASHBOARD ======================= */
route('GET', '/admin/dashboard', function () {
    require_admin();
    $paid = "payment_status IN ('paid','refund_pending','refunded','cod_pending','cod_collected') AND placed_at IS NOT NULL";
    $day = fn(string $from) => row("SELECT COUNT(*) orders, COALESCE(SUM(total),0) revenue FROM orders WHERE $paid AND placed_at >= $from");
    $stats = [
        'today' => $day('UTC_DATE()'), 'week' => $day('DATE_SUB(UTC_DATE(), INTERVAL 6 DAY)'), 'month' => $day('DATE_SUB(UTC_DATE(), INTERVAL 29 DAY)'),
        'total' => row("SELECT COUNT(*) orders, COALESCE(SUM(total),0) revenue FROM orders WHERE payment_status IN ('paid','cod_pending','cod_collected')"),
    ];
    $byStatus = array_column(rows("SELECT status, COUNT(*) c FROM orders WHERE payment_status <> 'pending' GROUP BY status"), 'c', 'status');
    $series = rows("SELECT DATE(placed_at) d, COUNT(*) orders, COALESCE(SUM(total),0) revenue FROM orders WHERE $paid AND placed_at >= DATE_SUB(UTC_DATE(), INTERVAL 13 DAY) GROUP BY DATE(placed_at) ORDER BY d");
    $top = rows("SELECT oi.title, SUM(oi.qty) units, SUM(oi.qty * oi.price) revenue FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.payment_status IN ('paid','cod_pending','cod_collected') GROUP BY oi.product_id, oi.title ORDER BY units DESC LIMIT 5");
    json_out(['stats' => $stats, 'by_status' => $byStatus, 'series' => $series, 'top_products' => $top,
        'customers' => (int) val('SELECT COUNT(*) FROM users'), 'products' => (int) val('SELECT COUNT(*) FROM products'),
        'pending_reviews' => (int) val("SELECT COUNT(*) FROM reviews WHERE status = 'pending'"),
        'shipment_problems' => (int) val("SELECT COUNT(*) FROM shipments WHERE status IN ('failed','queued') AND attempts > 0"),
        'low_stock' => rows("SELECT p.id, p.title, CONCAT(v.size, IF(v.sleeve <> '', CONCAT(' · ', v.sleeve), '')) size, v.stock FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.stock <= 3 AND p.is_active = 1 ORDER BY v.stock LIMIT 10"),
        'refund_attention' => (int) val("SELECT COUNT(*) FROM orders WHERE payment_status = 'refund_pending'")]);
});

/* ======================= CATEGORIES ======================= */
route('GET', '/admin/categories', function () {
    require_admin();
    json_out(['items' => rows('SELECT c.*, (SELECT COUNT(*) FROM products WHERE category_id = c.id) product_count FROM categories c ORDER BY COALESCE(parent_id, id), parent_id IS NOT NULL, sort_order, name')]);
});
function category_input(): array {
    $b = body(); $parent = $b['parent_id'] ?? null; $parent = ($parent === null || $parent === '') ? null : (int) $parent;
    return [$parent, str_field($b, 'name', 120), str_field($b, 'image', 255, false), str_field($b, 'size_chart', 255, false), (int) ($b['sort_order'] ?? 0), empty($b['is_active']) && isset($b['is_active']) ? 0 : 1];
}
route('POST', '/admin/categories', function () {
    require_admin(); [$parent, $name, $img, $chart, $sort, $act] = category_input();
    $slug = slugify($name); $base = $slug; $i = 1; while (val('SELECT 1 FROM categories WHERE slug = ?', [$slug])) $slug = $base . '-' . (++$i);
    q('INSERT INTO categories (parent_id, name, slug, image, size_chart, sort_order, is_active) VALUES (?,?,?,?,?,?,?)', [$parent, $name, $slug, $img, $chart, $sort, $act]);
    json_out(['id' => insert_id(), 'slug' => $slug], 201);
});
route('PUT', '/admin/categories/{id}', function ($a) {
    require_admin(); [$parent, $name, $img, $chart, $sort, $act] = category_input();
    if ($parent === (int) $a['id']) fail('A category cannot be its own parent', 422);
    q('UPDATE categories SET parent_id=?, name=?, image=?, size_chart=?, sort_order=?, is_active=? WHERE id=?', [$parent, $name, $img, $chart, $sort, $act, $a['id']]);
    json_out(['ok' => true]);
});
route('DELETE', '/admin/categories/{id}', function ($a) {
    require_admin();
    if (val('SELECT 1 FROM products WHERE category_id = ? LIMIT 1', [$a['id']])) fail('Move or delete the products in this category first', 409);
    q('DELETE FROM categories WHERE id = ?', [$a['id']]); json_out(['ok' => true]);
});

/* ======================= UPLOADS ======================= */
route('POST', '/admin/upload', function () {
    require_admin();
    if (empty($_FILES['file'])) fail('No file', 400);
    $kind = in_array($_POST['kind'] ?? '', ['products', 'banners', 'categories', 'charts'], true) ? $_POST['kind'] : 'products';
    json_out(['url' => save_image_upload($_FILES['file'], $kind, $kind === 'banners' ? 2400 : 1600)], 201);
});

route('POST', '/admin/upload-video', function () {
    require_admin();
    if (empty($_FILES['file'])) fail('No file (the video may be larger than the server upload limit)', 400);
    json_out(['url' => save_video_upload($_FILES['file'])], 201);
});

/* ======================= PRODUCTS ======================= */
route('GET', '/admin/products', function () {
    require_admin(); $g = $_GET; $where = ['1=1']; $params = [];
    if (!empty($g['q'])) { $where[] = '(p.title LIKE ? OR p.brand LIKE ?)'; $params[] = $params[] = '%' . $g['q'] . '%'; }
    if (!empty($g['category_id'])) { $where[] = 'p.category_id = ?'; $params[] = (int) $g['category_id']; }
    $page = max(1, (int) ($g['page'] ?? 1)); $w = implode(' AND ', $where);
    $total = (int) val("SELECT COUNT(*) FROM products p WHERE $w", $params);
    $items = rows("SELECT p.id, p.title, p.slug, p.style_code, p.color, p.price, p.mrp, p.is_active, p.is_featured, c.name category,
        (SELECT url FROM product_images WHERE product_id = p.id ORDER BY sort_order, id LIMIT 1) image,
        (SELECT COALESCE(SUM(stock),0) FROM product_variants WHERE product_id = p.id) stock
        FROM products p JOIN categories c ON c.id = p.category_id WHERE $w ORDER BY p.id DESC LIMIT 30 OFFSET " . (($page - 1) * 30), $params);
    json_out(['items' => $items, 'total' => $total, 'pages' => (int) ceil($total / 30)]);
});
route('GET', '/admin/products/{id}', function ($a) {
    require_admin();
    $p = row('SELECT * FROM products WHERE id = ?', [$a['id']]); if (!$p) fail('Not found', 404);
    $p['images'] = array_column(rows('SELECT url FROM product_images WHERE product_id = ? ORDER BY sort_order, id', [$a['id']]), 'url');
    $p['variants'] = live_variants(rows('SELECT size, sleeve, sku, stock FROM product_variants WHERE product_id = ? ORDER BY id', [$a['id']]));
    json_out(['product' => $p]);
});

function save_product(?int $id, ?array $b = null): int {
    $b = $b ?? body();
    $title = str_field($b, 'title', 200); $cat = int_field($b, 'category_id', 1);
    if (!val('SELECT 1 FROM categories WHERE id = ?', [$cat])) fail('Choose a valid category', 422);
    $mrp = int_field($b, 'mrp', 100, 100000000); $price = int_field($b, 'price', 100, 100000000);
    if ($price > $mrp) fail('Selling price cannot be higher than MRP', 422);
    $variants = is_array($b['variants'] ?? null) ? $b['variants'] : [];
    if (!$variants) fail('Add at least one size', 422);
    $images = array_values(array_filter(array_map('strval', $b['images'] ?? []), fn($u) => preg_match('#^/uploads/[a-z0-9_-]+/[a-f0-9]+\.(webp|jpg|png)$#', $u) || preg_match('#^/img/[A-Za-z0-9_./-]+$#', $u)));
    if (!$images) fail('Upload at least one product image', 422);
    $video = (string) ($b['video'] ?? '');
    if ($video !== '' && !preg_match('#^/uploads/videos/[a-f0-9]+\.(mp4|webm|mov)$#', $video)) fail('Invalid video', 422);
    $video = $video === '' ? null : $video;
    $oldVideo = $id !== null ? val('SELECT video FROM products WHERE id = ?', [$id]) : null;
    $gender = in_array($b['gender'] ?? 'women', ['women', 'men', 'kids', 'unisex'], true) ? ($b['gender'] ?? 'women') : 'women';

    $style = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($b['style_code'] ?? ''));
    if ($style === '' && $id !== null) $style = (string) val('SELECT style_code FROM products WHERE id = ?', [$id]);
    if ($style === '') $style = 'ST' . strtoupper(bin2hex(random_bytes(3)));
    $style = substr($style, 0, 40);

    $savedId = tx(function () use ($id, $b, $style, $title, $cat, $mrp, $price, $variants, $images, $gender, $video) {
        $f = [$cat, $title, str_field($b, 'brand', 120, false) ?: 'AASMA', str_field($b, 'description', 10000, false), str_field($b, 'details', 5000, false), str_field($b, 'color', 60, false), $gender, $mrp, $price,
              (float) ($b['gst_percent'] ?? 5), str_field($b, 'hsn_code', 12, false) ?: '6204', int_field($b, 'weight_grams', 50, 20000, false) ?? 500, str_field($b, 'size_chart', 255, false), (array_key_exists('is_active', $b) && !$b['is_active']) ? 0 : 1, empty($b['is_featured']) ? 0 : 1, $style, $video];
        if ($id === null) {
            $slug = slugify($title . ' ' . ($b['color'] ?? '')); $base = $slug; $i = 1; while (val('SELECT 1 FROM products WHERE slug = ?', [$slug])) $slug = $base . '-' . (++$i);
            q('INSERT INTO products (category_id,title,brand,description,details,color,gender,mrp,price,gst_percent,hsn_code,weight_grams,size_chart,is_active,is_featured,style_code,video,slug) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($f, [$slug]));
            $id = insert_id();
        } else {
            q('UPDATE products SET category_id=?,title=?,brand=?,description=?,details=?,color=?,gender=?,mrp=?,price=?,gst_percent=?,hsn_code=?,weight_grams=?,size_chart=?,is_active=?,is_featured=?,style_code=?,video=? WHERE id=?', array_merge($f, [$id]));
        }
        q('DELETE FROM product_images WHERE product_id = ?', [$id]);
        foreach ($images as $n => $url) q('INSERT INTO product_images (product_id, url, sort_order) VALUES (?,?,?)', [$id, $url, $n]);
        // variants: upsert by size so existing variant ids (used by carts/orders) stay stable
        $keep = [];
        foreach ($variants as $v) {
            $size = str_field($v, 'size', 20); $stock = int_field($v, 'stock', 0, 100000);
            $sleeve = (string) ($v['sleeve'] ?? '');
            if (!in_array($sleeve, ['', 'Sleeveless', 'Short Sleeves', '3/4 Sleeves', 'Full Sleeves'], true)) fail('Invalid sleeve option', 422);
            q('INSERT INTO product_variants (product_id, size, sleeve, sku, stock) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE sku = VALUES(sku), stock = VALUES(stock)', [$id, $size, $sleeve, str_field($v, 'sku', 60, false), $stock]);
            $keep[$size . "\0" . $sleeve] = true;
        }
        // anything no longer listed is removed (kept at stock 0 only if a past order used it)
        foreach (rows('SELECT id, size, sleeve FROM product_variants WHERE product_id = ?', [$id]) as $ex)
            if (!isset($keep[$ex['size'] . "\0" . $ex['sleeve']])) {
                if (val('SELECT 1 FROM order_items WHERE variant_id = ? LIMIT 1', [$ex['id']])) q('UPDATE product_variants SET stock = 0 WHERE id = ?', [$ex['id']]);
                else q('DELETE FROM product_variants WHERE id = ?', [$ex['id']]);
            }
        return $id;
    });
    if ($oldVideo && $oldVideo !== $video) delete_video_if_unused($oldVideo);
    return $savedId;
}

/* ---------- designs: one dress with several colours, saved together ---------- */
route('GET', '/admin/designs/{code}', function ($a) {
    require_admin();
    $code = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $a['code']);
    $ps = rows('SELECT * FROM products WHERE style_code = ? ORDER BY id', [$code]);
    if (!$ps) fail('Not found', 404);
    $colours = [];
    foreach ($ps as $p) {
        $colours[] = ['id' => (int) $p['id'], 'color' => $p['color'], 'is_active' => (bool) $p['is_active'], 'video' => $p['video'] ?? null,
            'images' => array_column(rows('SELECT url FROM product_images WHERE product_id = ? ORDER BY sort_order, id', [$p['id']]), 'url'),
            'variants' => live_variants(rows('SELECT size, sleeve, sku, stock FROM product_variants WHERE product_id = ? ORDER BY id', [$p['id']]))];
    }
    json_out(['shared' => $ps[0], 'colours' => $colours, 'style_code' => $code]);
});

function save_design(?string $code): void {
    $b = body();
    $colours = $b['colours'] ?? null;
    if (!is_array($colours) || !$colours) fail('Add at least one colour', 422);
    if (count($colours) > 12) fail('A design can have up to 12 colours', 422);
    $seen = [];
    foreach ($colours as $c) {
        $name = trim((string) ($c['color'] ?? ''));
        if ($name === '') fail('Every colour needs a name', 422);
        if (isset($seen[mb_strtolower($name)])) fail("Colour \"$name\" is listed twice", 422);
        $seen[mb_strtolower($name)] = 1;
    }
    $code = $code ? preg_replace('/[^A-Za-z0-9_-]/', '', $code) : 'ST' . strtoupper(bin2hex(random_bytes(3)));
    $ids = tx(function () use ($b, $colours, $code) {
        $ids = [];
        foreach ($colours as $c) {
            $cid = !empty($c['id']) ? (int) $c['id'] : null;
            if ($cid && !val('SELECT 1 FROM products WHERE id = ? AND style_code = ?', [$cid, $code])) fail('Invalid colour entry', 422);
            $body = $b; unset($body['colours']);
            $body['color'] = trim((string) $c['color']);
            $body['images'] = is_array($c['images'] ?? null) ? $c['images'] : [];
            $body['video'] = $c['video'] ?? '';
            $body['variants'] = is_array($c['variants'] ?? null) ? $c['variants'] : [];
            $body['style_code'] = $code;
            $body['is_active'] = (!array_key_exists('is_active', $b) || $b['is_active']) && (!array_key_exists('is_active', $c) || $c['is_active']);
            try { $ids[] = save_product($cid, $body); }
            catch (ApiError $e) { throw new ApiError($body['color'] . ': ' . $e->getMessage(), $e->status); }
        }
        // colours removed from the form are hidden, never deleted (old orders still reference them)
        $in = implode(',', array_fill(0, count($ids), '?'));
        q("UPDATE products SET is_active = 0 WHERE style_code = ? AND id NOT IN ($in)", array_merge([$code], $ids));
        return $ids;
    });
    json_out(['style_code' => $code, 'ids' => $ids], 201);
}
route('POST', '/admin/designs', function () { require_admin(); save_design(null); });
route('PUT', '/admin/designs/{code}', function ($a) { require_admin(); save_design((string) $a['code']); });

route('POST', '/admin/products', function () { require_admin(); json_out(['id' => save_product(null)], 201); });
route('PUT', '/admin/products/{id}', function ($a) { require_admin(); json_out(['id' => save_product((int) $a['id'])]); });
route('DELETE', '/admin/products/{id}', function ($a) {
    require_admin();
    $id = (int) $a['id'];
    if (!val('SELECT 1 FROM products WHERE id = ?', [$id])) fail('Not found', 404);
    $imgs = array_column(rows('SELECT url FROM product_images WHERE product_id = ?', [$id]), 'url');
    $vid = val('SELECT video FROM products WHERE id = ?', [$id]);
    // Real delete. Variants, images, wishlist entries and reviews cascade. Past orders keep their own copy
    // of title / size / price / photo (order_items), so order history and tracking are unaffected.
    tx(function () use ($id) { q('DELETE FROM products WHERE id = ?', [$id]); });
    foreach ($imgs as $u) delete_upload_if_unused($u);
    delete_video_if_unused($vid);
    json_out(['ok' => true]);
});

/* ---------- connection test (admin only): shows WHY Delhivery calls fail, never the token itself ---------- */
route('GET', '/admin/diagnostics/delhivery', function () {
    require_admin();
    $token = (string) env('DELHIVERY_TOKEN', '');
    $out = ['env' => env('DELHIVERY_ENV', 'production'), 'base' => dlv_base(), 'token_set' => $token !== '', 'token_length' => strlen($token),
        'pickup_name_set' => (string) env('DELHIVERY_PICKUP_NAME', '') !== ''];
    if ($token === '') { $out += ['ok' => false, 'hint' => 'DELHIVERY_TOKEN is empty in your env file.']; json_out($out); }
    $r = http_json('GET', dlv_base() . '/c/api/pin-codes/json/?filter_codes=110001', ['headers' => dlv_headers(), 'timeout' => 12]);
    $out += ['ok' => $r['ok'], 'http_status' => $r['status'], 'curl_error' => $r['error'], 'response_start' => mb_substr(preg_replace('/\s+/', ' ', strip_tags((string) $r['raw'])), 0, 250)];
    if ($r['status'] === 0) $out['hint'] = 'The server could not reach Delhivery at all (network / hosting firewall).';
    elseif ($r['status'] === 401 || $r['status'] === 403) $out['hint'] = 'Delhivery rejected the token. Usually the token does not match DELHIVERY_ENV: a production token needs DELHIVERY_ENV=production, a staging token needs staging.';
    elseif ($r['status'] === 404) $out['hint'] = 'Delhivery answered 404. Check DELHIVERY_ENV (staging vs production) matches the account the token belongs to.';
    elseif ($r['ok']) $out['hint'] = 'Connection works. Pincode and COD checks should succeed now.';
    json_out($out);
});

/* ======================= ORDERS ======================= */
route('GET', '/admin/orders', function () {
    require_admin(); $g = $_GET; $where = ["(o.payment_status <> 'pending' OR o.status = 'pending_payment')"]; $params = [];
    if (!empty($g['status'])) { $where[] = 'o.status = ?'; $params[] = $g['status']; }
    if (!empty($g['q'])) { $where[] = '(o.order_no LIKE ? OR o.ship_phone LIKE ? OR o.ship_name LIKE ?)'; array_push($params, '%' . $g['q'] . '%', '%' . $g['q'] . '%', '%' . $g['q'] . '%'); }
    $page = max(1, (int) ($g['page'] ?? 1)); $w = implode(' AND ', $where);
    $total = (int) val("SELECT COUNT(*) FROM orders o WHERE $w", $params);
    $items = rows("SELECT o.id, o.order_no, o.status, o.payment_status, o.payment_method, o.total, o.wallet_used, o.ship_name, o.ship_city, o.placed_at, o.created_at, s.waybill, s.status shipment_status, s.last_error
        FROM orders o LEFT JOIN shipments s ON s.order_id = o.id WHERE $w ORDER BY o.id DESC LIMIT 30 OFFSET " . (($page - 1) * 30), $params);
    json_out(['items' => $items, 'total' => $total, 'pages' => (int) ceil($total / 30)]);
});
route('GET', '/admin/orders/{no}', function ($a) {
    require_admin();
    $o = row('SELECT o.*, u.email user_email, u.phone user_phone FROM orders o JOIN users u ON u.id = o.user_id WHERE o.order_no = ?', [$a['no']]);
    if (!$o) fail('Not found', 404);
    $s = order_summary($o);
    $s += ['id' => (int) $o['id'], 'can_cancel' => in_array($o['payment_status'], ['paid', 'cod_pending'], true) && in_array($o['status'], ['confirmed', 'packed'], true), 'customer' => ['email' => $o['user_email'], 'phone' => $o['user_phone']],
        'events' => rows('SELECT status, message, location, source, occurred_at FROM order_events WHERE order_id = ? ORDER BY occurred_at, id', [$o['id']]),
        'payments' => rows('SELECT rzp_payment_id, amount, status, method, note, rzp_refund_id, created_at FROM payments WHERE order_id = ?', [$o['id']]),
        'shipment' => row('SELECT status, waybill, courier_status, attempts, last_error, last_synced_at FROM shipments WHERE order_id = ?', [$o['id']]),
        'return_window' => return_window($o),
        'pickup_requested' => (bool) val("SELECT 1 FROM order_events WHERE order_id = ? AND status = 'pickup_requested' LIMIT 1", [$o['id']]),
        'returns' => array_map('return_view', rows('SELECT * FROM returns WHERE order_id = ? ORDER BY id DESC', [$o['id']]))];
    json_out($s);
});
route('POST', '/admin/orders/{no}/retry-shipment', function ($a) {
    require_admin(); $o = row('SELECT id FROM orders WHERE order_no = ?', [$a['no']]); if (!$o) fail('Not found', 404);
    q("INSERT INTO shipments (order_id, status, next_attempt_at) VALUES (?, 'queued', ?) ON DUPLICATE KEY UPDATE status = IF(waybill IS NULL, 'queued', status), next_attempt_at = ?, attempts = IF(waybill IS NULL, 0, attempts)", [$o['id'], now(), now()]);
    ship_order((int) $o['id']);
    json_out(['shipment' => row('SELECT status, waybill, last_error FROM shipments WHERE order_id = ?', [$o['id']])]);
});
route('POST', '/admin/orders/{no}/request-pickup', function ($a) {
    require_admin();
    $o = row('SELECT * FROM orders WHERE order_no = ?', [$a['no']]); if (!$o) fail('Not found', 404);
    $s = row("SELECT waybill FROM shipments WHERE order_id = ? AND status = 'created'", [$o['id']]);
    if (!$s || !$s['waybill']) fail('Create the Delhivery shipment first (the order has no AWB yet)', 409);
    if (!in_array($o['status'], ['confirmed', 'packed'], true)) fail('This parcel is already with Delhivery or the order is closed', 409);
    $ist = new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
    if ((int) $ist->format('H') < 14) { $date = $ist->format('Y-m-d'); $time = '16:30:00'; }   // rider comes this evening
    else { $date = $ist->modify('+1 day')->format('Y-m-d'); $time = '11:00:00'; }              // too late today: tomorrow morning
    $res = dlv_request_pickup(1, $date, $time);
    if (!$res['ok']) fail('Delhivery could not book the pickup: ' . ($res['error'] ?? 'unknown error'), 502);
    order_event((int) $o['id'], 'pickup_requested', 'Pickup scheduled with Delhivery for ' . $ist->modify($date === $ist->format('Y-m-d') ? 'today' : '+1 day')->format('j M'), 'admin');
    json_out(['ok' => true, 'date' => $date, 'time' => $time, 'already' => !empty($res['already'])]);
});
route('GET', '/admin/orders/{no}/invoice', function ($a) {
    require_admin();
    $o = row('SELECT o.*, u.email user_email FROM orders o JOIN users u ON u.id = o.user_id WHERE o.order_no = ?', [$a['no']]); if (!$o) fail('Not found', 404);
    if ($o['status'] === 'pending_payment') fail('This order has not been paid yet', 409);
    $s = order_summary($o);
    $s['items'] = rows("SELECT oi.title, oi.size, oi.color, oi.price, oi.qty, COALESCE(p.gst_percent, 5) gst, COALESCE(p.hsn_code, '6204') hsn FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? ORDER BY oi.id", [$o['id']]);
    $s['customer_email'] = $o['user_email'];
    $s['waybill'] = val('SELECT waybill FROM shipments WHERE order_id = ?', [$o['id']]);
    $s['seller'] = ['name' => env('SELLER_NAME', 'AASMA'), 'address' => env('RETURN_ADDRESS', env('SELLER_ADDRESS', '')), 'city' => env('RETURN_CITY', ''), 'state' => env('RETURN_STATE', ''), 'pin' => env('RETURN_PIN', ''),
        'phone' => (string) (setting('support_phone', '') ?: env('RETURN_PHONE', '')), 'email' => (string) (setting('support_email', '') ?: env('MAIL_FROM', '')), 'gstin' => env('SELLER_GSTIN', '')];
    json_out($s);
});
route('POST', '/admin/orders/{no}/sync', function ($a) {
    require_admin(); $o = row('SELECT id FROM orders WHERE order_no = ?', [$a['no']]); if (!$o) fail('Not found', 404);
    $c = sync_order_tracking((int) $o['id']);
    json_out(['ok' => true, 'courier' => $c, 'order_status' => val('SELECT status FROM orders WHERE id = ?', [$o['id']])]);
});
route('POST', '/admin/orders/{no}/cancel', function ($a) {
    require_admin(); $o = row('SELECT id FROM orders WHERE order_no = ?', [$a['no']]); if (!$o) fail('Not found', 404);
    cancel_paid_order((int) $o['id'], 'admin', 'cancelled by AASMA'); json_out(['ok' => true]);
});
route('POST', '/admin/orders/{no}/refund-retry', function ($a) {
    require_admin(); $o = row('SELECT id FROM orders WHERE order_no = ?', [$a['no']]); if (!$o) fail('Not found', 404);
    $st = row('SELECT status FROM orders WHERE id = ?', [$o['id']]);
    if ($st && $st['status'] === 'rto') { release_stock((int) $o['id']); refund_wallet_for_order((int) $o['id']); } // undelivered parcel is back: restock and give any wallet part back
    json_out(['ok' => refund_order((int) $o['id'])]);
});
route('POST', '/admin/orders/{no}/note', function ($a) {
    require_admin(); $o = row('SELECT id FROM orders WHERE order_no = ?', [$a['no']]); if (!$o) fail('Not found', 404);
    order_event((int) $o['id'], 'note', str_field(body(), 'message', 255), 'admin'); json_out(['ok' => true]);
});

/* ======================= RETURNS ======================= */
route('GET', '/admin/returns', function () {
    require_admin(); $st = (string) ($_GET['status'] ?? ''); $w = ''; $p = [];
    if ($st !== '') { $w = 'WHERE r.status = ?'; $p[] = $st; }
    $items = rows("SELECT r.id, r.status, r.reason, r.waybill, r.courier_status, r.refund_amount, r.last_error, r.created_at, o.order_no, o.ship_name, o.payment_method
        FROM returns r JOIN orders o ON o.id = r.order_id $w ORDER BY r.id DESC LIMIT 100", $p);
    json_out(['items' => $items]);
});
function admin_return(int $id): array { $r = row('SELECT * FROM returns WHERE id = ?', [$id]); if (!$r) fail('Not found', 404); return $r; }
route('POST', '/admin/returns/{id}/retry', function ($a) {
    require_admin(); $r = admin_return((int) $a['id']);
    if (!in_array($r['status'], ['failed', 'requested'], true)) fail('Pickup is already booked', 409);
    q("UPDATE returns SET status = 'requested', attempts = 0, next_attempt_at = ? WHERE id = ?", [now(), $r['id']]);
    book_return_pickup((int) $r['id']);
    json_out(['return' => return_view(admin_return((int) $r['id']))]);
});
route('POST', '/admin/returns/{id}/sync', function ($a) { require_admin(); $r = admin_return((int) $a['id']); sync_return_tracking((int) $r['id']); json_out(['ok' => true]); });
route('POST', '/admin/returns/{id}/cancel', function ($a) { require_admin(); $r = admin_return((int) $a['id']); cancel_return((int) $r['id'], 'admin'); json_out(['ok' => true]); });
route('POST', '/admin/returns/{id}/received', function ($a) { // goods arrived but Delhivery has not marked it delivered (or pickup was arranged outside Delhivery)
    require_admin(); $r = admin_return((int) $a['id']);
    if (!in_array($r['status'], ['pickup_scheduled', 'picked_up', 'in_transit', 'failed', 'requested'], true)) fail('Already received', 409);
    q("UPDATE returns SET status = 'received', received_at = ? WHERE id = ?", [now(), $r['id']]);
    order_event((int) $r['order_id'], 'return', 'Return received at the AASMA warehouse. Your refund will be processed after a quick quality check', 'admin');
    mark_order_returned_if_complete((int) $r['order_id']);
    json_out(['ok' => true]);
});
route('POST', '/admin/returns/{id}/refund', function ($a) {
    require_admin(); $r = admin_return((int) $a['id']); $b = body();
    json_out(complete_return_refund((int) $r['id'], int_field($b, 'amount', 0, 100000000), !empty($b['restock'])));
});

/* ======================= CUSTOMERS ======================= */
route('GET', '/admin/customers', function () {
    require_admin(); $g = $_GET; $where = ['1=1']; $params = [];
    if (!empty($g['q'])) { $where[] = '(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)'; array_push($params, ...array_fill(0, 3, '%' . $g['q'] . '%')); }
    $page = max(1, (int) ($g['page'] ?? 1)); $w = implode(' AND ', $where);
    $total = (int) val("SELECT COUNT(*) FROM users u WHERE $w", $params);
    $items = rows("SELECT u.id, u.name, u.email, u.phone, u.is_blocked, u.created_at, u.loyalty_points, u.wallet_balance, (SELECT COUNT(*) FROM orders WHERE user_id = u.id AND payment_status IN ('paid','cod_pending','cod_collected')) orders,
        (SELECT COALESCE(SUM(total),0) FROM orders WHERE user_id = u.id AND payment_status IN ('paid','cod_pending','cod_collected')) spent FROM users u WHERE $w ORDER BY u.id DESC LIMIT 30 OFFSET " . (($page - 1) * 30), $params);
    json_out(['items' => $items, 'total' => $total, 'pages' => (int) ceil($total / 30)]);
});
route('POST', '/admin/customers/{id}/points', function ($a) {
    $adm = require_admin(); $b = body();
    $pts = int_field($b, 'points', -1000000, 1000000);
    if ($pts === 0) fail('Enter a non-zero number of points', 422);
    $reason = str_field($b, 'reason', 160);
    $bal = tx(function () use ($a, $adm, $pts, $reason) {
        $u = row('SELECT id, loyalty_points FROM users WHERE id = ? FOR UPDATE', [$a['id']]);
        if (!$u) fail('Customer not found', 404);
        $new = (int) $u['loyalty_points'] + $pts;
        if ($new < 0) fail('Customer only has ' . $u['loyalty_points'] . ' points', 422);
        q('UPDATE users SET loyalty_points = ? WHERE id = ?', [$new, $u['id']]);
        q('INSERT INTO loyalty_ledger (user_id, points, reason, admin_id) VALUES (?,?,?,?)', [$u['id'], $pts, $reason, $adm['id']]);
        return $new;
    });
    json_out(['balance' => $bal]);
});
route('GET', '/admin/customers/{id}/points', function ($a) {
    require_admin();
    json_out(['items' => rows('SELECT l.points, l.reason, l.created_at, a.name admin FROM loyalty_ledger l LEFT JOIN admins a ON a.id = l.admin_id WHERE l.user_id = ? ORDER BY l.id DESC LIMIT 100', [$a['id']])]);
});
route('POST', '/admin/customers/{id}/wallet', function ($a) { // manual wallet credit (+) or removal (-), amount in paise; every change is logged in wallet_ledger
    $adm = require_admin(); $b = body();
    $amt = int_field($b, 'amount', -10000000, 10000000);
    if ($amt === 0) fail('Enter a non-zero amount', 422);
    $reason = str_field($b, 'reason', 160);
    $u = row('SELECT id FROM users WHERE id = ?', [$a['id']]);
    if (!$u) fail('Customer not found', 404);
    wallet_apply((int) $u['id'], $amt, 'admin_adjust', $reason, 'adm' . $adm['id'] . ':' . bin2hex(random_bytes(8)));
    json_out(['balance' => wallet_balance((int) $u['id'])]);
});
route('GET', '/admin/customers/{id}/wallet', function ($a) {
    require_admin();
    json_out(['balance' => wallet_balance((int) $a['id']), 'items' => rows('SELECT amount, balance_after, kind, reason, created_at FROM wallet_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$a['id']])]);
});
route('POST', '/admin/customers/{id}/block', function ($a) {
    require_admin(); $block = !empty(body()['blocked']) ? 1 : 0;
    q('UPDATE users SET is_blocked = ? WHERE id = ?', [$block, $a['id']]);
    if ($block) q("DELETE FROM sessions WHERE kind = 'user' AND subject_id = ?", [$a['id']]);
    json_out(['ok' => true]);
});

/* ======================= COUPONS ======================= */
function coupon_input(): array {
    $b = body(); $type = ($b['type'] ?? '') === 'flat' ? 'flat' : 'percent';
    $value = int_field($b, 'value', 1, $type === 'percent' ? 100 : 100000000);
    $code = strtoupper(str_field($b, 'code', 40)); if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) fail('Code may contain letters, numbers, - and _', 422);
    $dt = fn($k) => !empty($b[$k]) ? gmdate('Y-m-d H:i:s', (int) strtotime((string) $b[$k] . ' Asia/Kolkata')) : null;
    return [$code, str_field($b, 'title', 160), $type, $value, int_field($b, 'max_discount', 0, null, false), int_field($b, 'min_order', 0, null, false) ?? 0, int_field($b, 'usage_limit', 0, null, false),
        int_field($b, 'per_user_limit', 1, 1000, false) ?? 1, empty($b['first_order_only']) ? 0 : 1, $dt('starts_at'), $dt('ends_at'), (array_key_exists('is_active', $b) && !$b['is_active']) ? 0 : 1];
}
route('GET', '/admin/coupons', function () { require_admin(); json_out(['items' => rows('SELECT * FROM coupons ORDER BY id DESC')]); });
route('POST', '/admin/coupons', function () {
    require_admin(); $c = coupon_input();
    if (val('SELECT 1 FROM coupons WHERE code = ?', [$c[0]])) fail('A coupon with this code already exists', 409);
    q('INSERT INTO coupons (code,title,type,value,max_discount,min_order,usage_limit,per_user_limit,first_order_only,starts_at,ends_at,is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', $c);
    json_out(['id' => insert_id()], 201);
});
route('PUT', '/admin/coupons/{id}', function ($a) {
    require_admin(); $c = coupon_input();
    q('UPDATE coupons SET code=?,title=?,type=?,value=?,max_discount=?,min_order=?,usage_limit=?,per_user_limit=?,first_order_only=?,starts_at=?,ends_at=?,is_active=? WHERE id=?', array_merge($c, [$a['id']]));
    json_out(['ok' => true]);
});
route('DELETE', '/admin/coupons/{id}', function ($a) {
    require_admin();
    if (val('SELECT 1 FROM coupon_usages WHERE coupon_id = ? LIMIT 1', [$a['id']])) { q('UPDATE coupons SET is_active = 0 WHERE id = ?', [$a['id']]); json_out(['ok' => true, 'archived' => true]); }
    q('DELETE FROM coupons WHERE id = ?', [$a['id']]); json_out(['ok' => true]);
});

/* ======================= BANNERS ======================= */
route('GET', '/admin/banners', function () { require_admin(); json_out(['items' => rows('SELECT * FROM banners ORDER BY position, sort_order, id')]); });
function banner_input(): array {
    $b = body(); $img = str_field($b, 'image', 255);
    if (!preg_match('#^/(uploads|img)/[A-Za-z0-9_./-]+$#', $img)) fail('Invalid image', 422);
    $link = str_field($b, 'link', 255, false); if ($link !== null && !preg_match('#^/[A-Za-z0-9_./?=&%-]*$#', $link)) fail('Link must be a path inside your site, e.g. /shop/anarkali', 422);
    return [str_field($b, 'title', 160), $img, $link, in_array($b['position'] ?? 'hero', ['hero', 'strip', 'grid'], true) ? $b['position'] : 'hero', (int) ($b['sort_order'] ?? 0), (array_key_exists('is_active', $b) && !$b['is_active']) ? 0 : 1];
}
route('POST', '/admin/banners', function () { require_admin(); q('INSERT INTO banners (title,image,link,position,sort_order,is_active) VALUES (?,?,?,?,?,?)', banner_input()); json_out(['id' => insert_id()], 201); });
route('PUT', '/admin/banners/{id}', function ($a) { require_admin(); q('UPDATE banners SET title=?,image=?,link=?,position=?,sort_order=?,is_active=? WHERE id=?', array_merge(banner_input(), [$a['id']])); json_out(['ok' => true]); });
route('DELETE', '/admin/banners/{id}', function ($a) { require_admin(); q('DELETE FROM banners WHERE id = ?', [$a['id']]); json_out(['ok' => true]); });

/* ======================= REVIEWS ======================= */
route('GET', '/admin/reviews', function () {
    require_admin(); $status = in_array($_GET['status'] ?? 'pending', ['pending', 'approved', 'rejected'], true) ? $_GET['status'] : 'pending';
    json_out(['items' => rows('SELECT r.id, r.rating, r.title, r.body, r.status, r.created_at, p.title product, COALESCE(u.name, u.email, u.phone) customer FROM reviews r JOIN products p ON p.id = r.product_id JOIN users u ON u.id = r.user_id WHERE r.status = ? ORDER BY r.id DESC LIMIT 100', [$status])]);
});
route('POST', '/admin/reviews/{id}', function ($a) {
    require_admin(); $s = body()['status'] ?? ''; if (!in_array($s, ['approved', 'rejected', 'pending'], true)) fail('Invalid status', 422);
    $r = row('SELECT product_id FROM reviews WHERE id = ?', [$a['id']]); if (!$r) fail('Not found', 404);
    q('UPDATE reviews SET status = ? WHERE id = ?', [$s, $a['id']]); refresh_rating((int) $r['product_id']); json_out(['ok' => true]);
});

/* ======================= SETTINGS ======================= */
route('GET', '/admin/settings', function () { require_admin(); json_out(['settings' => array_column(rows('SELECT k, v FROM settings'), 'v', 'k')]); });
route('PUT', '/admin/settings', function () {
    require_admin(); $allowed = ['free_shipping_min', 'shipping_fee', 'auto_approve_reviews', 'support_email', 'support_phone', 'store_name', 'cod_enabled', 'cod_max_amount', 'cod_fee', 'return_window_days', 'whatsapp_number', 'meta_pixel_id', 'ga4_id', 'promo_text'];
    $chk = ['whatsapp_number' => ['/^[6-9]\d{9}$/', 'WhatsApp number must be a 10-digit Indian mobile number'], 'meta_pixel_id' => ['/^\d{5,20}$/', 'Meta Pixel ID must be numbers only'], 'ga4_id' => ['/^G-[A-Z0-9]{4,20}$/', 'Google Analytics ID looks like G-XXXXXXXXXX']];
    foreach ($chk as $k => [$re, $m]) { $v = trim((string) (body()[$k] ?? '')); if ($v !== '' && !preg_match($re, $v)) fail($m, 422); }
    foreach (body() as $k => $v) if (in_array($k, $allowed, true) && is_scalar($v)) q('INSERT INTO settings (k, v) VALUES (?,?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, mb_substr((string) $v, 0, 255)]);
    json_out(['ok' => true]);
});
