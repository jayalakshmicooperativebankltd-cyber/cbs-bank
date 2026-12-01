<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require $root.'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
$db=Database::fromEnv();$pdo=$db->pdo();
$pdo->exec(file_get_contents($root.'/database/iec_extension.sql'));
$cols=$db->fetchAll('SHOW COLUMNS FROM virtual_account_mappings');
$present=array_column($cols,'Field');
foreach([
 'bank_evidence_ref'=>'VARCHAR(150) NULL',
 'bank_confirmed_by'=>'INTEGER NULL',
 'bank_confirmed_at'=>'DATETIME NULL',
] as $column=>$type){
 if(!in_array($column,$present,true))$pdo->exec("ALTER TABLE virtual_account_mappings ADD COLUMN `$column` $type");
}
// Reject ambiguous VA records: do not silently choose one account for a bank receipt.
$dups=$db->fetchAll("SELECT bank_code,virtual_account_number,COUNT(*) n FROM virtual_account_mappings WHERE virtual_account_number IS NOT NULL AND virtual_account_number<>'' GROUP BY bank_code,virtual_account_number HAVING COUNT(*)>1 LIMIT 10");
if($dups){fwrite(STDERR,"FAIL: duplicate VA allocations exist. Reconcile these before adding unique index.\n");exit(2);}
$indexes=$db->fetchAll('SHOW INDEX FROM virtual_account_mappings');
if(!in_array('uq_iec_va_bank_number',array_column($indexes,'Key_name'),true)){
 $pdo->exec('ALTER TABLE virtual_account_mappings ADD UNIQUE KEY uq_iec_va_bank_number(bank_code,virtual_account_number)');
}
echo "PASS: IEC profile, confirmation evidence fields and cross-bank unique VA index present.\n";
