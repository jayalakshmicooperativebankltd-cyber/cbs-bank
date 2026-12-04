# HANDOVER. JAYALAKSHMI CBS. 2026-12-01

No secrets here. Secrets stay in .env files only.
Previous handover: HANDOVER_CBS_2026-11-25.md

## 1. Done today

Local (C:\Users\HP\Desktop\25)
- Restored missing public/webhook/razorpay.php from .bak (same as staging bundle c10).
- .gitignore hardened: .env, zips, pdf, database.sql, storage, filechanges, *.orig, STAGING_ENV_TEMPLATE.txt excluded.
- Local .env webhook URLs point to collections.jlkcbank.in. Not changed. Local webhook test not possible. Test on staging instead.

GitHub
- Repo: jayalakshmicooperativebankltd-cyber/cbs-bank (branch main). Push as bank account, not kartik480.
- Pushed: base import + c12.

Staging (https://staging.jlkcbank.in, /home2/pimfi131/staging.jlkcbank.in, doc root /public)
- DB pimfi131_cbs_staging. PHP 8.3. Own .env with Razorpay TEST keys (600 perms).
- Code from local + config/ + branding/. Files 644, dirs 755.
- install.php run. All bin/migrate_*.php run OK. customer_va_payment_status_test 23/23.
- bin/migrate_missing.php fails (hardcoded local root DB). Dev leftover. Remove from repo and live.
- Users: SUPERADMIN001, a branch admin, test customers (JLCIF003000000001, ...0002).
- Razorpay TEST webhook -> /webhook/razorpay.php. Events: payment.captured, payment.failed, order.paid, payment_link.paid, refund.created, refund.processed.
- Crons (every 5 min): reconcile_razorpay_payment_links.php, reconcile_razorpay_checkout_order.php. Logs storage/logs/rzp_links.log, rzp_orders.log.
- Payment tests: Rs 1 and Rs 10 via pay link credited (balance_paise ok).
- Security: customer API without token = 401. Fake webhook signature = 401.
- No password lock on staging (team decision). OTP_TEST_MODE=1 there. Keep superadmin password strong.

c12 (filechanges/changes12, also on staging + GitHub)
1. Payment success receipt page: public/pay/index.php, public/collect/index.php. Print + Done.
2. KYC approval screen redesign: super-admin/assets/app.js (openKyc) + app.css.
3. Pay by Link dropdown loads on #pay-link deep link: customer-web/assets/app.js.
4. "Last refreshed" time on Refresh Status: customer-web/assets/app.js.
5. Password eye + confirm-password match: */assets/pw-helper.js, styles in */assets/app.css.
Note: portals CSP blocks JS-injected <style>. Put CSS in app.css.
Backups of old files: *.c11.orig next to each changed file.

## 2. Vendor
- Razorpay ticket 22183156 (Smart Collect on MID TnNhPukwTeeNzX, or IEC credit API). Opened 2026-12-01. Reply expected 4-8 business hours.
- Follow-up also sent to Archana Prasad / Prasanth Kumar.
- Proof: test-mode webhook list has no virtual_account.credited event.

## 3. Root causes found
- UPI not on dashboard: IEC VAs are bank-level. No Razorpay webhook fires. Needs Smart Collect or IEC API. Not a code bug.
- Staging 403 spinner: files were 700 from zip. Host shows parking page on 403. Fixed with chmod.
- Staging 500: config/ folder missing. Fixed.

## 4. Pending
1. Razorpay reply (ticket 22183156). Then VA Rs 1 test + VA crons (reconcile 5 min, provision 15 min).
2. Delete va_test.php from live collections/public. SECURITY.
3. Remove bin/migrate_missing.php from repo and live.
4. Tests: customer A cannot see B. Same order paid twice credits once. Paid link reopened shows "already completed".
5. Live deploy plan: c10 + c11 + c12 to centralcore (live runs changes5). Add 2 reconcile crons on live. Backup first. Karthik OK required.
6. Ask Karthik: Yeedipay webhook is on the same Razorpay MID (test mode). Expected?
7. If live API key was regenerated, update centralcore .env.

## 5. Rules (unchanged)
- Never touch/share local .env or root zips (live keys).
- Never deploy centralcore files into collections.
- Additive only. Staging first. Backup first.

## 6. Update 2026-12-02
- LIVE webhook (collections.jlkcbank.in/webhook/razorpay.php) was 401 "invalid signature" from ~1 Dec 4 PM to 2 Dec 11:16 AM. Dashboard secret did not match collections .env. Fix: deleted old webhook, created new one (all 55 events) with secret pasted from .env. Now 200 ok. Old webhook deleted.
- Money check: pay_U6kIz5soqSL1yT (Rs 200, 1 Dec) = centralcore razorpay_orders id 81 PAID. pay_U6QDHdRJx1UjLm (Rs 200, 30 Nov) = id 79 PAID. No loss. Live payments credit via centralcore confirm; collections only logs.
- Live CBS DB = pimfi131_cbs_jlkc_bankk. Collections DB = pimfi131_jlk_gateway (no reconcile script; do NOT run tools/expire_orders.php blindly).
- Razorpay MID shared with Yeedipay (yeedipay test webhook on same account).
- Staging: webhook secret placeholder replaced. Ran database/collection_api_v1.sql (collection_api_clients was missing on staging only; live already has it).
- Vendor: tickets 22183156 (ZJMACS link) + 22185646 (webhook details). IndusInd (Prasanth): ZJMACS = VA, webhook, LIVE ONLY. Razorpay still checking.
- Code gap (c13, build after real payload): reconciler maps by our own rzp va_ id and digits-only VA number. Bank-made ZJMACS VAs (letters) will go to SUSPENSE. Need match by receivers[].account_number -> member IEC number.
- va_test.php: removed from live collections (URL returns 404) on 2026-12-02.

## 7. Update 2026-12-03
- Webhook 401s after fix = retries of deleted old webhook (same Razorpay IPs 52.66.75.174 / 52.66.76.63). Stopped 03 Dec 02:56. New webhook all 200. Alert email on webhook: jayalakshmibankltd+1@gmail.com.
- New bin/alert_watch.php (read-only): paid-not-credited orders, new CBS_ERROR lines, new suspense/VA-review rows. On staging, dry-run OK. Cron every 15 min -> storage/logs/alert_watch.log. ALERT_EMAIL set in staging .env.
- PHP mail() returns true but Gmail drops it: all jlkcbank.in domains have NO SPF/DKIM/DMARC (cPanel Email Deliverability; DNS hosted outside cPanel). Fix later at registrar (also affects customer emails).
- TODO tomorrow: turn on Gmail 2-Step (needs phone 0984866xxxx), create App Password "CBS alerts", add SMTP_HOST/PORT/USER/PASSWORD to staging .env, switch alert_watch to Gmail SMTP, test, then live with Karthik OK.
- Razorpay follow-up email sent 03 Dec (tickets 22183156, 22185646). Ask Prasanth to push from bank side. Escalate if no reply by 04 Dec noon.

## 8. NEW FEATURE (scoping, no code yet): member static QR + soundbox alerts (2026-12-03)
- CEO approved. Printed static QR per member account (Savings first; Current optional). Payment -> verified credit to CBS account -> sound + message on owner phone. Staff up to 5 (alerts only, OTP-confirmed by mobile, server-enforced max 5), owner "Away" toggle.
- Rail: Razorpay QR Codes (menu present). UNVERIFIED: no qr_code.* events seen in webhook lists. Run read-only GET /v1/payments/qr_codes on staging. Ask on existing ticket: enable QR API + qr_code.credited on MID TnNhPukwTeeNzX, confirm per-member QRs allowed.
- RULE: sound only after verified ledger POST. Never on authorized/webhook receipt.
- Phases: 1 QR print, 2 credit to CBS, 3 owner alert, 4 staff, 5 payout to outside bank (RazorpayX, separate onboarding, maker-checker, NOT in first build).
- Open: native Android app vs PWA (voice needs native + FCM). Owner+staff alert rule when Away. Savings vs Current policy = CEO/auditor decision.
- Reuse QrService (provision/printData/svg), qr_profiles, qr_credit_events, BranchSavingsQr. Do not reuse Yeedipay soundbox app (separate product).
- Live centralcore has no sound_alert code (tables only). Still diff live vs local code before c10-c12 deploy.
