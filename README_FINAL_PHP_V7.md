# JAYALAKSHMI SOCIETY CBS PHP V7 — CENTRAL SERVER

**Legal entity:** JAYALAKSHMI MUTUALLY AIDED CO-OPERATIVE THRIFT AND CREDIT SOCIETY LTD.  
**Registration No.:** AMC/VSP/DCO/2013/3010

## Runtime
- PHP 8.2+
- MySQL 8 / MariaDB equivalent
- Extensions: pdo_mysql, openssl, json
- Apache/cPanel compatible
- HTTPS mandatory in production
- No Node.js, Redis, Docker or WebSocket runtime required

## Authoritative architecture
The Central Server is the only authoritative database/ledger engine. Super Admin, Branch Admin, Customer Web, Android PWA, iOS PWA, Collection PWA and Core Status connect to the Central API through HTTPS.

Central API URL: `https://centralcore.jlkcbank.in`

## Critical controls
- double-entry ledger balance policy
- branch isolation
- maker-checker separation
- customer login only for existing, same-branch, KYC-verified customers
- customer financial transfer idempotency key required
- collection client request idempotency required
- real bank success is posted only after verified provider result
- failed provider result does not debit customer ledger
- token revocation, login lockout/rate limit, TOTP MFA, Argon2id where available
- explicit CORS allow-list for live portals
- EOD blocked unless branch audit passes
- audit log, reconciliation and receipt surfaces

## 452 service catalogue
The package preserves the 452-service catalogue: 427 internal workflow/report surfaces and 25 external connector surfaces. External connector surfaces remain locked unless provider credentials/UAT are explicitly enabled.

## Installation summary
1. Copy `.env.example` to `.env` and replace every placeholder secret/password.
2. Configure MySQL/MariaDB and HTTPS.
3. Run `php bin/install.php`.
4. Enroll MFA for privileged users with `php bin/mfa_enroll.php USERNAME`.
5. Run `php bin/preflight.php` and continue only when it prints `PREFLIGHT: PASS`.
6. Point `centralcore.jlkcbank.in` document root to `public/`.
7. Deploy the separate web/PWA packages to their documented domains.
8. Keep `ENABLE_REAL_BANK_RAILS=false` until official bank API credentials, certificates/IP whitelist, webhook/status specs and UAT sign-off are complete.

## Upgrade from V6
Back up the database first. Running `php bin/install.php` is additive for the new `field_visits` table and preserves existing tables because the schema uses `CREATE TABLE IF NOT EXISTS` / idempotent seed statements. Never delete the production database during an upgrade.
