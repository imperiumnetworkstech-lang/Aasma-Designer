<?php
declare(strict_types=1);

/* ======================= AASMA WALLET (store credit, paise) ======================= */

function wallet_balance(int $userId): int { return (int) val('SELECT wallet_balance FROM users WHERE id = ?', [$userId]); }

/**
 * Credit (delta > 0) or debit (delta < 0) a customer's wallet. Idempotent per $ref: calling it again with the same ref does nothing
 * and returns false. A debit that the balance cannot cover fails with 409 (the balance can never go negative).
 */
function wallet_apply(int $userId, int $delta, string $kind, string $reason, string $ref, ?int $orderId = null, ?int $returnId = null): bool {
    if ($delta === 0) return false;
    return (bool) tx(function () use ($userId, $delta, $kind, $reason, $ref, $orderId, $returnId) {
        if (val('SELECT 1 FROM wallet_ledger WHERE ref = ?', [$ref])) return false;
        if ($delta > 0) {
            q('UPDATE users SET wallet_balance = wallet_balance + ? WHERE id = ?', [$delta, $userId]);
        } else {
            $st = q('UPDATE users SET wallet_balance = wallet_balance - ? WHERE id = ? AND wallet_balance >= ?', [-$delta, $userId, -$delta]);
            if ($st->rowCount() !== 1) fail('Not enough balance in your AASMA wallet', 409);
        }
        $bal = wallet_balance($userId);
        q('INSERT INTO wallet_ledger (user_id, amount, balance_after, kind, reason, order_id, return_id, ref) VALUES (?,?,?,?,?,?,?,?)',
            [$userId, $delta, $bal, $kind, mb_substr($reason, 0, 160), $orderId, $returnId, $ref]);
        return true;
    });
}

/** Give back whatever part of an order was paid from the wallet (order cancelled / payment never completed). Safe to call repeatedly. */
function refund_wallet_for_order(int $orderId): void {
    $o = row('SELECT id, user_id, order_no, wallet_used FROM orders WHERE id = ?', [$orderId]);
    if (!$o || (int) $o['wallet_used'] <= 0) return;
    if (wallet_apply((int) $o['user_id'], (int) $o['wallet_used'], 'order_refund', 'Refund for order ' . $o['order_no'], 'ord:' . $orderId . ':refund', $orderId))
        order_event($orderId, 'refunded', money((int) $o['wallet_used']) . ' returned to your AASMA wallet', 'system');
}
