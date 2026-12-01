# JAYALAKSHMI CBS V7 — IndusInd IEC + CBS/ERP VA mapping (additive upgrade)

## Honest scope
This ZIP extends the **existing** V7 PHP + MySQL CBS with an IEC bank profile, a bank-issued virtual-account register linked to the existing member/account/branch tables, independent maker/checker/operator steps, and a **read-only CBS-to-ERP CSV mapping export**. The existing CBS is the internal ERP/accounting system; this does **not** install a new third-party ERP product. No IndusInd REST API specification, signed webhook schema, provider-issued virtual account prefix/number, bank credentials or UAT evidence was supplied. Therefore **the application DOES NOT issue live bank VAs, validate money received, auto-credit customer balances, or enable bank rails**. A proof reference typed by an operator is not itself a bank-verified payment.

The IEC brochure states that the **bank creates a prefix/code** and can supply static/dynamic codes and downloadable MIS; any code shown there is illustrative, not an authorized prefix for this society. Obtain the actual prefix, full VA format, IFSC, onboarding/UAF confirmation and bank CMS evidence from IndusInd. No freeze/lien isolation of the master account is guaranteed by this software; obtain an explicit bank agreement.

## BEFORE touching production
1. Back up BOTH the **entire existing CBS code tree** and the MySQL database. Test restore. Schedule downtime/change control and have a rollback plan. Confirm previous V7 is the actual production code; this release is based solely on the provided `01_CENTRAL_SERVER_PHP_FINAL_V7.zip`. Do not overwrite another unrelated/updated live version with these files without comparing versions.
2. Stop any pending financial processing during change control; preserve original production `.env` (the ZIP intentionally DOES NOT contain `.env` or any live secret). Never copy development/test credentials from another ZIP. Place the source tree **outside** the web document root.
3. Require PHP 8.2+, pdo_mysql, openssl, json, MySQL/MariaDB, Apache routing and valid HTTPS. `php -m` must show pdo_mysql. Preserve the current production database, user records, tenant data and company branding.

## Existing server: merge only these changed/added paths
From the ZIP root `01_CENTRAL_SERVER_PHP_FINAL_V7/`, replace ONLY the following original files with same relative paths after backing up originals:
- `src/Http/Api.php` — IEC routes and service instance.
- `src/Domain/CustomerAccountAdminService.php` — bank selection, fail-closed pending bank confirmation.
- `src/Domain/BankCreditService.php` — prevent unauthenticated generic/manual IEC payloads from automatically posting a CBS credit.
- `public/super-admin/index.php`, `public/super-admin/assets/app.js` — additive IEC/ERP Super Admin screen, existing tabs preserved; MFA prompt in VA approval.
- `tests/run.php` — correct 2 inaccurate **case-sensitive test-message expectations**, add guard/IEC validation tests.
- `.env.example` — example only; do NOT replace existing `.env`.

Add these new files:
- `src/Domain/IndusIndIecService.php`
- `database/iec_extension.sql`
- `bin/migrate_indusind_iec.php`
- this guide (and preservation report/database.sql for information only).

**Do not run `database.sql` or `bin/install.php` against an existing database.** `database.sql` is for FRESH installations only. Existing schema `CREATE INDEX` and bootstrap seeds must not be blindly reapplied to a live database. Run only the additive IEC migration described next.

## Existing database: safe additive migration
From the CBS root, using the preserved production `.env`, run:

```
php bin/migrate_indusind_iec.php
php tests/run.php
php bin/preflight.php
php bin/preflight_iec.php
```

The IEC migration creates `iec_bank_profiles`, adds `bank_evidence_ref`, `bank_confirmed_by`, `bank_confirmed_at` to `virtual_account_mappings` when missing, checks pre-existing non-null duplicate (bank, VA number) mappings, then creates unique `uq_iec_va_bank_number`. **On duplicate error STOP**; do not delete old records or force migration. Have the authorized accountant reconcile duplicates and retry. Run migration from CLI, outside public web root. Confirm backup and preflight before opening the portal. The migration has not been exercised against YOUR production database.

## Fresh system ONLY (not production upgrade)
Create a new empty database, import `database.sql` via the normal SQL tool, configure production `.env` from `.env.example`, then run `php bin/install.php` to create configured user accounts, and `php bin/migrate_indusind_iec.php` to check/confirm indexes. Configure strong independent user passwords and MFA; `php bin/preflight.php` must PASS before publicly exposing the system. `database.sql` includes no user credentials.

## Deploy portal / document roots
- Central API: `centralcore.jlkcbank.in` -> `<CBS_ROOT>/public/`.
- Super Admin: `superadmin2.jlkcbank.in` -> `<CBS_ROOT>/public/super-admin/`, or publish that folder to an isolated document root preserving its `index.php`, `assets/` and existing API base configuration.
- Other existing portal source folders under `public/` are unchanged. Leave live Branch Admin, Customer, Collection and Core Status deployments as-is unless your developer verifies their relative paths and CORS.
- Ensure `CBS_API_BASE` points to the existing Central API, exact HTTPS origins are allowed, PHP `.env` remains outside public, and privileged MFA is enabled. Clear ONLY the Super Admin browser cache after deploying the updated `app.js`.

## Use after deployment
1. Log in as a SUPER_ADMIN and open **IndusInd IEC / CBS ERP**. Save **actual bank-confirmed** prefix, IFSC, last 4 digits of master account (NOT full account number), IEC customer code and onboarding reference.
2. Go to **Customer & Account Management → Account**. Request a new virtual account for an existing active CBS customer account with approved KYC; choose `INDUSIND_IEC`.
3. A DIFFERENT checker/SUPER_ADMIN with MFA approves; IEC request becomes `BANK_PENDING`. **NO virtual account is issued by the software at this point.**
4. The bank allocates the actual IEC virtual code in its CMS and issues allocation evidence. A THIRD, independent SUPER_ADMIN operator records the exact bank-issued VA number with its bank allocation and documentary reference in the IEC screen. The CBS mapping is then `ACTIVE` as an **operator-recorded bank allocation**, NOT as online API verification.
5. Export **Read-only CBS / ERP Mapping CSV**, containing CIF, branch, CBS account, bank VA, status and bank evidence reference. Do not use that export as a bank statement or proof of funds.

**Operational safety:** There is intentionally no IEC MIS-upload-and-post-to-ledger button. The bank's PDF includes a sample MIS but not the real signed transaction schema, field dictionary, reversal data, or authenticated delivery channel. Even after a VA mapping says ACTIVE, customer ledger credits remain disabled through this generic IEC webhook path. Do not simulate a bank success with a manually typed UTR.

## Bank-facing checklist still required for actual live collections
- Signed IEC UAF and society account eligibility; real issued prefix, full VA format/length and IFSC; proof that the bank registered and activated the VA; bank-side rejection of unknown virtual codes.
- Official MIS with **bank transaction reference, beneficiary VA, original payer details, amount, value date, credit/reversal status**, approved file transfer/signature or secure API/webhook docs, production URLs, credentials and permitted source IPs.
- Written operational confirmation of handling disputed member VAs vs the society master account. The brochure does NOT guarantee master account never gets frozen.
- Bank-supported UAT covering amount/UTR tampering, replay, duplicate VA, wrong account, failed/reversed credits, cutoff/T+0 timing, GL reconciliation, missing MIS and crash recovery; obtain bank sign-off before developing a signed, verified posting adapter and enabling real banking.

## Two previously reported "bugs"
The baseline CLI tests failed on case-sensitive *expected error-message substrings*. `BranchPolicy` correctly returned `CROSS_BRANCH_ACCESS_DENIED` (test expected lowercase `branch`); `CustomerLoginPolicy` correctly returned `KYC_REQUIRED` (test expected the word `verified`). Tests now check the actual stable codes and cover missing/foreign branch. These were **test expectations**, not demonstrated live customer/branch authorization defects. Actual server login and branch-boundary regression tests still require live staging DB and portal browser UAT.

## Rollback
Restore the code backup and existing production `.env`; restore the database backup **if any migration failed or introduced inconsistency**. Do not drop newly created IEC tables while active mappings could refer to them. No bank rails or IEC ledger-posting code should have been enabled by this installation.
