<?php
/**
 * Apply joint-account schema to the configured DB (from .env).
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Jayalakshmi\Core\Env;
use Jayalakshmi\Core\Database;

$host = Env::get('DB_HOST', '127.0.0.1');
$port = Env::get('DB_PORT', '3306');
$name = Env::get('DB_NAME', '');
$user = Env::get('DB_USER', 'root');
$pass = Env::get('DB_PASSWORD', '');

echo "DB: {$user}@{$host}:{$port}/{$name}\n";

$db = Database::fromEnv();
$pdo = $db->pdo();

$added = [];
$skipped = [];
$errors = [];

$ensureCol = function (string $table, string $col, string $ddl) use ($db, $pdo, &$added, &$skipped, &$errors): void {
    try {
        $exists = $db->fetchOne("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($col));
        if ($exists) {
            $skipped[] = "$table.$col";
            return;
        }
        $pdo->exec($ddl);
        $added[] = "$table.$col";
    } catch (Throwable $e) {
        $errors[] = "$table.$col: " . $e->getMessage();
    }
};

// Core opening-request columns used by Branch Admin account module
$ensureCol('account_opening_requests', 'opening_date', "ALTER TABLE account_opening_requests ADD COLUMN opening_date DATE NULL");
$ensureCol('account_opening_requests', 'plan_code', "ALTER TABLE account_opening_requests ADD COLUMN plan_code VARCHAR(80) NULL");
$ensureCol('account_opening_requests', 'account_holder', "ALTER TABLE account_opening_requests ADD COLUMN account_holder VARCHAR(16) NULL DEFAULT 'ONE'");
$ensureCol('account_opening_requests', 'mandate_operation', "ALTER TABLE account_opening_requests ADD COLUMN mandate_operation VARCHAR(32) NULL DEFAULT 'SINGLE'");
$ensureCol('account_opening_requests', 'payment_type', "ALTER TABLE account_opening_requests ADD COLUMN payment_type VARCHAR(24) NULL");
$ensureCol('account_opening_requests', 'advisor_code', "ALTER TABLE account_opening_requests ADD COLUMN advisor_code VARCHAR(40) NULL");
$ensureCol('account_opening_requests', 'company_name', "ALTER TABLE account_opening_requests ADD COLUMN company_name VARCHAR(250) NULL");
$ensureCol('account_opening_requests', 'account_title', "ALTER TABLE account_opening_requests ADD COLUMN account_title VARCHAR(250) NULL");
$ensureCol('account_opening_requests', 'entity_type', "ALTER TABLE account_opening_requests ADD COLUMN entity_type VARCHAR(40) NULL");
$ensureCol('account_opening_requests', 'entity_pan', "ALTER TABLE account_opening_requests ADD COLUMN entity_pan VARCHAR(20) NULL");
$ensureCol('account_opening_requests', 'entity_registration_no', "ALTER TABLE account_opening_requests ADD COLUMN entity_registration_no VARCHAR(80) NULL");
$ensureCol('account_opening_requests', 'gstin', "ALTER TABLE account_opening_requests ADD COLUMN gstin VARCHAR(20) NULL");
$ensureCol('account_opening_requests', 'registered_address', "ALTER TABLE account_opening_requests ADD COLUMN registered_address VARCHAR(255) NULL");
$ensureCol('account_opening_requests', 'entity_kyc_status', "ALTER TABLE account_opening_requests ADD COLUMN entity_kyc_status VARCHAR(24) NOT NULL DEFAULT 'NOT_REQUIRED'");

$ensureCol('accounts', 'account_title', "ALTER TABLE accounts ADD COLUMN account_title VARCHAR(250) NULL");
$ensureCol('accounts', 'mandate_operation', "ALTER TABLE accounts ADD COLUMN mandate_operation VARCHAR(32) NULL");
$ensureCol('accounts', 'entity_type', "ALTER TABLE accounts ADD COLUMN entity_type VARCHAR(40) NULL");

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS account_parties (
        id BIGINT NOT NULL AUTO_INCREMENT,
        request_id BIGINT NOT NULL,
        account_id BIGINT NULL,
        branch_id BIGINT NOT NULL,
        linked_customer_id BIGINT NULL,
        party_role VARCHAR(32) NOT NULL,
        holder_order INT NOT NULL DEFAULT 1,
        full_name VARCHAR(150) NOT NULL,
        father_name VARCHAR(150) NULL,
        dob DATE NULL,
        mobile VARCHAR(20) NULL,
        email VARCHAR(120) NULL,
        pan VARCHAR(20) NULL,
        aadhaar_masked VARCHAR(20) NULL,
        address VARCHAR(255) NULL,
        designation VARCHAR(80) NULL,
        is_signatory TINYINT(1) NOT NULL DEFAULT 1,
        kyc_status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
        branch_verified_by BIGINT NULL,
        branch_verified_at DATETIME NULL,
        approved_by BIGINT NULL,
        approved_at DATETIME NULL,
        approval_note VARCHAR(255) NULL,
        created_by BIGINT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY ix_account_parties_request (request_id),
        KEY ix_account_parties_account (account_id),
        KEY ix_account_parties_branch (branch_id),
        KEY ix_account_parties_kyc (kyc_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $added[] = 'table:account_parties (ensured)';
} catch (Throwable $e) {
    $errors[] = 'account_parties: ' . $e->getMessage();
}

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS account_party_documents (
        id BIGINT NOT NULL AUTO_INCREMENT,
        party_id BIGINT NOT NULL,
        document_type VARCHAR(40) NOT NULL,
        document_ref VARCHAR(80) NULL,
        file_name VARCHAR(255) NULL,
        mime_type VARCHAR(120) NULL,
        storage_path VARCHAR(500) NULL,
        file_size INT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'UPLOADED',
        uploaded_by BIGINT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY ix_party_docs_party (party_id),
        KEY ix_party_docs_type (document_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $added[] = 'table:account_party_documents (ensured)';
} catch (Throwable $e) {
    $errors[] = 'account_party_documents: ' . $e->getMessage();
}

// Backfill account_title / mandate from opening requests where account exists
try {
    $n = $pdo->exec("UPDATE accounts a
        INNER JOIN account_opening_requests r ON r.account_id = a.id
        SET a.account_title = COALESCE(NULLIF(a.account_title,''), NULLIF(r.account_title,''), NULLIF(r.company_name,''), a.account_title),
            a.mandate_operation = COALESCE(NULLIF(a.mandate_operation,''), NULLIF(r.mandate_operation,''), a.mandate_operation),
            a.entity_type = COALESCE(NULLIF(a.entity_type,''), NULLIF(r.entity_type,''), a.entity_type)
        WHERE r.account_id IS NOT NULL");
    $added[] = "backfill accounts from requests (rows touched≈$n)";
} catch (Throwable $e) {
    $errors[] = 'backfill: ' . $e->getMessage();
}

echo "\n=== ADDED / ENSURED ===\n";
foreach ($added as $x) echo " + $x\n";
echo "\n=== ALREADY PRESENT ===\n";
foreach ($skipped as $x) echo " = $x\n";
if ($errors) {
    echo "\n=== ERRORS ===\n";
    foreach ($errors as $x) echo " ! $x\n";
}

echo "\n=== VERIFY ===\n";
foreach (['account_opening_requests' => ['account_title','account_holder','mandate_operation','company_name','entity_type','entity_pan','gstin','registered_address','entity_kyc_status','opening_date','plan_code','payment_type'],
          'accounts' => ['account_title','mandate_operation','entity_type']] as $table => $cols) {
    $have = [];
    try {
        $rows = $db->fetchAll("SHOW COLUMNS FROM `$table`");
        foreach ($rows as $r) $have[strtolower($r['Field'])] = true;
    } catch (Throwable $e) {
        echo "$table: FAIL " . $e->getMessage() . "\n";
        continue;
    }
    foreach ($cols as $c) {
        echo ($have[strtolower($c)] ?? false) ? " OK $table.$c\n" : " MISSING $table.$c\n";
    }
}
$ap = $db->fetchOne("SHOW TABLES LIKE 'account_parties'");
$apd = $db->fetchOne("SHOW TABLES LIKE 'account_party_documents'");
echo ($ap ? " OK table account_parties\n" : " MISSING table account_parties\n");
echo ($apd ? " OK table account_party_documents\n" : " MISSING table account_party_documents\n");
$cnt = $db->fetchOne("SELECT COUNT(*) n FROM account_parties");
echo " account_parties rows: " . (int)($cnt['n'] ?? 0) . "\n";
echo "\nDone.\n";
