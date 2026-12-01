<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Domain/CbsChargeCalculator.php';
require dirname(__DIR__).'/src/Core/Env.php';
require dirname(__DIR__).'/src/Core/Database.php';
require dirname(__DIR__).'/src/Domain/Util.php';
require dirname(__DIR__).'/src/Domain/LoanPenaltyAccrual.php';
use Jayalakshmi\Domain\LoanPenaltyAccrual as A;
use Jayalakshmi\Domain\CbsChargeCalculator as C;
function check(bool $v,string $m): void{if(!$v)throw new RuntimeException('FAIL '.$m);echo "PASS {$m}\n";}

// One installment of 10,000 due 2026-01-01, grace 7 -> eligible from 2026-01-09. 30 eligible days: 01-09..02-07.
$sched=[['due_date'=>'2026-01-01','due_paise'=>1000000]];
$s=A::segments($sched,[],'2026-01-01','2026-02-07',7,false);
check(count($s)===1&&$s[0]['eligible_days']===30&&$s[0]['overdue_principal_paise']===1000000,'grace of 7 days then 30 eligible days');
check(C::penaltyForPeriods($s,2400)===1973,'24% loan, 10000 overdue 30 days = 19.73');

// No penalty inside grace.
check(A::segments($sched,[],'2026-01-01','2026-01-08',7,false)===[],'nothing inside grace');

// Partial repayment halfway (paid 4,000 on 01-24): lower principal afterwards, no penalty on the paid part.
$s=A::segments($sched,[['date'=>'2026-01-24','principal_paise'=>400000]],'2026-01-01','2026-02-07',7,false);
check(count($s)===2&&$s[0]['overdue_principal_paise']===1000000&&$s[0]['eligible_days']===15&&$s[1]['overdue_principal_paise']===600000&&$s[1]['eligible_days']===15,'partial repayment lowers principal for remaining days');
check(C::penaltyForPeriods($s,2400)<1973,'penalty lower after partial repayment');

// Fully repaid: no more penalty.
check(A::segments($sched,[['date'=>'2026-01-10','principal_paise'=>1000000]],'2026-01-09','2026-02-07',7,false)===[],'fully repaid stops accrual');

// Split runs give the same segments total (no double counting across run boundary).
$a=A::segments($sched,[],'2026-01-01','2026-01-20',7,false);
$b=A::segments($sched,[],'2026-01-20','2026-02-07',7,false);
check(array_sum(array_column($a,'eligible_days'))+array_sum(array_column($b,'eligible_days'))===30,'two runs cover each day exactly once');

// Daily Finance: 100 dues of 100; penalty only after day 100 + grace, on the whole remaining principal.
$daily=[];for($i=1;$i<=100;$i++)$daily[]=['due_date'=>gmdate('Y-m-d',strtotime('2026-01-01 UTC')+86400*($i-1)),'due_paise'=>10000];
$last='2026-04-10';
check(A::segments($daily,[],'2026-01-01',gmdate('Y-m-d',strtotime($last.' UTC')+7*86400),7,true)===[],'daily finance: nothing before day 100 + grace');
$paid=[['date'=>'2026-03-01','principal_paise'=>800000]]; // 2000 left
$s=A::segments($daily,$paid,'2026-04-17','2026-05-17',7,true);
check(count($s)===1&&$s[0]['overdue_principal_paise']===200000&&$s[0]['eligible_days']===30,'daily finance: 2000 remaining for 30 eligible days');
check(C::penaltyForPeriods($s,0,true)===480,'daily finance penalty 4.80');
