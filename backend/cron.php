<?php
declare(strict_types=1);
/**
 * Run EVERY MINUTE from Hostinger hPanel > Advanced > Cron Jobs:
 *   * * * * * /usr/bin/php /home/USER/domains/YOURDOMAIN/public_html/api/cron.php
 * Safe to overlap: every job claims its work atomically.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/notify.php';
require __DIR__ . '/lib/pricing.php';
require __DIR__ . '/lib/razorpay.php';
require __DIR__ . '/lib/delhivery.php';
require __DIR__ . '/lib/wallet.php';
require __DIR__ . '/lib/orders.php';
require __DIR__ . '/lib/returns.php';
set_exception_handler(function ($e) { error_log('[asma cron] ' . $e->getMessage()); exit(1); });

// 1. Expired unpaid orders: check Razorpay for late money, else cancel + release stock.
foreach (rows("SELECT id FROM orders WHERE status = 'pending_payment' AND expires_at < UTC_TIMESTAMP() LIMIT 50") as $o) {
    try { reconcile_pending_order((int) $o['id']); } catch (Throwable $e) { error_log('[asma cron] reconcile ' . $e->getMessage()); }
}
// 2. Cancelled-but-refund-pending orders: retry refunds.
foreach (rows("SELECT id FROM orders WHERE payment_status = 'refund_pending' LIMIT 20") as $o) {
    try { refund_order((int) $o['id'], 'system'); } catch (Throwable $e) { error_log('[asma cron] refund ' . $e->getMessage()); }
}
// 3. Create Delhivery shipments that are queued / failed transiently.
foreach (rows("SELECT order_id FROM shipments WHERE status = 'queued' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()) LIMIT 20") as $s) {
    try { ship_order((int) $s['order_id']); } catch (Throwable $e) { error_log('[asma cron] ship ' . $e->getMessage()); }
}
// 4. Poll tracking for active shipments (backup for the webhook), ~every 10 min each.
foreach (rows("SELECT s.order_id FROM shipments s JOIN orders o ON o.id = s.order_id
               WHERE s.status = 'created' AND o.status IN ('packed','shipped','out_for_delivery') AND (s.last_synced_at IS NULL OR s.last_synced_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)) LIMIT 30") as $s) {
    try { sync_order_tracking((int) $s['order_id']); } catch (Throwable $e) { error_log('[asma cron] track ' . $e->getMessage()); }
}
// 5. Book Delhivery reverse pickups for return requests (new or retrying), then poll their tracking.
foreach (rows("SELECT id FROM returns WHERE status = 'requested' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP()) LIMIT 20") as $r) {
    try { book_return_pickup((int) $r['id']); } catch (Throwable $e) { error_log('[asma cron] return book ' . $e->getMessage()); }
}
foreach (rows("SELECT id FROM returns WHERE status IN ('pickup_scheduled','picked_up','in_transit') AND (last_synced_at IS NULL OR last_synced_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)) LIMIT 30") as $r) {
    try { sync_return_tracking((int) $r['id']); } catch (Throwable $e) { error_log('[asma cron] return track ' . $e->getMessage()); }
}
// 6. Housekeeping.
q('DELETE FROM sessions WHERE expires_at < UTC_TIMESTAMP()');
q('DELETE FROM otps WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
q('DELETE FROM rate_limits WHERE window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
q('DELETE FROM webhook_events WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)');
