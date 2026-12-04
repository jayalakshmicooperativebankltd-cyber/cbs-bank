# LIVE DEPLOY PLAN - centralcore.jlkcbank.in (c10..c16)
Live now runs changes5. Needs Karthik written OK. Do in a quiet hour. Never touch collections.jlkcbank.in.

## 0. Before (day before)
- [ ] Karthik OK in writing.
- [x] DONE 2026-12-04: Disable test admins on live: UPDATE users SET active=0 WHERE username IN ('TEST_SUPERADMIN','TEST_ADMIN');
- [ ] MFA: 7 real admins have mfa_enabled=0 (SUPERADMIN001/002, ADMIN001, madhapur, kphb, VIZAG, GUNTUR). Deploy with MFA_ENFORCE=0, enroll each (php bin/mfa_enroll.php USER, person present with authenticator app), then set MFA_ENFORCE=1 when all = 1.
- [x] Diff live vs local code: DONE 2026-12-04. Live = c10+c11, no live-only edits. Safe to overwrite.
      on server: cd ~/centralcore.jlkcbank.in && find src public bin -type f -newer public/index.php | head -50
- [ ] Confirm live .env: APP_ENV=production, SMS_DLT_OTP_ID=1777179480981096122.

## 1. Backup (must pass before step 2)
- [ ] cPanel Backup: download DB dump of pimfi131_cbs_jlkc_bankk.
- [ ] Terminal: cd ~ && tar czf centralcore_backup_$(date +%F_%H%M).tgz --exclude=storage/logs centralcore.jlkcbank.in
- [ ] Note size of both. Keep them off public_html.

## 2. Upload code
- [ ] Build one zip from local src public bin database tests config branding, EXCLUDING: .env*, storage/, filechanges/, android-sms-relay*, *.zip, *.orig, *.bak, files in bin/deploy_exclude.txt.
- [ ] Upload to ~/centralcore.jlkcbank.in/, extract with overwrite. Do NOT overwrite live .env.
- [ ] Permissions: find src public bin database tests config branding -type d -exec chmod 755 {} \; ; same -type f 644; chmod 600 .env
- [ ] php -l on changed PHP. curl https://centralcore.jlkcbank.in/api/health -> status ok.

## 3. Migrations (additive, safe to re-run)
- [ ] for f in bin/migrate_*.php; do echo == $f; php $f 2>&1 | tail -2; done   (skip migrate_missing.php)
- [ ] php bin/migrate_order_client_reference.php (again, after shared_link_payments)
- [ ] Tests: customer_va_payment_status, merchant_alert_staff, smart_collect_2, security_c15, customer_accounts_batch -> 0 failed.

## 4. Config (.env, add only)
- [ ] public/.htaccess (HTTPS + HSTS). Backup old first.
- [ ] SMTP_HOST/PORT/USER/PASSWORD + ALERT_EMAIL=jayalakshmibankltd@gmail.com
- [ ] RAZORPAY_VA_VPA_ENABLED stays OFF until Razorpay enables Smart Collect 2.0.
- [ ] Do NOT set OTP_TEST_MODE. Set MFA_ENFORCE=0 on deploy day; switch to 1 after all admins enrolled.

## 5. Crons (cPanel, every 5 / 15 min)
- [ ] */5  php .../centralcore.jlkcbank.in/bin/reconcile_razorpay_payment_links.php >> .../storage/logs/rzp_links.log 2>&1
- [ ] */5  php .../bin/reconcile_razorpay_checkout_order.php >> .../storage/logs/rzp_orders.log 2>&1
- [ ] */15 php .../bin/alert_watch.php >> .../storage/logs/alert_watch.log 2>&1
- [ ] Keep existing sms_worker cron.

## 6. Smoke test (live, real money Rs 1)
- [ ] Super admin login with MFA works.
- [ ] Customer login, My Accounts loads, last 10 txns show IST.
- [ ] Rs 1 Pay-by-Link from CBS -> credited, receipt page, webhook 200.
- [ ] Fake webhook signature -> 401. http -> https 301.
- [ ] php bin/alert_watch.php --test-mail -> received.

## 7. Rollback (if anything fails)
- [ ] Restore files: tar xzf centralcore_backup_*.tgz (to a temp dir, copy back).
- [ ] DB: new tables/columns are additive; old code ignores them. Restore DB dump only if data damaged.
- [ ] Remove new crons.
