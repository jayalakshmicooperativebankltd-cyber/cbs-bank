<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\{LoanPenaltyAccrual,Util};
// LOAN_PENALTY_MODE=off|shadow|live. Accrues through yesterday (UTC). Safe to re-run.
$mode=LoanPenaltyAccrual::mode();
if($mode==='off'){echo "LOAN_PENALTY_MODE is off; nothing to do.\n";exit(0);}
$db=Database::fromEnv();$svc=new LoanPenaltyAccrual($db);
$through=gmdate('Y-m-d',strtotime(Util::date().' UTC')-86400);
$cursor=0;$n=0;$sum=0;$failed=0;
do{
    $rows=$db->fetchAll("SELECT id FROM loans WHERE id>? AND status IN ('ACTIVE','OVERDUE') ORDER BY id LIMIT 500",[$cursor]);
    foreach($rows as $r){
        $cursor=(int)$r['id'];
        try{$x=$svc->accrueLoan($cursor,$through);if(($x['status']??'')==='ACCRUED'){$n++;$sum+=(int)$x['penalty_paise'];}}
        catch(Throwable $e){$failed++;fwrite(STDERR,"Penalty accrual failed for loan $cursor (".get_class($e).")\n");}
    }
}while(count($rows)===500);
printf("[%s] through %s: %d loans accrued, total INR %s, %d failures\n",$mode,$through,$n,number_format($sum/100,2),$failed);
exit($failed?1:0);
