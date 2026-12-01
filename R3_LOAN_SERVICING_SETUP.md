# JAYALAKSHMI CBS V7 — Loan Servicing R3

Base: JAYALAKSHMI_CBS_V7_SMS_GATEWAY.zip. R3 contains the earlier R1/R2 changes. The diff and hashes target the original base. If R1/R2 or local edits are installed, compare and merge exact changes first.

## Deployment and verification

1. Back up CBS files and database. Test on an isolated database. Confirm the original files with BASE_SHA256SUMS.txt. Copy overlay/ files to matching CBS_ROOT paths. Existing CMS accounting, product ledger and SMS schema must already be installed.
2. Before using the screens, run from CBS_ROOT: php bin/migrate_loan_servicing.php. This also applies the R1 finance migration. On the staging PHP host lint changed PHP files with php -l and execute the scenarios below.
3. Super Admin → Product Ledgers contains loan product creation, final loan approval, recovery policy and waiver requests. Branch Admin → Loans contains proposed rate, Savings disbursement, Statement PDF, interest-only cash collection, debit consent and waiver request.
4. Savings mandate requires the member's active Savings account ID and a recorded debit consent reference. Revoking the mandate prevents future automatic debit. Keep the actual consent evidence with the Society.
5. Set the one-time fixed penalty and grace days per product using the Society's approved bylaws schedule. The batch assesses one charge when final due date plus grace has passed and principal still remains. It attempts all-or-nothing recovery of outstanding principal, unpaid accrued interest and assessed penalty. It checks account ownership, status, holds, limits and available balance. It never drives Savings negative. Uncollected penalty is shown in the separate loan charge record; penalty income is booked on actual collection. The Super Admin policy is read at run time and applies to eligible existing loans of an enabled product. Review existing loans before enabling a product.
6. Set LOAN_RECOVERY_ENABLED=1 in the private CBS .env only after acceptance. Schedule php /absolute/CBS_ROOT/bin/loan_recovery_job.php daily after UTC rollover, using the application PHP runtime and capturing output. The regular product interest cron stays separate. The existing LedgerService queues debit and repayment alerts. Configure approved SMS_DLT_LOAN_PENALTY_ID and SMS_DLT_LOAN_WAIVER_ID matching SmsAlertPolicy bodies, in addition to the existing SMS settings.
7. Branch interest collection quotes all unpaid interest through today's UTC accounting date. It accepts interest-only cash payments up to the amount then due, with server-side recalculation. It supports a monthly collection routine using the existing daily accrual; a historical month selector or retroactive repricing is not part of this build.
8. Branch Manager waiver request covers already-accrued unpaid interest. Super Admin approves or rejects. Approved amounts post a separate waiver entry. Subsequent interest uses the loan's previously approved rate. This version does not reprice an existing disbursed loan.
9. The independent loan PDF includes sanctioned and net figures, deductions when snapshotted, repayment schedule, product entries, penalty and approved waiver. It uses the existing authorized product PDF route.

## Acceptance cases

- New ordinary loan: proposed rate differs from final rate, Branch approval unavailable, Super Admin approves, only correct member Savings credited.
- Daily Finance: ₹10,000 gross, ₹1,000 deduction, ₹9,000 net, 100 dues of ₹100. No late charge on fully paid loan. After maturity plus grace with principal outstanding, rerunning the job must never post a second penalty or recovery.
- Revoked mandate, debit hold, wrong member account and insufficient available balance: no Savings debit. Validate capped transactions and partial prior repayments before enabling policies.
- Waiver: different checker; prevent approval exceeding outstanding interest; verify GL and SMS after gateway template setup.
- Download loan-only PDF and reconcile amounts to loan and Savings ledgers.
- Production deployment is separate. No live balances, jobs or gateway configuration were changed by preparing this package.
