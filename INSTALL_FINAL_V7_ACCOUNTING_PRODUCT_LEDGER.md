# JAYALAKSHMI CBS V7 – ONE MASTER: CMS Accounting + Product Subaccounts

## This ZIP is an integration build, NOT an independently certified banking go-live

Scope included in the same V7 central PHP/MySQL project:
- Existing V7 menus, bank IEC ERP, V8 Accounting/GST/charges/holds and legacy modules retained.
- Every **new** loan application creates one unique INTERNAL product subaccount (GOLD product => GOLD_LOAN). Loan disbursement, daily simple interest, interest-first repayment and closure event update the product statement in the same SQL transaction as existing V7 loan ledger posting. Distinct loans for one member have distinct internal ledgers/statements. Frozen rate snapshot from Super Admin's loan product master is recorded at application.
- Super Admin can configure **future** product loan interest (basis points: 1500=15% annual) and RD/FD deposit plan rates and term; pre-existing product rates NEVER retroactively change. Rate selection at application/opening is immutable absent a separately authorized modification process.
- New RD/FD plans start DISABLED. After enable, Branch Admin can open an INTERNAL product subaccount and separately transfer funds from the same customer's existing ACTIVE savings/current account. FD accepts one initial funding; RD accepts distinct, manually triggered contributions with unique external request keys. Both get independent statement / paginated PDF / daily simple interest accrual (365-day basis, fractional paise carried) / maturity payout into the customer's eligible original savings/current account. No money is created when an internal identifier is generated.
- Gold-loan disbursement for **new** Gold Loan applications requires Super Admin's documentary collateral verification after branch approval; gold packet, weights, purity, appraisal value, appraisal report reference and vault reference also populate the pre-existing gold_collateral table. The person operating this software must actually verify the physical collateral and applicable LTV/contract; software cannot independently value gold.
- Core server routes expose read-only per-product ledgers and PDF to authorized all-branch Super Admin, branch-limited Branch Admin, own-customer Web/Android/iOS PWAs, and loan-only branch-limited Collection PWA.
- Internal product subaccount numbers starting JLV- are **NOT bank-issued VA numbers or valid bank beneficiary account details**. Product-specific bank VA assignment requires bank CMS contract, bank allocation approval/evidence, a separate verified product-to-bank VA mapping, webhook/MIS reconciliation, and bank UAT. Do not show these internal numbers to customers as payable bank accounts or instruct customers to transfer to them. Existing bank VA allocation through IEC must not be guessed or reused for loans.

## Install / upgrade – developer (existing server)

1. STOP writes in a maintenance window, export complete **database + full web files + .env** and verify you can restore all three. Confirm exact production V7 build before patching. Deploy to an isolated staging server first with anonymized data, not real customer deposits.
2. Do **not** import `database.sql` or `database/schema.sql` into an existing database. They are for fresh, empty installations only. Do not overwrite production `.env`, customer uploads, actual bank adapters, custom branch configuration, or working state with sample ZIP defaults.
3. Merge the contents of `01_CENTRAL_SERVER_PHP_FINAL_V7/` into a STAGING COPY of your existing V7 central server. Use `DEPLOY_TARGET.txt` inside each panel to place the respective `public/super-admin`, `public/branch-admin`, `public/customer-web`, `public/android-customer`, `public/ios-customer`, `public/collection-android` under their existing URLs. `src/`, `database/`, `.env`, `bin/` remain outside web document root; only the public directory can be served. Maintain the exact existing API base URLs and correct HTTPS/CORS.
4. Requirements: PHP 8.2+, PDO MySQL (`pdo_mysql`), MySQL/MariaDB InnoDB with permissions for CREATE/INSERT/UPDATE/SELECT; HTTPS and configured secrets. Existing V7 migration and IEC migration prerequisites remain unchanged.
5. Apply incremental migrations in order, **only if that step has not been installed**:
   `php bin/migrate_cms_accounting_v8.php`
   `php bin/migrate_product_subaccounts_v7.php`
   (Run existing IEC migration separately when required by its previous installation guide.) New product tables do not overwrite existing customer/loan/account records. The source of truth for old loans is preserved; no backdated interest is added to old contracts automatically.
6. Run `php bin/preflight_cms_accounting_v8.php`, `php bin/preflight_product_subaccounts_v7.php`, `php tests/run.php`, and all existing V7 acceptance/preflight steps. Halt on ANY preflight error, missing GL account, branch access leak, event mismatch, duplicate debit or unbalanced journal. Schema checks are not a substitute for staging financial UAT.
7. Test with mock members and controlled funds. Only then enable approved RD/FD plans, configure future loan interest rates, and turn on approved accounting policy/fees. Do not enable automated charges on real customer accounts before approval; consent/evidence and legally permitted tax treatment are required.
8. Interest is posted on repayment automatically as of the current **UTC** accounting day. For daily interest on idle loans/RD/FD, set `PRODUCT_INTEREST_CRON_ENABLED=1` only after sign-off, then schedule `php /ABSOLUTE/PRIVATE/PATH/bin/product_interest_job.php` once daily after accounting-day rollover. Run repeatedly only if `remaining_may_exist` indicates a pending batch. Do not invoke via HTTP. **This environment did not validate a live MySQL connection or execute bank UAT.**
9. Recheck app service-worker cache updates; sign in again to each panel. Deploy to production only after reconciliation and controlled UAT sign-off; keep rollback backup.

## Example end-to-end checks BEFORE any live money

- With one verified customer, create two new loan applications and RD and FD accounts. All four JLV internal subaccounts are distinct, each customer statement shows only that customer's accounts; Branch B cannot read Branch A account or statement; Collection can see loans but not FD/RD.
- Change a loan-product rate from Super Admin; verify old loan rate snapshot does not change and new loan captures the new rate. Disburse into an active savings/current account. Verify the same amount in loan GL, product event and customer posted balance; no disbursement to a FULL-held source account.
- One-day accrual is proportional to principal and frozen rate, idempotent on same day; repayments apply to accrued interest, then principal; loan closes only when both are zero. Two simultaneous repayments must not double-credit the receivable. Attempt overpayment: must reject (not silently retain excess cash).
- GOLD loan disbursement before collateral record: must reject. Validate actual gold appraisal/custody and Super Admin approval; after independent verification, test approved disbursement.
- RD funding from another customer's account, an RD/FD source account, a debit-held account or insufficient balance: must reject. Submit same request_key twice: second must reject and no second ledger posting. FD second contribution: must reject.
- Interest runs before/after RD contributions without retroactively applying increased principal; maturity closure before date must reject, closure after date must post principal and payable interest against customer deposits, then repeated closure must reject. Test held destination account and branch/customer mismatch.
- Compare opening + principal movements + interest movements = current per-product balance and GL totals, test manual fees/GST/negative-fee receivables remain controlled by old V8 engine; test old V7 loans and old V7 deposit opening flows separately; no historical recalculation.
- Verify PDF includes ALL rows for a product with more than 75 events and branch/customer access enforced at **API/session level**, not only hidden buttons.

## IMPORTANT limitations / not supplied by the ZIP

- **No automatic bank-issued product virtual account allocation**, automatic incoming bank payment settlement, gold appraisal provider integration, direct bank disbursement, or real bank API credentials. Existing IEC is a bank operator-confirmation workflow, not general loan/RD bank-VA allocation.
- Existing pre-upgrade loans/deposits are not automatically converted/backfilled with historical product-ledger interest: an auditor-approved account-by-account opening-balance and contractual-rate reconciliation is necessary.
- The old V7 Account Opening > RD/FD screens remain as legacy paths. To use the new per-product ledger, use the **Product Ledgers > Open RD/FD** workflow. Do not open the *same deposit* in both old and new flows; dual use could double-count liabilities. Migrating all legacy scheme codes (TD/DDS/MIS/PP/BOND and other special payout plans), recurring RD automatic mandates, overdue installment schedule, FD reinvestment, premature closure, interest capitalization/payout frequency, TDS, withholding, regulatory caps, collateral release workflow, statutory loan schedule disclosures and external credit bureau consent requires contract- and product-specific decisions. Such unsupported features are NOT silently invented/enabled.
- HTML-backed Android/iPhone/Collection apps here are PWAs, not signed Android APK/AAB or iOS App Store packages. No production security penetration test, real DB financial/UAT reconciliation or independent accounting/legal review has been completed here.

## Main developer paths

- New schema: `database/product_subaccounts_v7.sql`; migration `bin/migrate_product_subaccounts_v7.php`.
- Backend: `src/Domain/ProductSubaccounts.php`, updated `src/Domain/LoanService.php`, `src/Http/Api.php`; paginated PDF `src/Core/ProductStatementPdf.php`.
- New Super Admin menu `Product Ledger / Loans / RD / FD`; Branch Admin menu `RD / FD / Product Ledgers`; Customer & Collection statement screens; existing `CMS Accounting & Holds` remains.
- Product preflight: `bin/preflight_product_subaccounts_v7.php`; daily disabled-by-default CLI job: `bin/product_interest_job.php`.
