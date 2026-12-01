<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Domain\RazorpayLinkPolicy as P;
function same($got,$expected,string $why=''): void { if($got!==$expected)throw new RuntimeException($why.' expected '.var_export($expected,true).' got '.var_export($got,true)); }
function error(callable $cb): void {try{$cb();}catch(\Jayalakshmi\Core\HttpException $e){return;}throw new RuntimeException('Expected rejection');}
function check(bool $x): void {if(!$x)throw new RuntimeException('Expected true');}
same(P::amountPaise('100'),10000,'INR paise');
same(P::amountPaise('100.50'),10050,'Decimal paise');
error(fn()=>P::amountPaise('-1')); error(fn()=>P::amountPaise('1.001')); error(fn()=>P::amountPaise('0'));error(fn()=>P::amountPaise('123abc'));
$key='local-test-only-secret';$raw='{"event":"payment_link.paid"}';$sig=hash_hmac('sha256',$raw,$key);
check(P::validSignature($raw,$sig,$key));check(!P::validSignature($raw.'x',$sig,$key));check(!P::validSignature($raw,'',$key));
$p=P::createPayload(10000,'JLK-ABC123456','919876543210','A Member','Savings Deposit');
same($p['amount'],10000);same($p['reference_id'],'JLK-ABC123456');same($p['notify']['sms'],true);same($p['accept_partial'],false);
$webhook=['event'=>'payment_link.paid','payload'=>['payment_link'=>['entity'=>['id'=>'plink_XX01234','reference_id'=>'JLK-ABC123456','amount'=>10000,'amount_paid'=>10000,'currency'=>'INR','status'=>'paid']],'payment'=>['entity'=>['id'=>'pay_YY123','status'=>'captured','amount'=>10000]]]];
$evt=P::paidEvent($webhook);same($evt['link_id'],'plink_XX01234');same($evt['payment_id'],'pay_YY123');same($evt['amount_paise'],10000);
same(P::paidEvent(['event'=>'payment_link.created']),null);
error(fn()=>P::paidEvent(['event'=>'payment_link.paid','payload'=>[]]));
$bad=$webhook;$bad['payload']['payment']['entity']['status']='failed';error(fn()=>P::paidEvent($bad));
$bad=$webhook;$bad['payload']['payment_link']['entity']['amount_paid']=9900;error(fn()=>P::paidEvent($bad));
check(P::sameLink($evt,['provider_link_id'=>'plink_XX01234','reference_id'=>'JLK-ABC123456','amount_paise'=>10000]));
check(!P::sameLink($evt,['provider_link_id'=>'plink_OTHER','reference_id'=>'JLK-ABC123456','amount_paise'=>10000]));
$ord='order_TestOrder123';$pay='pay_TestPay12345';$chkSecret='checkout-secret-for-tests';
$good=hash_hmac('sha256',$ord.'|'.$pay,$chkSecret);
check(P::checkoutSignatureValid($ord,$pay,$good,$chkSecret));
check(!P::checkoutSignatureValid($ord,$pay,$good.'0',$chkSecret));
check(!P::checkoutSignatureValid($ord,'pay_wrong',$good,$chkSecret));
putenv('RAZORPAY_WEBHOOK_URL=https://collections.jlkcbank.in/webhook/razorpay.php');
putenv('RAZORPAY_WEBHOOK_URL_ALT=https://collections.jlkcbank.in/');
$wh=\Jayalakshmi\Domain\RazorpayWebhookConfig::urls();
same($wh[0],'https://collections.jlkcbank.in/webhook/razorpay.php');
same($wh[1],'https://collections.jlkcbank.in');
print "Razorpay Payment Link policy tests: PASS\n";
// // Testing transport with fake responses, no network and no merchant credentials.
putenv('RAZORPAY_PAYMENT_LINKS_ENABLED=true');
putenv('RAZORPAY_KEY_ID=rzp_test_localfixture');
putenv('RAZORPAY_KEY_SECRET=localfixture-secret');
$called=false;
$client=new \Jayalakshmi\Domain\RazorpayLinkApi(function($method,$uri,$payload,$key,$secret)use(&$called){
  check($method==='POST');check($uri==='https://api.razorpay.com/v1/payment_links');
  same($payload['amount'],10000);same($payload['notify']['sms'],true);
  $called=true;
  return ['id'=>'plink_Fixture12345','reference_id'=>'JLK-ABC123456','amount'=>10000,'currency'=>'INR','short_url'=>'https://rzp.io/i/fixture'];
});
$resp=$client->create(P::createPayload(10000,'JLK-ABC123456','919876543210','A Member','Savings Deposit'));
same($resp['id'],'plink_Fixture12345');check($called);
print "Razorpay API fixture tests: PASS\n";
