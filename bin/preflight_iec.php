<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
$errors=[];$warnings=[];
if(version_compare(PHP_VERSION,'8.2.0','<'))$errors[]='PHP 8.2+ required';
if(!extension_loaded('pdo_mysql'))$errors[]='pdo_mysql is not installed';
if(!$errors){
try{
 $db=Database::fromEnv();
 $p=$db->fetchOne("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='iec_bank_profiles'");
 if((int)($p['n']??0)!==1)$errors[]='IEC profile table missing; run bin/migrate_indusind_iec.php';
 $cols=array_column($db->fetchAll('SHOW COLUMNS FROM virtual_account_mappings'),'Field');
 foreach(['bank_code','virtual_account_number','bank_evidence_ref','bank_confirmed_by','bank_confirmed_at'] as $col)
  if(!in_array($col,$cols,true))$errors[]="VA mapping column missing: $col";
 $indexes=array_column($db->fetchAll('SHOW INDEX FROM virtual_account_mappings'),'Key_name');
 if(!in_array('uq_iec_va_bank_number',$indexes,true))$errors[]='IEC bank+VA uniqueness index missing';
 $dups=$db->fetchOne("SELECT COUNT(*) n FROM (SELECT bank_code,virtual_account_number FROM virtual_account_mappings WHERE virtual_account_number IS NOT NULL AND virtual_account_number<>'' GROUP BY bank_code,virtual_account_number HAVING COUNT(*)>1) t");
 if((int)($dups['n']??0)>0)$errors[]='Ambiguous duplicate bank+VA mappings exist';
 if(!$errors){
  $bad=$db->fetchOne("SELECT COUNT(*) n FROM virtual_account_mappings WHERE bank_code='INDUSIND_IEC' AND status='ACTIVE' AND (bank_evidence_ref IS NULL OR bank_confirmed_by IS NULL)");
  if((int)($bad['n']??0)>0)$errors[]='IEC active VAs without recorded bank evidence/independent operator';
 }
 if($p && (int)$p['n']===1){
  $has=$db->fetchOne("SELECT bank_code FROM iec_bank_profiles WHERE bank_code='INDUSIND_IEC'");
  if(!$has)$warnings[]='IndusInd IEC bank profile not configured (required before VA requests)';
 }
 if(Env::bool('ENABLE_REAL_BANK_RAILS',false))$warnings[]='Real bank rails enabled: independently verify signed provider connector and UAT; IEC generic webhook remains non-posting';
}catch(Throwable $e){$errors[]='IEC database/preflight check failed: '.$e->getMessage();}
}
foreach($warnings as $w)echo "WARN: $w\n";
foreach($errors as $e)echo "FAIL: $e\n";
if($errors){echo "IEC PREFLIGHT: FAIL\n";exit(1);}
echo "IEC PREFLIGHT: PASS (database structure only; not bank UAT)\n";
