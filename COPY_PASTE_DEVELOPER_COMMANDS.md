# Developer Copy-Paste (CBS/Razorpay Payment Links)

```bash
# 1. BACKUP production files and database FIRST (use your own controlled backup process).
# 2. Upload patch contents preserving same relative paths under CBS root.
# 3. Copy fresh keys to CBS .env without pasting them into code or chat.
php bin/prepare_storage.php
php bin/migrate_razorpay_payment_links.php
php bin/preflight_razorpay_payment_links.php
php tests/razorpay_links_test.php
php tests/run.php
# 4. Dashboard webhook event: payment_link.paid (signed with matching webhook secret).
# 5. Open Branch Admin -> Razorpay Collections -> choose account -> ₹1 -> Send.
# 6. Verify webhook delivery and exact once CBS ledger posting, then live sign-off.
```

Reference API endpoint: `POST /api/admin/razorpay/payment-links`
Body: `{"target_type":"SAVINGS","target_id":123,"amount":"100"}`
Headers: `Authorization: Bearer <CBS access token>`, `Idempotency-Key: a unique 8–96 character string`.

Result is NOT a permanent QR. It creates a unique one-time payment link per request. Only successful verified `payment_link.paid` callbacks or authenticated reconciliation can post to CBS.
