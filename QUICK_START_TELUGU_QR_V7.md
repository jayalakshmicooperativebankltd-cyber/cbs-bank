# JAYALAKSHMI CBS V7 – QR SERVICE QUICK START (TELUGU)

ఈ build వేరే V8 software కాదు. ఇదే V7 Master projectలో additive QR Service integration.

## QR logic

1. Savings Account → ఒక ACTIVE savings accountకు ఒక bank/provider-confirmed QR profile.
2. Joint Savings Account → ఒకే account ledger, ఒకే QR. Payment ఒక్కసారి మాత్రమే shared savings ledgerకు credit అవుతుంది. Holderల సంఖ్య ఆధారంగా amount duplicate/split చేయకూడదు.
3. Loan / Gold Loan → groupకు చెందని ప్రతి active loanకు ప్రత్యేక QR. Verified payment ఆ loan repayment ledgerలో interest/principal rules ప్రకారం post అవుతుంది. Group-linked member loansకు విడిగా auto QR ఉండదు; groupకు ఒక్క GROUP QR మాత్రమే ఉంటుంది.
4. RD / FD → ప్రతి open product subaccountకు ప్రత్యేక QR. Verified payment ఆ product ledgerకే post అవుతుంది. FD rules allow చేయని additional funding suspense/reviewకి వెళ్తుంది.
5. Group Loan → groupకు ఒక QR. Verified money మొదట Group QR Collection Liability ledgerలో ఉంటుంది. Branch Admin/Checker member loanకు allocate చేసిన తర్వాత మాత్రమే ఆ member loan repaymentగా post అవుతుంది.
6. Customer Business QR → ACTIVE Savings QRను customer download/print చేసుకుని business collections కోసం ఉపయోగించవచ్చు.

## Install / Upgrade

LIVE serverలో existing database delete చేయకండి.

```bash
cd /path/to/01_CENTRAL_SERVER_PHP_FINAL_V7
cp .env .env.backup-before-qr
mysqldump -u DB_USER -p DB_NAME > before_qr_service.sql
php bin/migrate_qr_service_v7.php
php bin/preflight_qr_service_v7.php
php tests/run.php
```

తర్వాత Super Admin → QR Service:

- Service Enabled = ON
- Savings / Loans / Product Deposits / Groups అవసరమైనవి ON
- Customer Print = ON
- Branch Provision = ON
- Auto Bank Request = OFF (bank UAT పూర్తయ్యే వరకు)
- `Sync Eligible Accounts` run చేయండి.

Sync profileలను మాత్రమే create చేస్తుంది. Real bank QR payload వచ్చి provider confirmation అయిన profile మాత్రమే ACTIVE అవుతుంది.

## Real bank/provider connection

`.env`లో production adapter configure చేయాలి:

```env
ENABLE_BANK_SANDBOX=false
ENABLE_REAL_BANK_RAILS=true
BANK_ADAPTER_FILE=integrations/YourBankAdapter.php
BANK_ADAPTER_CLASS=Jayalakshmi\\Integrations\\YourBankAdapter
BANK_WEBHOOK_SECRET=SET_PROVIDER_SECRET_IF_REQUIRED
INTERNAL_PROVIDER_KEY=LONG_RANDOM_SECRET_FOR_TRUSTED_INTERNAL_NORMALIZER_ONLY
```

`integrations/RealBankAdapterTemplate.php` template మాత్రమే. Bank/PSP ఇచ్చే official API contract ప్రకారం developer adapter తయారు చేయాలి.

Canonical verified callback fields:

```json
{
  "event_id": "BANK_UNIQUE_EVENT_ID",
  "qr_ref": "JLQR-001-SAV-0000000123",
  "amount": "500.00",
  "status": "SUCCESS",
  "utr": "BANK_UTR_OR_RRN"
}
```

Webhook route:

```text
POST /api/bank/qr/{ACTIVE_ADAPTER_CODE}/credit
```

Callbackను official provider signature ద్వారా verify చేయాలి. Duplicate event id రెండోసారి ledgerలో post కాకూడదు.

## Important safety behavior

- QR inactive / suspended అయినా bank credit నిజంగా వచ్చి ఉంటే amountను discard చేయదు; Suspense ledgerకు పంపుతుంది.
- Unknown QR callback auto-credit కాదు; exception reviewలో ఉంటుంది.
- Full Hold ఉన్న savings account incoming QR credit suspense/reviewకి వెళ్తుంది.
- Loan overpayment auto-extra credit కాదు; suspense/manual reviewకి వెళ్తుంది.
- One bank transaction = one posting. Idempotency enforced.
- QR payloadను CBS తయారు చేసి bank accountగా ప్రకటించదు. Bank/provider-confirmed payload మాత్రమే ACTIVE.

## Customer screens

- Customer Web → My QR
- Android Customer PWA → My QR
- iPhone Customer PWA → My QR
- Branch Admin → QR Service
- Super Admin → QR Service

## Production acceptance tests

Savings ₹1 test, duplicate callback, Full Hold, Loan partial payment, Loan exact close payment, loan overpayment, Gold Loan, RD, FD, Group collection + allocation, Suspended QR, invalid signature, unknown QR, customer print/download, statement/reconciliation అన్నీ staging/UATలో pass అయిన తర్వాత మాత్రమే live collections enable చేయండి.
