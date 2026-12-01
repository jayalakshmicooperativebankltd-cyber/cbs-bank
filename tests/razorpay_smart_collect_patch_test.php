<?php
declare(strict_types=1);
/** Standalone offline checks, no DB access, network, or real payment posting. */
require dirname(__DIR__) . '/src/bootstrap.php';
use Jayalakshmi\Domain\{RazorpayLinkApi,RazorpaySmartCollectReconciler};
use Jayalakshmi\Core\HttpException;
$ok=0;$fail=0;
$check=function(string $name,bool $pass)use(&$ok,&$fail){
  echo ($pass?'PASS':'FAIL').' '.$name."\n";if($pass)$ok++;else$fail++;
};
$throws=function(callable $fn) {try{$fn();return false;}catch(\UnexpectedValueException){return true;}};
$map=['rzp_va_id'=>'va_TESTABCDEF12','va_account_number'=>'123456789012'];
$p=['id'=>'pay_TESTABCDEF12','entity'=>'payment','status'=>'captured','captured'=>true,'amount'=>12345,
  'currency'=>'INR','amount_refunded'=>0,'notes'=>['qr_ref'=>'ANOTHER_MEMBER'],'acquirer_data'=>['rrn'=>'TEST-RRN123']];
$r=RazorpaySmartCollectReconciler::canonicalFromPayment($p,$map);
$check('valid captured maps exact 12345 paise',($r['amount']??null)===123.45);
$check('only trusted VA is authoritative',($r['razorpay_virtual_account_id']??'')===$map['rzp_va_id']);
$check('untrusted payer notes never forwarded',!isset($r['qr_ref'])&&!isset($r['customer_id']));
$check('Razorpay RRN retained',($r['utr']??'')==='TEST-RRN123');
$p2=$p;$p2['status']='authorized';
$check('authorized does not post',RazorpaySmartCollectReconciler::canonicalFromPayment($p2,$map)===null);
$p2=$p;$p2['captured']=false;
$check('capture flag false does not post',RazorpaySmartCollectReconciler::canonicalFromPayment($p2,$map)===null);
$p2=$p;$p2['currency']='USD';
$check('non-INR rejected',$throws(fn()=>RazorpaySmartCollectReconciler::canonicalFromPayment($p2,$map)));
$p2=$p;$p2['amount']=0;
$check('zero amount rejected',$throws(fn()=>RazorpaySmartCollectReconciler::canonicalFromPayment($p2,$map)));
$p2=$p;$p2['amount']=123.45;
$check('non-integer paise rejected',$throws(fn()=>RazorpaySmartCollectReconciler::canonicalFromPayment($p2,$map)));
$p2=$p;$p2['amount_refunded']=12345;
$check('refunded payment blocked for manual review',$throws(fn()=>RazorpaySmartCollectReconciler::canonicalFromPayment($p2,$map)));
$p2=$p;$p2['virtual_account_id']='va_DIFFERENT1234';
$check('provider VA mismatch rejected',$throws(fn()=>RazorpaySmartCollectReconciler::canonicalFromPayment($p2,$map)));
$m2=$map;$m2['va_account_number']='not-a-bank-number';
$check('invalid trusted receiver rejected',$throws(fn()=>RazorpaySmartCollectReconciler::canonicalFromPayment($p,$m2)));
$bad=false;
try{(new RazorpayLinkApi())->fetchVirtualAccountPayments('member-submitted-id');}catch(HttpException $e){$bad=$e->status===400;}
$check('invalid VA fetch blocked before provider call',$bad);
// Ensure the patch's production QR pipeline does NOT allow QR notes to override a valid VA.
$source=file_get_contents(dirname(__DIR__).'/src/Domain/QrService.php');
$check('signed VA precedence patch present',str_contains($source,"if(\$rzpVa!=='')\$q=\$this->razorpayVaProfile"));
$webhookSource=file_get_contents(dirname(__DIR__).'/public/webhook/razorpay.php');
$check('VA webhook refuses cumulative-only credit',str_contains($webhookSource, 'PENDING_RECONCILIATION') && str_contains($webhookSource, 'is_int($amountPaise)'));
$check('Current-account journal and receipt distinguished',str_contains($source, "'QR_CURRENT_CREDIT'") && str_contains($source, "'QR_CURRENT'"));
echo "RESULT $ok passed, $fail failed\n";
exit($fail?1:0);
