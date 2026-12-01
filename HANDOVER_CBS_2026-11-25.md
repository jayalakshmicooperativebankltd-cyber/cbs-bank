# HANDOVER. JAYALAKSHMI CBS. 2026-11-25

Me write this. New account read this. Then resume.
No secrets in this file. Secrets stay in `.env` only.

---

## 1. What project is

Core banking system. PHP. One society.
Entity. JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT AND CREDIT SOCIETY LTD.
Reg no. AMC/VSP/DCO/2013/3010.

Central server is only ledger. All portals talk to it over HTTPS.
Portals. Super Admin. Branch Admin. Customer Web. Android PWA. iOS PWA. Collection PWA.
Live URL. https://centralcore.jlkcbank.in/ (doc root `public/`).
Stack. PHP 8.2+. MySQL 8 or MariaDB. pdo_mysql. openssl. curl. No Node at runtime.
Playwright only for e2e tests.

## 2. Where code lives

Machine. DESKTOP-LVF7DT6 (Windows).
Folder. `D:\kar's CBS File\android-sms-relay`
Not a git repo. No GitHub. Patches live as folders.

Key paths.
- `src/` core code. `Core`, `Domain`, `Http`, `Zjmacs`.
- `public/` web portals and webhook.
- `bin/` CLI scripts. Migrations. Crons. Preflight.
- `database.sql` full schema dump.
- `filechanges/changes1` to `changes10`. Patch history. Newest is changes10.
- `karthik's File.zip` original source archive. CONTAINS `.env` WITH LIVE SECRETS. Keep private.
- `.env` live config. Has live Razorpay keys. Never share. Never paste in chat.

Run local.
```
Start MySQL in XAMPP.
Double-click START_CBS_WINDOWS.bat
Open http://127.0.0.1:8086/
(= php -S 127.0.0.1:8086 -t public public/router.php)
```
Local DB names seen. `jlkc_cbs_new`. Staging clone `jlkc_cbs_staging_v2test`.

## 3. Patch history. What done.

| Patch | What | State |
|---|---|---|
| changes1 | Loan terms patch. LoanService + Branch Admin loans UI | Built |
| changes2 | Charges and penalties pack. `CbsChargeCalculator.php` | Built |
| changes3 | SMS audit + SMS template pack (DLT) | Built |
| changes4 | Yeedipay checkout prefill patch | Built. Small |
| changes5 | Razorpay Checkout patch. Pay page. Collect page. Webhook confirm | ACTIVE app base per R4 note |
| changes6 | Branch Savings QR V1. Shared branch QR. SMS relay sample. 30/30 tests | Built. Not live tested |
| changes7 | Android SMS Relay app. Kotlin. Gradle. Source V1 + V2 zip | Built. APK in build folder |
| changes8 | Razorpay Smart Collect V1. Savings/Current VA. Reconcile cron | Built. 16/16 tests |
| changes9 | Same as changes8. Repacked with scope + safety notes | Installed in project |
| changes10 | Smart Collect V2. Multi product VA. Loan. Daily. Group. RD. FD | Built 2026-11-25. Tested on staging clone |

Other milestones in root docs.
- R3 loan servicing. Penalty. Waiver. Savings mandate. Loan PDF. See `R3_LOAN_SERVICING_SETUP.md`.
- R4 merge. Processing fees. Active app is `filechanges/changes5`. See `R4_MERGE_SETUP.md`.
- QR service V7. 28/28 pass. QR scan OK. See `FINAL_QR_VALIDATION_REPORT.txt`.
- Razorpay Payment Links. One-time links. Not permanent QR. See `COPY_PASTE_DEVELOPER_COMMANDS.md`.
- Payment to balance local test guide. See `LOCAL_PAYMENT_BALANCE_TEST.md`.

## 4. Latest work. changes10 (Smart Collect V2)

Adds 3 new tables only. No old table changed.
- `razorpay_product_virtual_accounts`
- `razorpay_va_provision_queue`
- `razorpay_va_exceptions`

Modified files. 7. Hashes in `filechanges/changes10/MANIFEST.json`.
`QrService.php`. `RazorpaySmartCollectReconciler.php`. `RazorpaySettings.php`. `Api.php`. `webhook/razorpay.php`. `super-admin/index.php`. `razorpay-keys.js`.

New files. `RazorpayVaProvisioner.php`. `RazorpayVaExceptions.php`. 2 SQL. 2 bin scripts. 1 test.

Tests passed.
- V2 integration. 76/76. Real MySQL staging clone. Razorpay faked.
- Core suite. 28/28.
- V1 patch. 16/16.
- Payment Link tests. PASS.

NOT tested. Real Razorpay API. Real UPI payment. HTTP webhook. UI in browser. Production.

BIG BLOCKER. Live Razorpay account has NO Smart Collect. `GET /v1/virtual_accounts` returns "URL not found". Nothing in changes8/9/10 works live until Razorpay or IndusInd enable it.

## 5. Rules. Do not break.

- Double entry always balanced.
- Branch isolation. Maker-checker. Maker cannot approve own item.
- Credit money only on verified provider result. HMAC webhook or authenticated reconcile.
- SMS relay is untrusted. Never credits money.
- Never trust payer notes. Never use cumulative `amount_paid`.
- Idempotency on every payment id.
- Unknown or bad payment goes to SUSPENSE or review queue. Never lost. Never auto credit.
- Group VA credits pool `GL2060` only. Member split stays manual.
- Refund does not auto reverse. Goes to maker-checker queue.
- Additive changes only. Never drop, truncate or alter live data.
- Staging first. Backup DB and files first. Production only with Karthik explicit OK.
- `ENABLE_REAL_BANK_RAILS=false` until bank UAT sign-off.
- `LOAN_RECOVERY_ENABLED=1` only after acceptance.
- Keep existing UI design. Keep existing SMS bodies.

## 6. Open work. Next steps.

1. Install changes10 on staging. Backup first.
   `php bin/migrate_razorpay_smart_collect_multi.php`
2. Get Razorpay to enable Smart Collect on live account. Confirm settlement account and co-operative permission.
3. Razorpay Dashboard webhooks. Tick `virtual_account.credited`, `refund.processed`, `refund.created`.
4. Super Admin. Smart Collect ON only after step 2. Auto-create OFF until UAT done.
5. Pay Rs 1 per product on staging. Check balance, receipt, SMS, journal.
6. Add crons. Reconcile every 5 min. Provision every 15 min. Windows Task Scheduler or cPanel. Commands in changes10 `README.md` section 7.
7. Get written group member-split rule. Then automate split.
8. Agree refund and chargeback reversal procedure.
9. HTTP and browser test of new "Smart Collect V2" Super Admin screen.
10. Arrow screenshots not made yet. Need screenshots of deployed screen.

Older pending items.
- QR V7. Run `php bin/migrate_qr_service_v7.php` and `php bin/preflight_qr_service_v7.php` on server with pdo_mysql.
- R3. Add DLT template IDs `SMS_DLT_LOAN_PENALTY_ID`, `SMS_DLT_LOAN_WAIVER_ID`. Schedule `bin/loan_recovery_job.php` daily.
- Branch Savings QR. Needs bank callback reference echo UAT before auto credit.
- Payment gateway application PDF exists in root (real + dummy filled). Status unknown. Ask Karthik.

## 7. Security warning

`.env` and `karthik's File.zip` hold LIVE Razorpay secrets. Earlier patches flagged this.
Rotate live keys if zip was ever shared. Do not upload zip anywhere.

## 8. How to resume on new account

1. New Claude project. Connect device DESKTOP-LVF7DT6. Approve folder `D:\kar's CBS File\android-sms-relay`.
2. Give Claude this file first. Say "read HANDOVER_CBS_2026-11-25.md, resume from section 6".
3. Read `filechanges/changes10/README.md` and `TEST_RESULTS.txt` for V2 detail.
4. Pick one item from section 6. One task per prompt. Cheap.

## 9. Working style Karthik wants

- Blunt. Short. No fluff. Push back on bad ideas.
- Credits tight. Ask questions first. Then work. No subagents. No long runs unless asked.
- Telugu install docs are used for developers (`INSTALL_TELUGU.md` style).

Usage snapshot 2026-11-25. Weekly 95% used. Resets 8:30 PM. 5-hour 53%. Resets 3:20 PM.
