<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
if(!extension_loaded('pdo_mysql')){fwrite(STDERR,"FAIL: pdo_mysql unavailable\n");exit(1);}
$db=Database::fromEnv();$issues=[];
foreach(['qr_service_config','qr_profiles','qr_credit_events','group_qr_ledger','group_qr_allocations'] as $t){$x=$db->fetchOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$t]);if((int)($x['n']??0)!==1)$issues[]='Missing '.$t;}
if(!$issues){foreach(['GL1300','GL2060','GL2200'] as $gl)if(!$db->fetchOne('SELECT code FROM gl_accounts WHERE code=?',[$gl]))$issues[]='Missing GL '.$gl;
 $x=$db->fetchOne("SELECT COUNT(*) n FROM qr_profiles WHERE status='ACTIVE' AND (qr_payload IS NULL OR qr_payload='')");if((int)($x['n']??0)>0)$issues[]='ACTIVE QR without payload';
 $x=$db->fetchOne("SELECT COUNT(*) n FROM group_qr_ledger WHERE balance_paise<0");if((int)($x['n']??0)>0)$issues[]='Negative group QR balance';
 $x=$db->fetchOne("SELECT COUNT(*) n FROM qr_profiles q LEFT JOIN accounts a ON a.id=q.account_id WHERE q.target_type='SAVINGS' AND (a.id IS NULL OR UPPER(a.account_type) NOT IN ('SAVING','SAVINGS'))");if((int)($x['n']??0)>0)$issues[]='Savings QR mapped to non-savings/missing account';
 $x=$db->fetchOne("SELECT COUNT(*) n FROM qr_profiles q LEFT JOIN loans l ON l.id=q.loan_id WHERE q.target_type='LOAN' AND l.id IS NULL");if((int)($x['n']??0)>0)$issues[]='Loan QR missing loan target';
}
if($issues){foreach($issues as $i)echo "FAIL $i\n";exit(1);}echo "QR SERVICE PREFLIGHT PASS: schema/mapping invariants only. NOT bank UAT, callback certification or settlement reconciliation.\n";
