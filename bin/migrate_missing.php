<?php
declare(strict_types=1);
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;dbname=jlkc_cbs5;charset=utf8mb4','root','',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
]);

function cols(PDO $pdo,string $table): array {
    $st=$pdo->query("SHOW COLUMNS FROM `$table`");
    $out=[];
    foreach($st as $r) $out[strtolower($r['Field'])]=$r;
    return $out;
}
function hasTable(PDO $pdo,string $table): bool {
    $st=$pdo->prepare("SHOW TABLES LIKE ?");
    $st->execute([$table]);
    return (bool)$st->fetch();
}
function addCol(PDO $pdo,string $table,string $col,string $ddl,array &$log): void {
    $c=cols($pdo,$table);
    if(isset($c[strtolower($col)])) { $log[]="OK $table.$col"; return; }
    $pdo->exec($ddl);
    $log[]="ADDED $table.$col";
}
function widen(PDO $pdo,string $table,string $col,string $ddl,array &$log): void {
    $c=cols($pdo,$table);
    if(!isset($c[strtolower($col)])) { $pdo->exec(str_replace('MODIFY','ADD',$ddl)); $log[]="ADDED $table.$col"; return; }
    $pdo->exec($ddl);
    $log[]="WIDENED $table.$col";
}

$log=[];

$expected=[
    'customers'=>[
        'father_name'=>"ALTER TABLE customers ADD COLUMN father_name VARCHAR(120) NULL",
        'email'=>"ALTER TABLE customers ADD COLUMN email VARCHAR(120) NULL",
        'dob'=>"ALTER TABLE customers ADD COLUMN dob DATE NULL",
        'customer_type'=>"ALTER TABLE customers ADD COLUMN customer_type VARCHAR(24) NULL",
        'status'=>"ALTER TABLE customers ADD COLUMN status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE'",
        'kyc_verified_by'=>"ALTER TABLE customers ADD COLUMN kyc_verified_by INTEGER NULL",
        'kyc_verified_at'=>"ALTER TABLE customers ADD COLUMN kyc_verified_at DATETIME NULL",
        'kyc_branch_remarks'=>"ALTER TABLE customers ADD COLUMN kyc_branch_remarks VARCHAR(255) NULL",
        'kyc_approved_by'=>"ALTER TABLE customers ADD COLUMN kyc_approved_by INTEGER NULL",
        'identity_doc_ref'=>"ALTER TABLE customers ADD COLUMN identity_doc_ref VARCHAR(64) NULL",
        'address_doc_ref'=>"ALTER TABLE customers ADD COLUMN address_doc_ref VARCHAR(64) NULL",
        'approval_status'=>"ALTER TABLE customers ADD COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT 'APPROVED'",
        'approval_note'=>"ALTER TABLE customers ADD COLUMN approval_note VARCHAR(255) NULL",
        'approved_at'=>"ALTER TABLE customers ADD COLUMN approved_at DATETIME NULL",
        'member_id'=>"ALTER TABLE customers ADD COLUMN member_id VARCHAR(32) NULL",
    ],
    'customer_bank_info'=>[
        'bank_cust_id'=>"ALTER TABLE customer_bank_info ADD COLUMN bank_cust_id VARCHAR(64) NULL",
        'account_type'=>"ALTER TABLE customer_bank_info ADD COLUMN account_type VARCHAR(24) NULL",
        'virtual_account_number'=>"ALTER TABLE customer_bank_info ADD COLUMN virtual_account_number VARCHAR(64) NULL",
        'account_holder_name'=>"ALTER TABLE customer_bank_info ADD COLUMN account_holder_name VARCHAR(120) NULL",
        'bank_branch'=>"ALTER TABLE customer_bank_info ADD COLUMN bank_branch VARCHAR(120) NULL",
        'created_by'=>"ALTER TABLE customer_bank_info ADD COLUMN created_by INTEGER NULL",
    ],
    'account_opening_requests'=>[
        'opening_date'=>"ALTER TABLE account_opening_requests ADD COLUMN opening_date DATE NULL",
        'plan_code'=>"ALTER TABLE account_opening_requests ADD COLUMN plan_code VARCHAR(32) NULL",
        'account_holder'=>"ALTER TABLE account_opening_requests ADD COLUMN account_holder VARCHAR(16) NULL",
        'mandate_operation'=>"ALTER TABLE account_opening_requests ADD COLUMN mandate_operation VARCHAR(32) NULL",
        'payment_type'=>"ALTER TABLE account_opening_requests ADD COLUMN payment_type VARCHAR(24) NULL",
        'advisor_code'=>"ALTER TABLE account_opening_requests ADD COLUMN advisor_code VARCHAR(64) NULL",
        'company_name'=>"ALTER TABLE account_opening_requests ADD COLUMN company_name VARCHAR(120) NULL",
        'decided_by'=>"ALTER TABLE account_opening_requests ADD COLUMN decided_by INTEGER NULL",
        'decision_note'=>"ALTER TABLE account_opening_requests ADD COLUMN decision_note VARCHAR(255) NULL",
        'account_id'=>"ALTER TABLE account_opening_requests ADD COLUMN account_id INTEGER NULL",
        'decided_at'=>"ALTER TABLE account_opening_requests ADD COLUMN decided_at DATETIME NULL",
    ],
    'accounts'=>[
        'approval_status'=>"ALTER TABLE accounts ADD COLUMN approval_status VARCHAR(24) NULL",
        'approved_at'=>"ALTER TABLE accounts ADD COLUMN approved_at DATETIME NULL",
        'minimum_balance_paise'=>"ALTER TABLE accounts ADD COLUMN minimum_balance_paise BIGINT NOT NULL DEFAULT 0",
    ],
    'users'=>[
        'employee_role_id'=>"ALTER TABLE users ADD COLUMN employee_role_id INTEGER NULL",
        'display_name'=>"ALTER TABLE users ADD COLUMN display_name VARCHAR(120) NULL",
        'mfa_enabled'=>"ALTER TABLE users ADD COLUMN mfa_enabled TINYINT NOT NULL DEFAULT 0",
        'mfa_secret_enc'=>"ALTER TABLE users ADD COLUMN mfa_secret_enc TEXT NULL",
        'failed_login_count'=>"ALTER TABLE users ADD COLUMN failed_login_count INTEGER NOT NULL DEFAULT 0",
        'locked_until'=>"ALTER TABLE users ADD COLUMN locked_until DATETIME NULL",
        'last_login_at'=>"ALTER TABLE users ADD COLUMN last_login_at DATETIME NULL",
    ],
];

foreach($expected as $table=>$cols){
    if(!hasTable($pdo,$table)){
        $log[]="MISSING TABLE $table";
        continue;
    }
    foreach($cols as $col=>$ddl) addCol($pdo,$table,$col,$ddl,$log);
}

if(hasTable($pdo,'customer_bank_info')){
    $c=cols($pdo,'customer_bank_info');
    $type=strtolower((string)($c['ifsc']['Type']??''));
    if(preg_match('/varchar\((\d+)\)/',$type,$m) && (int)$m[1]<32){
        $pdo->exec("ALTER TABLE customer_bank_info MODIFY COLUMN ifsc VARCHAR(32) NOT NULL");
        $log[]="WIDENED customer_bank_info.ifsc to VARCHAR(32)";
    } else {
        $log[]="OK customer_bank_info.ifsc ($type)";
    }
}

$creates=[
    'deposit_schemes'=>"CREATE TABLE IF NOT EXISTS deposit_schemes (
        code VARCHAR(32) NOT NULL, name VARCHAR(120) NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0, active TINYINT NOT NULL DEFAULT 1, PRIMARY KEY (code)
    )",
    'deposit_plans'=>"CREATE TABLE IF NOT EXISTS deposit_plans (
        id INTEGER NOT NULL AUTO_INCREMENT, scheme_code VARCHAR(24) NOT NULL, plan_code VARCHAR(32) NOT NULL, name VARCHAR(120) NOT NULL, active TINYINT NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (id), UNIQUE KEY uk_deposit_plan (scheme_code, plan_code)
    )",
    'virtual_account_mappings'=>"CREATE TABLE IF NOT EXISTS virtual_account_mappings (
        id INTEGER NOT NULL AUTO_INCREMENT, customer_id INTEGER NOT NULL, account_id INTEGER NOT NULL, branch_id INTEGER NOT NULL,
        bank_id INTEGER NOT NULL DEFAULT 0, bank_code VARCHAR(48) NOT NULL DEFAULT '', master_account_id INTEGER NULL,
        request_reference VARCHAR(100) NOT NULL, bank_reference VARCHAR(150) NULL, virtual_account_number VARCHAR(100) NULL,
        ifsc VARCHAR(32) NULL, status VARCHAR(30) NOT NULL DEFAULT 'ALLOCATION_PENDING', requested_by INTEGER NOT NULL, approved_by INTEGER NULL,
        created_at DATETIME, updated_at DATETIME, PRIMARY KEY (id), UNIQUE KEY uq_va_request (request_reference)
    )",
    'customer_bank_info'=>"CREATE TABLE IF NOT EXISTS customer_bank_info (
        id INTEGER NOT NULL AUTO_INCREMENT, customer_id INTEGER NOT NULL, bank_name VARCHAR(120) NOT NULL, account_no VARCHAR(64) NOT NULL,
        ifsc VARCHAR(32) NOT NULL, bank_cust_id VARCHAR(64) NULL, account_type VARCHAR(24) NULL, virtual_account_number VARCHAR(64) NULL,
        account_holder_name VARCHAR(120) NULL, bank_branch VARCHAR(120) NULL, created_by INTEGER NULL, created_at DATETIME,
        PRIMARY KEY (id), KEY ix_customer_bank_info_customer (customer_id)
    )",
];
foreach($creates as $t=>$sql){
    $existed=hasTable($pdo,$t);
    $pdo->exec($sql);
    $log[]=($existed?"OK TABLE $t":"CREATED TABLE $t");
}

if(hasTable($pdo,'deposit_plans') && !isset(cols($pdo,'deposit_plans')['sort_order'])){
    $pdo->exec("ALTER TABLE deposit_plans ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0");
    $log[]="ADDED deposit_plans.sort_order";
}

echo implode("\n",$log)."\n";
echo "\n--- LIVE COLUMNS ---\n";
foreach(['customers','customer_bank_info','account_opening_requests','accounts','users','deposit_plans','virtual_account_mappings'] as $t){
    if(!hasTable($pdo,$t)){ echo "$t: TABLE MISSING\n"; continue; }
    echo "$t: ".implode(', ', array_keys(cols($pdo,$t)))."\n";
}
