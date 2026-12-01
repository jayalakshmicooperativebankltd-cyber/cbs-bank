# V7 QR SERVICE – DEVELOPER COPY/PASTE INSTALL GUIDE

## Goal

Existing JAYALAKSHMI CBS V7 accounting/loan/RD/FD codeను disturb చేయకుండా QR payment-address layer add చేయబడింది.

## New core files

```text
src/Core/QrSvg.php
src/Domain/QrPolicy.php
src/Domain/QrService.php
database/qr_service_v7.sql
bin/migrate_qr_service_v7.php
bin/preflight_qr_service_v7.php
bin/qr_service_job.php
```

## Existing files intentionally integrated

```text
src/Http/Api.php
src/Domain/LoanService.php
src/Domain/ProductSubaccounts.php
src/Domain/SandboxBankAdapter.php
public/super-admin/index.php
public/super-admin/assets/app.js
public/branch-admin/index.php
public/branch-admin/assets/app.js
public/customer-web/index.php
public/customer-web/assets/app.js
public/android-customer/index.php
public/android-customer/assets/app.js
public/ios-customer/index.php
public/ios-customer/assets/app.js
database.sql
database/schema.sql
tests/run.php
```

## Database migration

For existing installation run only:

```bash
php bin/migrate_qr_service_v7.php
```

Do NOT re-import the complete `database.sql` over an existing live database.

Migration creates:

```text
qr_service_config
qr_profiles
qr_credit_events
group_qr_ledger
group_qr_allocations
GL2060 Group QR collections pending loan allocation
GL2200 Suspense / unidentified credits
```

## Main API routes

```text
GET  /api/superadmin/qr/config
POST /api/superadmin/qr/config
GET  /api/superadmin/qr/profiles
POST /api/superadmin/qr/provision
POST /api/superadmin/qr/sync
POST /api/superadmin/qr/{id}/request-bank
POST /api/superadmin/qr/{id}/confirm-bank
POST /api/superadmin/qr/{id}/status

GET  /api/admin/qr/profiles
POST /api/admin/qr/provision
GET  /api/admin/qr/groups/{group_id}
POST /api/admin/qr/groups/{group_id}/allocate

GET  /api/customer/qr/profiles
POST /api/customer/qr/{id}/merchant-print
GET  /api/qr/{id}/image.svg
GET  /api/qr/{id}/print-data

POST /api/bank/qr/{bank_code}/credit
```

## Posting rules

### Savings

```text
Verified bank QR credit
DR GL1300 Bank Clearing
CR GL2000 Customer Deposits (account_id)
Update accounts.balance_paise
Run existing pending-fee recovery after credit
```

Joint account rule: one shared account balance. Never multiply the payment by number of holders.

### Loan / Gold Loan

Groupకు చెందని individual Loan / Gold Loan మాత్రమే individual QR పొందుతుంది. Group-linked loansకు single GROUP QR rule అమల్లో ఉంటుంది.

Uses existing LoanService repayment engine. Payment is applied under existing repayment logic and is idempotent by provider event. Overpayment is not silently accepted into loan principal; it is routed for suspense/manual review.

### RD / FD

Uses ProductSubaccounts::fundExternalBank(). Each product ledger remains separate. Product rules remain authoritative.

### Group

```text
Verified Group QR credit:
DR GL1300 Bank Clearing
CR GL2060 Group QR Collections Pending Allocation
```

Then Branch Admin/Checker allocates an exact amount to one active group member loan using a unique request_key. Allocation posts through existing LoanService and reduces the Group QR ledger balance.

### Exception / Suspense

Known QR but business rule blocks posting:

```text
DR GL1300 Bank Clearing
CR GL2200 Suspense / Unidentified Credits
```

A `suspense_items` record is created for manual review.

## Provider adapter contract

The active bank adapter must:

1. `ready()` return true only when production credentials/config are valid.
2. `createDynamicQr(...)` return actual provider payload/reference.
3. `verifyWebhook(...)` verify official provider signature.
4. Normalize callback into canonical fields used by QrService.

Do not activate a manually invented UPI payload as a bank QR. Super Admin manual confirmation requires QR payload + provider reference + bank evidence reference.

## Staging commands

```bash
php -l src/Core/QrSvg.php
php -l src/Domain/QrService.php
php -l src/Domain/LoanService.php
php -l src/Domain/ProductSubaccounts.php
php -l src/Http/Api.php
php bin/preflight_qr_service_v7.php
php tests/run.php
```

Optional profile sync job after UAT:

```bash
php bin/qr_service_job.php
```

Schedule only after Super Admin has approved the production QR configuration.
