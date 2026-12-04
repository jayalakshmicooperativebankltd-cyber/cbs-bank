# c13 status 2026-12-03 (on staging, all green)
- Phase 4 Shop Alerts staff: tables merchant_alert_profiles/staff, routes /api/customer/alert-staff/*, /api/customer/alert-accounts (own ACTIVE savings id+no). Add/verify/resend/remove/away tested. Max 5, OTP hashed, 5-try lock 15 min, resend 60s + 5/day.
- Fix: wrong OTP now 422 (401 wiped login token).
- Global API loading bar on all 7 portals (api.js wraps apiCore; CSS in app.css).
- Files in filechanges/changes13. NOT on live.
- Blocked: QR API + Smart Collect not enabled on MID (both "URL not found"). Asked on Razorpay thread.
- Todo: Phase 3 owner alert (needs Android app + FCM), auto-redirect to login on 401, remove pw-helper inline CSS injection, slow /api/customer/accounts (N+1 queries), Gmail SMTP alerts (needs phone for 2-step).
- SMS: staff OTP uses DLT template #29 (1777179480981096122, header JLKCBK), live .env already correct. Staging copied SMS_* from live; smslogin.co rejects staging IP 216.10.252.22 (not registered) -> asked support. Staging OTP_TEST_MODE=1 until whitelisted. bin/sms_worker.php (c13 staff OTP branch) added to changes13 - must deploy with c13.

# c14 (2026-12-04) Smart Collect 2.0 code, on staging, flag OFF
- Razorpay (Archana/Nischith) reply: merchant can create VAs + webhooks; "VA only NEFT/RTGS". Docs: Smart Collect = NEFT/RTGS/IMPS; Smart Collect 2.0 adds VPA (UPI) receiver + QR. Asked Razorpay to enable Smart Collect 2.0 (bank_account+vpa+qr_code) + custom descriptors on MID. API still "URL not found".
- c14: identifier with ["bank_account","vpa"] when RAZORPAY_VA_VPA_ENABLED=1 (default off). Map by VA id, then exact single receiver account_number/VPA (fixes bank-made ZJMACS mapping). Ambiguous -> EXCEPTION/AMBIGUOUS_RECEIVER, none -> EXCEPTION/UNKNOWN_QR. Ref: upi=acquirer_data.rrn, bank_transfer=UTR. New cols vpa_address, qr_credit_events.method/payer_vpa. Customer route /api/customer/savings-qr/{id}/vpa-qr.svg.
- Staging: migration done, tests pass, webhook fake sig 401. Turn flag ON only after Razorpay enables Smart Collect 2.0.
- Yeedipay TEST webhook (customer.yeedipay.in) auto-disabled by Razorpay 03 Dec; KEEP it (needed until new URL whitelisted). Do not re-enable until Yeedipay endpoint returns 2xx.

# c15 (2026-12-04) security + shop poster, on staging
- Security scan staging: .env/.sql/src/bin/.git/error_log blocked; CSP/nosniff/XFO/no-referrer ok; login 429 after 10; APIs 401 without token.
- public/.htaccess (in changes14): always HTTP->HTTPS 301 + HSTS. Tested OK on staging. Backup public/.htaccess.bak.
- c15: MFA enforced for SUPER_ADMIN/ADMIN when MFA_ENFORCE=1 (default on in production). ENROLL ALL ADMINS (bin/mfa_enroll.php) BEFORE LIVE or they are locked out. Unknown payment link -> 200 + parked UNKNOWN_LINK (no credit). 401 -> login screen in all portals. pw-helper inline style removed. bin/deploy_exclude.txt (dev files not to deploy).
- Shop poster: My QR -> "Print shop poster" (all savings accounts), poster.php A5; shows "QR activation pending" until Smart Collect 2.0 enabled.
- Live APP_ENV=production confirmed.
- Asset versions now c15-1 (api.js all portals), customer-web app.js c15-2.
- Alerts email: alert_watch.php sends via Gmail SMTP (SSL 465) as jayalakshmibankltd@gmail.com (2-step on, App Password "CBS alerts" in staging .env SMTP_*). --test-mail OK 2026-12-04. Errors log only step name, never data. Old app password on cooperative account to be deleted. For live: same SMTP_* lines + cron.
