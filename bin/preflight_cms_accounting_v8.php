<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
$errors=[];
if(!extension_loaded('pdo_mysql'))$errors[]='pdo_mysql extension missing';
if(!$errors){try{
 $db=Database::fromEnv();
 foreach(['cms_accounting_config','cms_fee_policies','cms_fee_events','cms_fee_requests','cms_account_holds','cms_account_fee_eligibility'] as $t){$r=$db->fetchOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$t]);if((int)$r['n']!==1)$errors[]='Missing table '.$t;}
 $q=$db->fetchOne('SELECT * FROM cms_accounting_config WHERE id=1');if(!$q)$errors[]='Control settings row missing';
 $bad=$db->fetchOne('SELECT COUNT(*) n FROM cms_fee_events WHERE recovered_paise>total_paise');if((int)$bad['n']>0)$errors[]='Fee event recovered amount exceeds billed amount';
 $invalid=$db->fetchOne("SELECT COUNT(*) n FROM cms_fee_events WHERE (status='PAID' AND recovered_paise<>total_paise) OR (status='DUE' AND recovered_paise=total_paise)");if((int)$invalid['n']>0)$errors[]='Fee event status mismatch';
} catch(Throwable $e){$errors[]='DB preflight failed: '.$e->getMessage();}}
foreach($errors as $error)echo 'FAIL: '.$error."\n";
if($errors){echo "CMS ACCOUNTING PREFLIGHT: FAIL\n";exit(1);}
echo "CMS ACCOUNTING PREFLIGHT: PASS (schema and posting invariants only; NOT staging/bank UAT)\n";
