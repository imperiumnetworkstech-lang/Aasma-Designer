# AASMA - e-commerce (React + PHP + MySQL) for Hostinger

```
frontend/   React (Vite) storefront + /admin panel  -> builds to static files
backend/    PHP 8.1+ JSON API (no framework, no Composer) -> public_html/api
deploy/     build script + uploads hardening
img/        your original assets (copied into frontend/public/img)
```

## 1. Deploy on Hostinger (shared / Business hosting)
1. **hPanel > Websites > PHP Configuration**: choose PHP 8.1+; enable `curl`, `gd`, `mbstring`, `fileinfo`, `pdo_mysql`.
2. **Databases > MySQL**: create DB + user. Open phpMyAdmin > Import > `backend/schema.sql`.
3. Create `asma.env` from `backend/.env.example` and put it **one level above `public_html`** (File Manager). Fill DB, Razorpay, Delhivery, SMTP, `APP_SECRET`, `SETUP_KEY`. Keep `APP_DEBUG_OTP=0`.
4. Build and upload (needs Node 18+ on your PC):
   ```bash
   bash deploy/build.sh
   ```
   Upload the **contents** of `deploy/public_html/` into Hostinger `public_html/` (keeps `.htaccess` files - enable "show hidden files").
5. Visit `https://yourdomain/api/setup.php?key=SETUP_KEY`, create the admin, then **delete `api/setup.php`**. Login at `/admin`.
6. **Cron job** (hPanel > Advanced > Cron Jobs, every minute):
   `/usr/bin/php /home/USER/domains/YOURDOMAIN/public_html/api/cron.php`
7. **Razorpay webhook** (Dashboard > Webhooks): URL `https://yourdomain/api/webhooks/razorpay`, secret = `RAZORPAY_WEBHOOK_SECRET`, events: `payment.captured`, `payment.authorized`, `payment.failed`, `order.paid`, `refund.processed`.
8. **Delhivery**: set `DELHIVERY_ENV=staging` first with the staging token; `DELHIVERY_PICKUP_NAME` must match your registered pickup warehouse name exactly. Tracking webhook (ask Delhivery support to enable): `https://yourdomain/api/webhooks/delhivery?token=DELHIVERY_WEBHOOK_TOKEN`. Cron polling covers you until then.
9. Enable free SSL in hPanel (the `.htaccess` forces HTTPS).

Go live: switch Razorpay to live keys and `DELHIVERY_ENV=production`, then place one real Rs. 100 order end to end.

## 2. Local development
Needs PHP 8.1+ and MySQL locally.
```bash
cd backend && cp .env.example .env     # fill DB, set APP_DEBUG_OTP=1 to see OTPs in a toast
php -S localhost:8000 dev-router.php   # API on :8000 (set APP_DEBUG=1 in .env for local only)
cd ../frontend && npm install && npm run dev
```
The Vite dev server (`:5173`) proxies `/api` to `:8000`. For local image uploads set `UPLOAD_DIR` in `.env` and serve it, or just test uploads on the staging site.

## 3. How "no double payment / no loopholes" is achieved
| Risk | Protection |
|---|---|
| Price tampering | Browser sends only variant ids + qty + coupon code. Server recomputes every price; Razorpay order amount comes from the DB row. |
| Double click / refresh / retry creating two orders | Per-attempt idempotency key (`UNIQUE(user_id, idem_key)`), UI lock, one Razorpay order per local order. |
| Same payment applied twice (verify + webhook race) | Single funnel `mark_paid()`: `SELECT … FOR UPDATE` on the order + `UNIQUE(rzp_payment_id)`. |
| User pays twice for one order | Second captured payment is detected and **auto-refunded** (idempotent refund key). |
| Wrong amount | Captured amount must equal the order total, else refund + no fulfilment. |
| Forged "success" from the browser | HMAC signature check **and** re-fetch of the payment from Razorpay's API. |
| Fake webhooks | HMAC verified on raw body; event-id de-duplication. Delhivery webhook needs secret token and re-queries Delhivery. |
| Overselling | Stock decremented atomically (`stock >= qty`) at checkout, held 20 min, released on expiry/cancel. |
| Money arrives after expiry | Cron reconciles with Razorpay; late payments re-reserve stock or auto-refund. |
| Duplicate Delhivery parcel | One shipment row per order (UNIQUE), atomic claim before API call, Delhivery rejects duplicate order ids and we look up the existing AWB. |
| Delhivery down | Queued with exponential backoff (8 tries), admin "Retry shipment" button, dashboard alert. |
| OTP abuse | Hashed OTPs, 10-min expiry, 5 attempts, per-id and per-IP limits. |
| CSRF / XSS / SQLi | HttpOnly SameSite cookies + `X-Requested-With` + Origin check, CSP, prepared statements everywhere, React escaping. |
| Malicious uploads | MIME sniffing, GD re-encode to WebP, random names, PHP execution disabled in `/uploads`. |
| Admin brute force | Rate limit + account lock after 5 failures, 8-hour sessions. |

## 4. Honest notes / things to know
* **Real-time**: Hostinger shared hosting has no WebSockets, so order pages poll every 8 s (ETag, only when the tab is visible) and admin pages every 15-20 s. Combined with Delhivery webhooks/cron this behaves as live tracking.
* **Phone OTP** needs an SMS provider with a DLT-approved template. MSG91 Flow is wired in; email OTP works with your Hostinger mailbox. Without SMS keys, users sign in by email.
* **Bag** is stored in the browser (merged server-priced at every step). Wishlist, addresses and orders are server-side.
* **COD** is on/off in Admin > Settings. Guest COD orders are held: call the customer, then press "Create / retry Delhivery shipment" in the order.
* **Guest checkout**: a guest is a users row without email/phone, owned by the browser session. Guests reopen orders at `/track` (order number + mobile).
* **Existing sites**: run `backend/migrations/009_guest_checkout.sql`, then `010_shared_phone.sql` (one mobile number, several accounts), once each in phpMyAdmin.
* **Not tested at runtime in this environment**: PHP is not installed on the machine this was built on, so the PHP code was written carefully but never executed; the React app is build-verified only. Test on Razorpay *test* keys and Delhivery *staging* first - especially: payment, webhook delivery, shipment creation, pincode check.
* Replace the placeholder legal text on Privacy/Terms/Returns (`frontend/src/pages/Account.jsx`) with your real policies.
* Look & feel follows Myntra's layout conventions (sticky header + mega menu, hero carousel, product cards, filters sidebar, bag/price-details flow) using your own AASMA logo and banners and original code; Myntra's own logo/artwork is not copied.
