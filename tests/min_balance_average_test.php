<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Domain/CbsChargeCalculator.php';
require dirname(__DIR__).'/src/Domain/MinBalanceAverage.php';
use Jayalakshmi\Domain\MinBalanceAverage as M;
function check(bool $v,string $m): void{if(!$v)throw new RuntimeException('FAIL '.$m);echo "PASS {$m}\n";}
function month(int $paise,string $from='2026-06-01',string $to='2026-06-30'): array{$o=[];for($t=strtotime($from.' UTC');$t<=strtotime($to.' UTC');$t+=86400)$o[gmdate('Y-m-d',$t)]=$paise;return $o;}
$sav=['required_paise'=>50000,'rate_bps'=>660,'cap_paise'=>null];
$cur=['required_paise'=>1000000,'rate_bps'=>660,'cap_paise'=>null];
$S='2026-06-01';$E='2026-06-30';$today='2026-06-30';

// T1/T2: fee amounts (notice state: previously cured so we look at the fee, not the notice)
$billed=['status'=>'BILLED','grace_ends'=>'2026-01-01'];
$d=M::decide($sav,month(30000),$S,$E,'2020-01-01',$billed,$today);
check($d['outcome']==='BILL'&&$d['fee']===1320,'T1 savings average 300 vs 500 = 13.20');
$d=M::decide($cur,month(800000),$S,$E,'2020-01-01',$billed,$today);
check($d['fee']===13200,'T2 current average 8000 vs 10000 = 132.00');
$d=M::decide(array_merge($cur,['cap_paise'=>5500]),month(800000),$S,$E,'2020-01-01',$billed,$today);
check($d['fee']===5500,'T2 current capped 55.00');

// T3: one low day, but the monthly average meets the requirement -> no charge
$m=month(60000);$m['2026-06-10']=0; // average 58,000 >= 50,000
$d=M::decide($sav,$m,$S,$E,'2020-01-01',null,$today);
check($d['outcome']==='NO_SHORTFALL'&&$d['fee']===0,'T3 low day but average ok = no charge');

// T4: missing day-end snapshot -> review, never a charge
$m=month(30000);unset($m['2026-06-15']);
$d=M::decide($sav,$m,$S,$E,'2020-01-01',null,$today);
check($d['outcome']==='REVIEW_MISSING_DAYS'&&$d['fee']===0,'T4 missing snapshot goes to review');

// T5: first shortfall = notice only; restored balance later = cured (no charge ever)
$d=M::decide($sav,month(30000),$S,$E,'2020-01-01',null,$today);
check($d['outcome']==='NOTICE','T5 first shortfall is a notice, not a debit');
$d=M::decide($sav,month(30000,'2026-07-01','2026-07-31'),'2026-07-01','2026-07-31','2020-01-01',['status'=>'NOTICE','grace_ends'=>'2026-07-30'],'2026-07-31');
check($d['outcome']==='BILL','after 30-day grace with shortfall continuing = bill');
$d=M::decide($sav,month(30000,'2026-07-01','2026-07-31'),'2026-07-01','2026-07-31','2020-01-01',['status'=>'NOTICE','grace_ends'=>'2026-08-05'],'2026-07-31');
check($d['outcome']==='IN_GRACE','still inside grace = no charge');
$d=M::decide($sav,month(60000,'2026-07-01','2026-07-31'),'2026-07-01','2026-07-31','2020-01-01',['status'=>'NOTICE','grace_ends'=>'2026-07-30'],'2026-07-31');
check($d['outcome']==='NO_SHORTFALL','balance restored = no charge');
$d=M::decide($sav,month(30000,'2026-07-01','2026-07-31'),'2026-07-01','2026-07-31','2020-01-01',['status'=>'CURED','grace_ends'=>'2026-01-01'],'2026-07-31');
check($d['outcome']==='NOTICE','new shortfall after cure starts a fresh notice');

// Mid-month opening: only days since opening count, no penalty for days before the account existed.
$m=month(30000,'2026-06-16','2026-06-30');
$d=M::decide($sav,$m,$S,$E,'2026-06-16',$billed,$today);
check($d['days']===15&&$d['fee']===1320,'mid-month opening uses 15 days, same shortfall rate');
// Month length: 31-day month
$d=M::decide($sav,month(30000,'2026-07-01','2026-07-31'),'2026-07-01','2026-07-31','2020-01-01',$billed,'2026-07-31');
check($d['days']===31&&$d['fee']===1320,'31-day month handled');
// Account opened after the period -> nothing
check(M::decide($sav,[],$S,$E,'2026-07-05',null,$today)['outcome']==='NOT_OPEN','account opened after period is skipped');
