# CBS03-Nov — Razorpay Collection Payment Links + CBS Auto-Credit (V1)

**స్థితి:** Code patch + local static/unit checks. **Live Razorpay, MySQL and SMS end-to-end పరీక్ష కాలేదు**. Developer UAT తప్పనిసరి.  ఈ ZIPలో API Secret/DB passwords లేవు.

## 1) CBSలో ఎక్కడ కనిపిస్తుంది?

- **Branch Admin → Razorpay Collections** (అవసరమైతే Super Admin కూడా Branch Portal తెరవవచ్చు): Savings / Current / Loan ఎంచుకుని ₹100 ఇవ్వండి → `Create & Send Payment Link`.
- **Customer Web → Pay by Link**: కస్టమర్ తన ఖాతా/లోన్ ఎంచుకుని amount ఇవ్వగలరు.
- CBS backend కస్టమర్ profileలో ఉన్న మొబైల్ నంబర్‌నే Razorpayకి పంపుతుంది. `notify.sms=true`; Razorpay SMS enable అయితే మొబైల్‌కు URL వస్తుంది. Short URLను CBS కూడా చూపిస్తుంది, manual share చేయవచ్చు.
- **ఒక Payment Link = ఒక చెల్లింపు అభ్యర్థన**. ఇది permanent customer QR కాదు. ముందున్న QR Service అలాగే ఉంది.

## 2) Serverలో files పెట్టడం

Full ZIPని developer staging serverలో extract చేయాలి. Productionలో ముందు files+database backup తీసుకోవాలి. Existing `.env`ని overwrite చేయవద్దు. `public/`ని server **DocumentRoot**గా ఉంచాలి.

### Patch-Only ZIP వాడితే (అదే existing rootలో overwrite/add చేయాలి)

- `src/Domain/RazorpayLinkPolicy.php` — amount, HMAC, paid-event verification
- `src/Domain/RazorpayLinkApi.php` — server-side Razorpay API (Basic Auth)
- `src/Domain/RazorpayPaymentLinkService.php` — customer/loan mapping and ledger posting
- `src/Domain/LoanService.php` — transaction-safe loan repayment entry
- `src/Domain/QrService.php` — previous QR Current/Group-linked individual loan improvements retained
- `src/Http/Api.php` — CBS authenticated API routes
- `public/webhook/razorpay.php` — existing Razorpay HMAC receiver + Payment Link event handler
- `public/branch-admin/index.php`, `public/branch-admin/assets/app.js` — Branch Admin screen
- `public/customer-web/index.php`, `public/customer-web/assets/app.js` — Customer screen
- `database/razorpay_payment_links_v1.sql`, `bin/migrate_razorpay_payment_links.php`, `bin/preflight_razorpay_payment_links.php`, `bin/reconcile_razorpay_payment_links.php`, `bin/prepare_storage.php`
- `public/.htaccess` — `error_log` వంటి public log exposure block.
- `.env.example` ఉదాహరణ మాత్రమే. **Real `.env` manualగా మార్చాలి**.

**ముఖ్యం:** మీ Dashboardలో Webhook URL `https://collections.jlkcbank.in/webhook/razorpay.php`. ఆ URLలో execute అయ్యే `public/webhook/razorpay.php` **CBS database, `src/bootstrap.php`, `.env` ఉన్న అదే installation**కు connect అవ్వాలి. `collections.jlkcbank.in` వేరే hostingలో ఉంటే, అక్కడ file replace చేయడం మాత్రమే సరిపోదు. CBS hostలో URL ఉదా. `https://centralcore.jlkcbank.in/webhook/razorpay.php` register చేసి దానిని ఉపయోగించాలి (ధృవీకరించిన తర్వాతే Dashboardలో మార్చండి). Public URLని ఊహించి redirect చేయవద్దు.

## 3) DB migration

Server SSH/Terminal (CBS root):

```bash
php -m | grep -Ei 'pdo_mysql|curl|openssl'
php bin/prepare_storage.php
php bin/migrate_razorpay_payment_links.php
```

MySQL client ద్వారా చేయాలంటే:

```bash
mysql -h YOUR_DB_HOST -u YOUR_DB_USER -p YOUR_DB_NAME < database/razorpay_payment_links_v1.sql
```

Already existing CBS tables **delete లేదా replace చేయవద్దు**. New table మాత్రమే create అవుతుంది.

## 4) API Keys + Webhook Secret — .env మాత్రమే

`CBS_ROOT/.env`లో (ఇవి **placeholders**; secretsని chatలో పంపకండి):

```dotenv
APP_ENV=production
FORCE_HTTPS=true
DB_HOST=YOUR_MYSQL_HOST
DB_NAME=YOUR_CBS_DB
DB_USER=YOUR_CBS_DB_USER
DB_PASSWORD=YOUR_CBS_DB_PASSWORD
RAZORPAY_KEY_ID=YOUR_TEST_OR_LIVE_KEY_ID
RAZORPAY_KEY_SECRET=YOUR_MATCHING_KEY_SECRET
RAZORPAY_WEBHOOK_SECRET=YOUR_WEBHOOK_SECRET_DIFFERENT_FROM_API_SECRET
RAZORPAY_WEBHOOK_URL=https://collections.jlkcbank.in/webhook/razorpay.php
RAZORPAY_WEBHOOK_URL_ALT=https://collections.jlkcbank.in
RAZORPAY_PAYMENT_LINKS_ENABLED=true
RAZORPAY_LINK_MAX_PAISE=100000000
```

- Test payment testingకి మొదట Razorpay **Test API keys**, Test Mode **Webhook Secret** ఉపయోగించండి. Test/Live keys కలపకండి.
- పాత screenshotల్లో credentials కనిపించాయి. Productionలో వాడే secrets, admin passwordsను సురక్షితంగా rotate చేసి, తరువాతే live చేయాలి.
- **Regenerate Live Key** నొక్కాల్సిన అవసరం లేదు, కానీ key compromise అయితే rotation అవసరం. Old keyను వెంటనే revoke చేయకండి; ముందుగా కొత్త key serverలో అమర్చండి.
- `RAZORPAY_PAYMENT_LINKS_ENABLED` ని disabledగా మార్చితే కొత్త link creationతోపాటు paid webhook posting కూడా నిలుస్తుంది; pending links settle అయ్యేవరకు జాగ్రత్త.

Check:

```bash
php bin/preflight_razorpay_payment_links.php
php tests/razorpay_links_test.php
php tests/run.php
```

## 5) Razorpay Dashboard

**Account & Settings → Webhooks**: existing enabled webhook open చేసి `payment_link.paid` event selected అని ధృవీకరించండి. **Webhook URL actual CBS-hosted script**కే point కావాలి. Webhook secret `.env`కి సరిపోవాలి. ఇప్పటి నుంచి QR Credit events కూడా existing handlerలో ఉండవచ్చు. Test/Live modesకి వేరు webhook/key setup అవసరం కావచ్చు.

## 6) Copy–Paste API request (developer-only; CBS login Bearer token)

```bash
curl -X POST 'https://centralcore.jlkcbank.in/api/admin/razorpay/payment-links' \
  -H 'Authorization: Bearer YOUR_CBS_LOGIN_ACCESS_TOKEN' \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: sample-unique-20261104-001' \
  --data '{"target_type":"SAVINGS","target_id":123,"amount":"100.00"}'
```

- `target_id` = CBS **internal account.id** లేదా loan.id; bank account number కాదు. Actual customer ID/target API ద్వారా ఎంచుకోండి.
- `SAVINGS`, `CURRENT`, `LOAN` మూడు types. `amount` రూపాయల్లో; API Razorpayకి పైసల్లో పంపుతుంది (₹100 = 10000).
- Responseలో `short_url`, CBS unique `reference_id`, `CREATED` వస్తాయి. SMS Razorpay పంపడానికి settings, customer mobile, live enable అవసరం.
- అదే `Idempotency-Key` మళ్లీ పంపితే కొత్త link సృష్టించకుండా పాత status/reply చూపిస్తుంది.

## 7) End-to-end UAT Checklist (చేసిన తర్వాత మాత్రమే “LIVE WORKING” అని చెప్పాలి)

- [ ] `php bin/migrate_razorpay_payment_links.php` PASS; `preflight` PASS.
- [ ] Test modeలో Savings target + ₹1 link create; Razorpay Dashboardలో same link/reference visible.
- [ ] Registered mobileకి SMS వచ్చిందో, `short_url` open అయ్యిందో verify.
- [ ] Test payment పూర్తి → **`payment_link.paid` webhook** HTTP 200 delivery status.
- [ ] CBS `/api/admin/razorpay/payment-links` status **POSTED**; account balanceకి కచ్చితంగా paid amount ఒక్కసారి add అయ్యింది.
- [ ] అదే webhook test replay → `duplicate=true`; balance రెండోసారి పెరగకూడదు.
- [ ] Current accountకు వేరే link; Current ledger మాత్రమే పెరగాలి.
- [ ] Loan link paid; loan outstanding తగ్గాలి, savings balance పెరగకూడదు.
- [ ] Closed account / overpayment negative test → **SUSPENSE**, customer ledgerకు credit కాకూడదు; reconciliation/approval required.
- [ ] Database journal entries debit/credit balanced; suspense reviewed; bank settlement net fees separately reconcile.
- [ ] Live key + live webhook UATకి తరువాతే small live payment with authorised bank/merchant arrangement.

Missed webhookల్ని retrieve చేసేందుకు (CLI cron optional, every 5–10 minutes; make sure no overlapping runs):

```bash
php bin/reconcile_razorpay_payment_links.php --limit=30
```

This polls **existing CREATED** links via authenticated Razorpay Fetch API and posts only when provider confirms `paid` & amount/reference match. Links with `RECONCILE_REQUIRED` indicate uncertain create result and **must be manually checked in the Razorpay Dashboard** before retrying; do not blindly create a duplicate request.

### SQL inspect (developer, backup and access controlled)

```sql
SELECT id,reference_id,target_type,target_id,amount_paise,status,ledger_reference,suspense_reference
FROM razorpay_payment_links ORDER BY id DESC LIMIT 20;
```

## 8) What is complete / pending

**Code delivered:** authenticated CBS APIs, branch/customer screens, one-time link reference mapping, Razorpay API call, HMAC webhook dispatch, ledger posting, suspense fallback, duplicate prevention, DB migration, preflight and a polling reconciliation job.

**Must be supplied/validated in your environment:** Real TEST/LIVE key pair, correct webhook secret and URL/host, Razorpay merchant permission for these financial-product collections, valid customer mobile, MySQL tables, SMS and external network, reconciliation with bank settlement, real test payment. This environment has no usable `pdo_mysql` driver or your live server and cannot establish production success.

**Branding:** hosted Razorpay/IndusInd Payment Link page may show provider identity. Branding controls depend on merchant contract/approval. This patch does **not** try to hide or bypass Razorpay/IndusInd identification.
