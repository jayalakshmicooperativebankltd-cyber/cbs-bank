<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\LoanServicing;
if(!Env::bool('LOAN_RECOVERY_ENABLED',false))exit(0);
$db=Database::fromEnv();
$service=new LoanServicing($db);
$cursor=0;
$failed=0;
do {
    $rows=$db->fetchAll("SELECT l.id FROM loans l LEFT JOIN cbs_loan_recovery_policy p ON p.product_id=l.product_id AND p.enabled=1 LEFT JOIN cbs_loan_penalties f ON f.loan_id=l.id WHERE l.id>? AND ((p.product_id IS NOT NULL AND (l.status IN ('ACTIVE','OVERDUE') OR (l.status='CLOSED' AND f.loan_id IS NOT NULL AND f.paid_at IS NULL))) OR EXISTS(SELECT 1 FROM cbs_loan_penalty_accruals a WHERE a.loan_id=l.id AND a.mode='live' AND a.paid_at IS NULL)) ORDER BY l.id LIMIT 500",[$cursor]);
    foreach($rows as $row){
        $cursor=(int)$row['id'];
        try{$service->recover($cursor);}
        catch(Throwable $e){$failed++;fwrite(STDERR,"Loan recovery failed for ID $cursor (".get_class($e).")\n");}
    }
}while(count($rows)===500);
exit($failed?1:0);
