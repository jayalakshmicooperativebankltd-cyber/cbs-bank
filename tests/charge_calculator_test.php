<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Domain/CbsChargeCalculator.php';
use Jayalakshmi\Domain\CbsChargeCalculator as C;
function check(bool $v,string $m): void{if(!$v)throw new RuntimeException('FAIL '.$m);echo "PASS {$m}\n";}
check(C::minimumBalanceFee(50000,array_fill(0,30,30000))===1320,'T1 savings avg 300 vs 500 = 13.20');
check(C::minimumBalanceFee(1000000,array_fill(0,30,800000))===13200,'T2 current avg 8000 vs 10000 = 132.00');
check(C::minimumBalanceFee(1000000,array_fill(0,30,800000),5500)===5500,'T2 capped at 55.00');
check(C::penaltyForPeriods([['overdue_principal_paise'=>1000000,'eligible_days'=>30]],2400)===1973,'T10 24% 10000 for 30d = 19.73');
check(C::penaltyForPeriods([['overdue_principal_paise'=>200000,'eligible_days'=>30]],0,true)===480,'T11 daily finance 2000 for 30d = 4.80');
check(C::penaltyForPeriods([['overdue_principal_paise'=>1000000,'eligible_days'=>15],['overdue_principal_paise'=>500000,'eligible_days'=>15]],2400)<1973,'T12 partial repayment lowers penalty');
