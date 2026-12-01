<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Domain/CbsChargeCalculator.php';
require dirname(__DIR__).'/src/Core/Env.php';
require dirname(__DIR__).'/src/Domain/OnlinePlatformFee.php';
use Jayalakshmi\Domain\OnlinePlatformFee as F;
use Jayalakshmi\Domain\CbsChargeCalculator as C;
function check(bool $v,string $m): void{if(!$v)throw new RuntimeException('FAIL '.$m);echo "PASS {$m}\n";}

check(C::onlinePlatformCharge(200)===220,'provider charge 2.00 -> 2.20 (+10%)');
check(C::onlinePlatformCharge(236)===260,'provider charge 2.36 -> 2.60 (half-up)');
check(C::onlinePlatformCharge(0)===0,'no provider charge -> 0');
check(C::onlinePlatformCharge(1)===1,'1 paisa rounds to 1');

$ok=['status'=>'captured','amount'=>100000,'fee'=>236];
$p=F::plan($ok,100000,1000);
check($p['outcome']==='CHARGE'&&$p['provider_fee_paise']===236&&$p['charge_paise']===260,'captured payment with fee is charged once at +10%');
check(F::plan(['status'=>'captured','amount'=>100000,'fee'=>0],100000,1000)['outcome']==='SKIP_ZERO_FEE','zero provider fee -> INR 0 platform charge');
check(F::plan(['status'=>'failed','amount'=>100000,'fee'=>236],100000,1000)['outcome']==='SKIP_NOT_CAPTURED','failed payment never charged');
check(F::plan(['status'=>'authorized','amount'=>100000,'fee'=>236],100000,1000)['outcome']==='SKIP_NOT_CAPTURED','pending/authorized payment never charged');
check(F::plan(['status'=>'captured','amount'=>99999,'fee'=>236],100000,1000)['outcome']==='SKIP_AMOUNT_MISMATCH','amount mismatch never charged');
check(F::plan(['status'=>'captured','amount'=>100000],100000,1000)['outcome']==='SKIP_FEE_UNVERIFIED','missing fee is not guessed');
check(F::plan(['status'=>'captured','amount'=>100000,'fee'=>'2.36'],100000,1000)['outcome']==='SKIP_FEE_UNVERIFIED','non-integer fee rejected');
check(F::mode()==='off','default mode is off');
