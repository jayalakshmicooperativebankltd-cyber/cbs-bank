<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
if(!extension_loaded('pdo_mysql')){fwrite(STDERR,"FAIL: pdo_mysql unavailable\n");exit(1);}
$db=Database::fromEnv();$issues=[];
foreach(['product_subaccounts','product_subaccount_events','product_deposit_plans','product_deposits','product_gold_verifications'] as $t){
 $x=$db->fetchOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$t]);if((int)($x['n']??0)!==1)$issues[]='Missing '.$t;
}
if(!$issues){
 foreach(['GL1210','GL2050','GL2150'] as $gl){if(!$db->fetchOne('SELECT code FROM gl_accounts WHERE code=?',[$gl]))$issues[]='Missing GL '.$gl;}
 $bad=$db->fetchOne("SELECT COUNT(*) n FROM product_subaccounts WHERE principal_paise<0 OR accrued_interest_paise<0 OR annual_rate_bps<0 OR annual_rate_bps>10000 OR (status='CLOSED' AND (principal_paise<>0 OR accrued_interest_paise<>0))");if((int)$bad['n']>0)$issues[]='Invalid product balances / frozen rates';
 $bad=$db->fetchOne("SELECT COUNT(*) n FROM product_subaccounts s JOIN loans l ON l.id=s.entity_id WHERE s.product_kind IN ('LOAN','GOLD_LOAN') AND l.status IN ('ACTIVE','OVERDUE','CLOSED') AND s.principal_paise<>l.outstanding_paise");if((int)$bad['n']>0)$issues[]='Loan principal mismatch';
 $bad=$db->fetchOne("SELECT COUNT(*) n FROM product_subaccounts s JOIN (SELECT subaccount_id,SUM(principal_delta_paise) p,SUM(interest_delta_paise) i FROM product_subaccount_events GROUP BY subaccount_id) e ON e.subaccount_id=s.id WHERE s.principal_paise<>e.p OR s.accrued_interest_paise<>e.i");if((int)$bad['n']>0)$issues[]='Event-to-balance mismatch';
 $bad=$db->fetchOne("SELECT COUNT(*) n FROM product_subaccount_events e LEFT JOIN journal_entries j ON j.reference=e.journal_reference WHERE e.journal_reference IS NOT NULL AND j.id IS NULL");if((int)$bad['n']>0)$issues[]='Event missing GL journal';
 $bad=$db->fetchOne("SELECT COUNT(*) n FROM product_subaccounts s JOIN product_deposits d ON d.id=s.entity_id WHERE s.product_kind IN ('FD','RD') AND (s.customer_id<>d.customer_id OR s.branch_id<>d.branch_id)");if((int)$bad['n']>0)$issues[]='Deposit account ownership mismatch';
}
if($issues){foreach($issues as $i)echo "FAIL $i\n";exit(1);}
echo "PRODUCT SUBACCOUNTS PREFLIGHT PASS: schema / GL / internal balance invariants only. NOT bank UAT or independent financial audit.\n";
