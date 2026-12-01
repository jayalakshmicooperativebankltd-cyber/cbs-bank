<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

use Jayalakshmi\Core\TokenCodec;
use Jayalakshmi\Domain\LedgerPolicy;
use Jayalakshmi\Domain\BranchPolicy;
use Jayalakshmi\Domain\MakerCheckerPolicy;
use Jayalakshmi\Domain\ProviderResultPolicy;
use Jayalakshmi\Domain\CustomerLoginPolicy;
use Jayalakshmi\Domain\UserRolePolicy;
use Jayalakshmi\Domain\IdempotencyPolicy;

$tests = [];
function t(string $name, callable $fn): void { global $tests; $tests[] = [$name,$fn]; }
function ok(bool $v, string $m='assertion failed'): void { if(!$v) throw new RuntimeException($m); }
function eq(mixed $a,mixed $b,string $m=''): void { if($a!==$b) throw new RuntimeException($m ?: "expected ".var_export($b,true)." got ".var_export($a,true)); }
function throws(callable $fn, string $contains=''): void { try{$fn();}catch(Throwable $e){ if($contains && !str_contains($e->getMessage(),$contains)) throw new RuntimeException("wrong exception: ".$e->getMessage()); return;} throw new RuntimeException('expected exception'); }

t('ledger accepts balanced lines', function(){ LedgerPolicy::assertBalanced([['side'=>'DR','amount_paise'=>1000],['side'=>'CR','amount_paise'=>1000]]); ok(true); });
t('ledger rejects imbalance', function(){ throws(fn()=>LedgerPolicy::assertBalanced([['side'=>'DR','amount_paise'=>1000],['side'=>'CR','amount_paise'=>999]]),'balance'); });
t('branch admin cannot cross branch', function(){ throws(fn()=>BranchPolicy::assertAccess(['role'=>'ADMIN','branch_id'=>1],2),'CROSS_BRANCH_ACCESS_DENIED'); });
t('missing branch is rejected and cross-branch policy stays fail-closed',function(){throws(fn()=>BranchPolicy::assertAccess(['role'=>'ADMIN','branch_id'=>null],null),'CROSS_BRANCH_ACCESS_DENIED');throws(fn()=>BranchPolicy::assertAccess(['role'=>'STAFF','branch_id'=>4],5),'CROSS_BRANCH_ACCESS_DENIED');});
t('super admin can cross branch', function(){ BranchPolicy::assertAccess(['role'=>'SUPER_ADMIN','branch_id'=>1],99); ok(true); });
t('maker checker cannot self approve', function(){ throws(fn()=>MakerCheckerPolicy::assertDifferent(7,7),'different'); });
t('external failed never posts', function(){ $x=ProviderResultPolicy::decide('FAILED','APPROVED_WAITING_BANK'); eq($x['post_ledger'],false); eq($x['terminal_status'],'FAILED'); });
t('external success posts only from waiting state', function(){ $x=ProviderResultPolicy::decide('SUCCESS','APPROVED_WAITING_BANK'); eq($x['post_ledger'],true); eq($x['terminal_status'],'SUCCESS'); throws(fn()=>ProviderResultPolicy::decide('SUCCESS','PENDING_CHECKER'),'waiting'); });
t('router compiles numeric and pdf parameters', function(){ $rt=new \Jayalakshmi\Core\Router(); $m=(new ReflectionClass($rt))->getMethod('compile'); $m->setAccessible(true); $rx=$m->invoke($rt,'/api/receipts/{receipt_id}.pdf'); ok((bool)preg_match($rx,'/api/receipts/27.pdf',$mm)); eq($mm['receipt_id'],'27'); });
t('router compiles greedy service path', function(){ $rt=new \Jayalakshmi\Core\Router(); $m=(new ReflectionClass($rt))->getMethod('compile'); $m->setAccessible(true); $rx=$m->invoke($rt,'/api/admin/services/452/{service_id:path}/detail'); ok((bool)preg_match($rx,'/api/admin/services/452/transfer.rails/detail',$mm)); eq($mm['service_id'],'transfer.rails'); });



t('financial request idempotency keys are mandatory and bounded', function(){
    throws(fn()=>IdempotencyPolicy::requireKey(''),'required');
    eq(IdempotencyPolicy::requireKey('abc-123'),'abc-123');
    throws(fn()=>IdempotencyPolicy::requireKey(str_repeat('x',97)),'96');
});

t('generic user creation cannot bypass dedicated customer or branch-admin ownership rules', function(){
    eq(UserRolePolicy::assertCreatable('STAFF',['role'=>'ADMIN']),'STAFF');
    throws(fn()=>UserRolePolicy::assertCreatable('CUSTOMER',['role'=>'ADMIN']),'dedicated');
    throws(fn()=>UserRolePolicy::assertCreatable('SUPER_ADMIN',['role'=>'ADMIN']),'Super Admin');
    throws(fn()=>UserRolePolicy::assertCreatable('ADMIN',['role'=>'ADMIN']),'Super Admin');
    eq(UserRolePolicy::assertCreatable('ADMIN',['role'=>'SUPER_ADMIN']),'ADMIN');
    eq(UserRolePolicy::assertCreatable('SUPER_ADMIN',['role'=>'SUPER_ADMIN']),'SUPER_ADMIN');
});

t('customer login requires verified same-branch customer and no duplicate', function(){
    $actor=['role'=>'ADMIN','branch_id'=>2];
    $customer=['id'=>7,'branch_id'=>2,'kyc_status'=>'VERIFIED'];
    CustomerLoginPolicy::assertEligible($customer,$actor,false);
    ok(true);
    throws(fn()=>CustomerLoginPolicy::assertEligible(['id'=>7,'branch_id'=>2,'kyc_status'=>'PENDING'],$actor,false),'KYC_REQUIRED');
    throws(fn()=>CustomerLoginPolicy::assertEligible(['id'=>7,'branch_id'=>3,'kyc_status'=>'VERIFIED'],$actor,false),'branch');
    throws(fn()=>CustomerLoginPolicy::assertEligible($customer,$actor,true),'already');
});

t('IEC profile requires bank-confirmed IFSC and prefix',function(){
    $x=['bank_prefix'=>'ZCORP','ifsc'=>'INDB0000001','master_account_last4'=>'1234','iec_customer_code'=>'BANKCUST','bank_onboarding_reference'=>'BANKREF'];
    $v=\Jayalakshmi\Domain\IndusIndIecService::validateProfile($x);eq($v[0],'ZCORP');
    throws(fn()=>\Jayalakshmi\Domain\IndusIndIecService::validateBankVa('BAD0123','ZCORP'),'prefix');
    eq(\Jayalakshmi\Domain\IndusIndIecService::validateBankVa('ZCORP0123','ZCORP'),'ZCORP0123');
    throws(fn()=>\Jayalakshmi\Domain\IndusIndIecService::validateProfile(array_merge($x,['ifsc'=>'BAD'])),'IFSC');
});
t('token round trip and tamper rejection', function(){ $c=new TokenCodec('0123456789abcdef0123456789abcdef'); $tok=$c->issue(['sub'=>5,'role'=>'ADMIN'],60); $p=$c->verify($tok); eq($p['sub'],5); $bad=substr($tok,0,-1).(substr($tok,-1)==='a'?'b':'a'); throws(fn()=>$c->verify($bad),'signature'); });

t('totp rfc vector and verification window', function(){
    $secret=\Jayalakshmi\Core\MfaService::base32Encode('12345678901234567890');
    $code=\Jayalakshmi\Core\MfaService::totpAt($secret,59,6);
    eq($code,'287082');
    ok(\Jayalakshmi\Core\MfaService::verifyAt($secret,'287082',59,0));
    ok(!\Jayalakshmi\Core\MfaService::verifyAt($secret,'287083',59,0));
});

t('CMS month-end cutoff handles UTC leap year and invalid dates',function(){
    ok(\Jayalakshmi\Domain\CmsAccounting::isMonthEnd('2026-09-30'));
    ok(!\Jayalakshmi\Domain\CmsAccounting::isMonthEnd('2026-09-22'));
    ok(\Jayalakshmi\Domain\CmsAccounting::isMonthEnd('2028-02-29'));
    ok(!\Jayalakshmi\Domain\CmsAccounting::isMonthEnd('2027-02-29'));
});
t('CMS accounting paise parser is exact',function(){
    eq(\Jayalakshmi\Domain\CmsAccounting::money('100.05'),10005);
    eq(\Jayalakshmi\Domain\CmsAccounting::money('0.09'),9);
    throws(fn()=>\Jayalakshmi\Domain\CmsAccounting::money('100.999'),'at most 2 decimals');
    throws(fn()=>\Jayalakshmi\Domain\CmsAccounting::money('-1.00'),'at most 2 decimals');
});
t('product statement PDF does not truncate beyond 75 events', function(){
 $lines=array_map(fn($i)=>'EVENT '.sprintf('%03d',$i),range(1,150));
 $pdf=\Jayalakshmi\Core\ProductStatementPdf::fromLines($lines);
 ok(str_starts_with($pdf,'%PDF-1.4'));
 ok(str_contains($pdf,'EVENT 001') && str_contains($pdf,'EVENT 150'));
 ok(str_contains($pdf,'/Count 4'),'multipage statement required');
});
t('product routes keep product ID and PDF suffix distinct', function(){
 $router=new \Jayalakshmi\Core\Router();$m=(new ReflectionClass($router))->getMethod('compile');$m->setAccessible(true);
 ok((bool)preg_match($m->invoke($router,'/api/product-ledgers/{id}/statement.pdf'),'/api/product-ledgers/123/statement.pdf',$x));eq($x['id'],'123');
});
t('loan and product input amounts reject negative and high precision', function(){
 eq(\Jayalakshmi\Domain\CmsAccounting::money('25000.75'),2500075);
 throws(fn()=>\Jayalakshmi\Domain\CmsAccounting::money('25000.999'),'at most 2 decimals');
});
t('QR target policy normalizes savings, gold loan and group names',function(){
 eq(\Jayalakshmi\Domain\QrPolicy::target('saving'),'SAVINGS');
 eq(\Jayalakshmi\Domain\QrPolicy::target('gold_loan'),'LOAN');
 eq(\Jayalakshmi\Domain\QrPolicy::target('group_loan'),'GROUP');
 throws(fn()=>\Jayalakshmi\Domain\QrPolicy::target('UNKNOWN'),'Unsupported');
});
t('QR bank final-status policy fails closed',function(){
 ok(\Jayalakshmi\Domain\QrPolicy::successfulCreditStatus('SUCCESS'));
 ok(\Jayalakshmi\Domain\QrPolicy::successfulCreditStatus('settled'));
 ok(!\Jayalakshmi\Domain\QrPolicy::successfulCreditStatus('PENDING'));
 ok(!\Jayalakshmi\Domain\QrPolicy::successfulCreditStatus('FAILED'));
});
t('QR reference is stable per branch target and target id',function(){eq(\Jayalakshmi\Domain\QrPolicy::qrRef(3,'SAVINGS',27),'JLQR-003-SAV-0000000027');eq(\Jayalakshmi\Domain\QrPolicy::qrRef(3,'LOAN',27),'JLQR-003-LON-0000000027');});
t('embedded QR renderer produces standalone SVG',function(){
 $svg=\Jayalakshmi\Core\QrSvg::svg('upi://pay?pa=test@upi&tr=JLQR-001-SAV-0000000001');
 ok(str_starts_with($svg,'<?xml'));ok(str_contains($svg,'<svg'));ok(str_contains($svg,'<path'));
});
t('embedded QR renderer keeps version 7+ alignment patterns correct',function(){
 $payload='upi://pay?pa=test@upi&pn=JAYALAKSHMI&tr=JLQR-001-SAV-123&tn='.str_repeat('A',80);
 $svg=\Jayalakshmi\Core\QrSvg::svg($payload,8,4);
 eq(hash('sha256',$svg),'6182ceb9cee440b9afead098ce63d12c9e062b5be6aa6e4f4fc5171337f86008');
});
t('embedded QR renderer supports long provider payloads through version 40',function(){
 $svg=\Jayalakshmi\Core\QrSvg::svg(str_repeat('u',2300),2,4);
 ok(str_contains($svg,'<svg'));ok(strlen($svg)>100000);
});
t('QR image route keeps numeric id and svg suffix distinct',function(){
 $router=new \Jayalakshmi\Core\Router();$m=(new ReflectionClass($router))->getMethod('compile');$m->setAccessible(true);$rx=$m->invoke($router,'/api/qr/{id}/image.svg');ok((bool)preg_match($rx,'/api/qr/123/image.svg',$x));eq($x['id'],'123');
});
$pass=0; $fail=0;
foreach($tests as [$name,$fn]){ try{$fn(); echo "PASS: $name\n"; $pass++;}catch(Throwable $e){echo "FAIL: $name :: {$e->getMessage()}\n"; $fail++;}}
echo "RESULT: $pass passed, $fail failed\n";
exit($fail?1:0);
