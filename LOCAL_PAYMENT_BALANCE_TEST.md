# Local test: payment → customer total balance

Customer **Total Balance** on Customer Web = sum of `accounts.balance` from `GET /api/customer/accounts` (same as Branch Admin posted balance in paise).

Credits after Razorpay checkout run through one of:

1. **Browser** — `/pay/?o=order_…` → `POST /api/pay/order/{id}/confirm` (live signature + Razorpay API)
2. **Webhook** — signed `payment.captured` → `public/webhook/razorpay.php`
3. **Reconcile** — `php bin/reconcile_razorpay_checkout_order.php order_…` or UAT script below

All three use the same ledger idempotency key (`RZPORD:order_…`) so only one credit posts.

---

## 1. Start MySQL and the app

```powershell
cd "filechanges\changes5"
# Ensure DB jlkc_cbs_new exists and migrations ran:
php bin/migrate_razorpay_payment_links.php

# Terminal A — API + customer web + webhook
php -S 127.0.0.1:8086 -t public public/router.php
```

Open **Customer Web**: `http://127.0.0.1:8086/customer-web/`  
Login with a customer that owns the test **Current / CD** account. Note **Total Balance** on the dashboard.

---

## 2. Check balance from CLI

```powershell
php bin/local_payment_balance_uat.php balance --account JMACC99999999990
# or
php bin/local_payment_balance_uat.php balance --cif <CIF>
```

---

## 3. Full payment (real Razorpay)

Your `.env` uses **live** Razorpay keys — a real payment moves real money. Prefer a small amount (₹1).

1. Create a checkout order (customer app or API) and open `http://127.0.0.1:8086/pay/?o=<order_id>` **or** use production order after copying `razorpay_orders` row into local DB.
2. Complete payment in Razorpay modal.
3. If balance does not update, run:

```powershell
php bin/local_payment_balance_uat.php reconcile --order order_XXXXX
```

4. Refresh Customer Web → **Total Balance** and account **Posted balance** should increase.

---

## 4. Webhook-only local test (no browser confirm)

Requires the order row in **local** `razorpay_orders` with status `CREATED` and matching `amount_paise`. Server must be running on 8086.

```powershell
php bin/local_payment_balance_uat.php webhook --order order_XXXXX
php bin/local_payment_balance_uat.php balance --account JMACC99999999990
```

This POSTs a signed `payment.captured` test payload to `http://127.0.0.1:8086/webhook/razorpay.php`.

---

## 5. Stuck production payment (reference)

For `order_U0mqk9qi8NVPJS` on **production** DB (not local copy):

```powershell
php bin/reconcile_razorpay_checkout_order.php order_U0mqk9qi8NVPJS
```

Use the same DB as the customer account you are checking.

---

## Troubleshooting

| Symptom | Check |
|--------|--------|
| MySQL “actively refused” | Start MariaDB/MySQL service; `DB_*` in `changes5/.env` |
| Webhook HTTP 0 / failed | `php -S` running with `public/router.php` |
| Reconcile “No captured payment” | Payment not captured at Razorpay or wrong order id |
| Balance unchanged, duplicate | Order already `PAID` — idempotent skip |
| Customer total still ₹0 | Wrong customer login or account not CURRENT/CD ACTIVE |