# JAYALAKSHMI CBS — Branch Savings QR PATCH — Developer Instructions

**Date:** 23 Nov 2026. **Status:** Real PHP/JS/SQL/Kotlin sample code delivered; **NOT** live bank verified or production-ready. Use staging before deployment.

## 1. మీ requirement మేరకు చేసిన మార్పులు

- Super Admin → QR Service → **Branch Savings QR**: ఒక్కో బ్రాంచ్‌కు bank-issued UPI QR PNG/JPEG (audit copy), decoded `upi://pay?...` content, actual bank VPA, provider code, payee name, bank evidence reference, SMS sender, ACTIVE/SUSPENDED status.
- Customer Web/Android/iOS → **My QR**: **Savings account మాత్రమే**; Current/CD QR customer view నుంచి తొలగించారు. Customer-specific unique `JLKS` reference, bank branch VPA, official Society seal/logo, branch name, Savings account last 6 digits, BHIM/PhonePe/Paytm/Google Pay labels తో SVG poster.
- Customer QRలో VPA అనేది **branch-issued BANK VPA**. Bank money first reaches that branch bank settlement account; this patch posts only the **society CBS Savings ledger**; it does **NOT** transfer money to customer's separate external bank account.
- Bank SMS → authenticated Android relay → PENDING/UNMATCHED event; member token+UTR+amount ఉంటే provisional APP alert. SMS ద్వారా **ఎప్పుడూ balance credit కాదు**.
- Verified bank webhook → exact VPA+branch, bank-signed member reference+UTR+amount, active Savings account, CMS hold → one DR bank clearing GL1300 / CR savings GL2000 journal, receipt, SMS CREDIT template. Duplicate bank UTR/event cannot post twice in this module. Unknown ref or nonmatching branch → EXCEPTION for reconciliation.

## 2. Install order (developer)

1. Backup existing **source + database**. Patch ZIP `PATCH_FILES/` tree existing CBS project root మీద merge చేయాలి. Existing `.env` file must be retained privately on server, never sent with the ZIP.
2. Run `php bin/migrate_branch_savings_qr.php` (requires PDO MySQL/MariaDB). Migration creates NEW tables only. `php bin/cleanup_branch_savings_relay.php` daily cron purges old SMS hints / nonce rows without deleting financial ledger entries.
3. Server `.env`: add `SAVINGS_QR_RELAY_HMAC_MASTER=<generate 32+ random chars>` using `php -r 'echo bin2hex(random_bytes(32)),PHP_EOL;'`. Also set `APP_ENV=production`, `FORCE_HTTPS=true`, `OTP_TEST_MODE=false`, `ENABLE_BANK_SANDBOX=false`. Configure actual `BANK_ADAPTER_FILE`, `BANK_ADAPTER_CLASS`, and only after verified bank onboarding `ENABLE_REAL_BANK_RAILS=true`. Existing sandbox adapter is **NOT a live bank**.
4. In Super Admin, upload original branch bank QR screenshot and paste its **decoded URI** in `upi://pay?...` format. Branch VPA must equal the URI `pa` field; payee must equal URI `pn`. Image is retained privately for evidence only; **server does not OCR or decode the uploaded image**. Scan original bank image with approved scanner and verify the URI matches. Existing bank QRs containing fixed `am`, `tr`, signature `sign`, or `mode` are rejected as not safely reusable as static customer QRs.
5. Ask the bank for UAT proof that the `tn=JLKS...` customer reference actually survives UPI app payment and is echoed **unchanged in the cryptographically authenticated BANK callback**. Only then tick **Reference Echo Verified** and enter bank UAT evidence. If bank does not provide that field, automatic customer-wise credit **cannot** be established from one shared branch VPA. Obtain bank-issued per-member VA/dynamic QR or bank-supported unique reference service.
6. Register each Android bank-SMS relay device on Super Admin. The server returns device code + derived HMAC secret **once**. Integrate `patch_docs/android_sms_relay_sample/BankSmsRelay.kt` into your existing private SMS app and store secret encrypted on device. Existing SMS app source was NOT in ZIP, so there is no compiled replacement APK. Apply Android permission, consent and Play restrictions.
7. For final **customer SMS**, configure live SMS sender/gateway, `SMS_ALERTS_ENABLED=true`, approved DLT template and `SMS_DLT_TXN_CREDIT_ID` to existing worker. Pending customer SMS uses optional new template `QR_PENDING`; **do not enable** before DLT approves its exact content and `SMS_DLT_QR_PENDING_ID` is set. Without pending DLT approval, matched SMS signal creates only an APP notification.
8. For QR UPI acceptance, test real bank scan with **BHIM, PhonePe, Paytm and Google Pay**. These are ordinary labels, not guarantee all PSPs/banks accept your merchant VPA/modified note. Any QR alteration must be bank-approved.

## 3. Bank endpoint (real signature only)

`POST /api/bank/savings-qr/credit`, bank-specific signature in `X-Bank-Signature`:

```json
{"bank_transaction_id":"TXN9876543210","utr":"123456789012","payee_vpa":"branch001@bank","customer_reference":"JLKS0123456789ABCDEF","amount":"100.05","status":"CREDITED"}
```

Your **real bank adapter** must implement existing `BankAdapterInterface::verifyWebhook($rawJson, $signature, $headers)` and `ready() === true`. Adapter `code()` must equal the branch's configured `bank_code`. No `INTERNAL_PROVIDER_KEY` / SMS or browser bypass exists for this endpoint. If bank returns only amount+UTR and cannot echo a reliable member token, event goes to **EXCEPTION**, not customer ledger.

## 4. SMS Relay endpoint (HMAC only, never posts money)

`POST /api/relay/savings-qr/sms`, raw JSON:

```json
{"device_code":"32_UPPERCASE_HEX_FROM_ADMIN","sender":"VM-ICICIB","message":"Rs. 100.05 credited via UPI Ref: 123456789012 for JLKS0123456789ABCDEF"}
```

Headers: `X-JLK-Timestamp` = Unix seconds (±5 minutes), `X-JLK-Nonce` = unique 16-80 chars, `X-JLK-Signature` = lowercase hex HMAC-SHA256 of `timestamp + '.' + nonce + '.' + EXACT_RAW_JSON`, keyed by the device's one-time secret. Device secret = `hex(HMAC-SHA256(master, 'JLK-QR-RELAY-' + device_code))`. Bank SMS sender must match configured sender (optionally `VM-`/`AD-` prefix). Replayed nonce rejected and raw bank SMS is NOT stored.

## 5. New APIs

| Route | Access | Purpose |
|---|---|---|
| `GET /api/superadmin/savings-qr/branches` | Super Admin | All branches and QR status |
| `POST /api/superadmin/savings-qr/branches/{id}` | Super Admin | Bank QR upload/config |
| `GET /api/customer/savings-qr/profiles` | Customer | OWN Savings accounts |
| `GET /api/customer/savings-qr/{id}/poster.svg` | Customer | Own society-logo QR SVG |
| `POST /api/superadmin/savings-qr/relay-devices` | Super Admin | Register device, secret once |
| `GET /api/superadmin/savings-qr/relay-devices` | Super Admin | Device status |
| `POST /api/superadmin/savings-qr/relay-devices/{code}/status` | Super Admin | Enable/disable device |
| `GET /api/superadmin/savings-qr/events` | Super Admin | Bank/SMS exception review |
| `POST /api/relay/savings-qr/sms` | Device HMAC | Provisional SMS signal |
| `POST /api/bank/savings-qr/credit` | Signed bank only | One verified Savings credit |

## 6. Acceptance checklist — must pass before production

- Customer Current/CD/Loan/FD QR cannot be accessed by new Savings QR UI; Customer A cannot download B's QR.
- Branch A QR payments never credited to Branch B, even if VPA or amount coincides.
- Two member accounts of same branch: bank-confirmed token must match exact Savings account. Unknown token, missing bank ref, held/inactive account → NO POSTING.
- Duplicate signed callback or UTR → one and only one savings credit and journal entry.
- SMS credit signal, SMS spoof, wrong sender/HMAC, replayed nonce, expired timestamp → **never** CBS ledger posting.
- Signed bank callback without UAT reference echo confirmation → reconciliation EXCEPTION, not auto credit.
- Bank payment succeeds on real UPI apps, webhook fields match original bank transaction, ledger balance + GL/Trial Balance agree, existing DLT SMS worker sends one TXN_CREDIT.
- Bank refund/reversal/chargeback handling, branch-level suspense, exception resolution and settlement ledger reconciliation must be separately accepted before go-live. This patch does not automate refunds or reverse a posted bank credit.

Run:

```bash
php bin/migrate_branch_savings_qr.php
php tests/branch_savings_qr_policy_test.php
php tests/run.php
node --check public/super-admin/assets/branch-savings-qr.js
node --check public/customer-web/assets/app.js
node --check public/android-customer/assets/app.js
node --check public/ios-customer/assets/app.js
```

**Known limitations:** no running bank access, no configured live PDO MySQL here, no actual APK source, no real SMS gateway/Bank webhook UAT. No production deployment was performed. All the above must be validated against real branch bank integration before claiming the project is complete.
