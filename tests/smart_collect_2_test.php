<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Domain\{SmartCollectReceivers as R,RazorpaySmartCollectReconciler as Rec,RazorpayVirtualAccountService as V,RazorpayVaProvisioner as P};
function check(bool $v,string $m): void{if(!$v)throw new RuntimeException('FAIL '.$m);echo "PASS {$m}\n";}
$va=['id'=>'va_ABCDEFGH1234','receivers'=>[['id'=>'ba_1','entity'=>'bank_account','ifsc'=>'rzpb0000001','account_number'=>'2323230012345678'],['id'=>'vpa_1','entity'=>'vpa','username'=>'jlk.abc','handle'=>'rzp','address'=>'jlk.abc@rzp']]];
// 1 payload + parse
check(V::buildPayload(['id'=>5,'account_no'=>'ZJ5'],1,true)['receivers']['types']===['bank_account','vpa'],'payload requests bank_account+vpa');
check(V::buildPayload(['id'=>5,'account_no'=>'ZJ5'],1)['receivers']['types']===['bank_account'],'default payload unchanged');
check(P::buildPayload('LOAN',['target_ref'=>'L1','target_id'=>1,'branch_id'=>1],true)['receivers']['types']===['bank_account','vpa'],'product payload bank_account+vpa');
check(in_array('bank_account',R::receiverTypes(true),true)&&R::receiverTypes(false)===['bank_account'],'vpa never alone');
$pr=V::parseProviderResponse($va);
check($pr['va_account_number']==='2323230012345678'&&$pr['vpa_address']==='jlk.abc@rzp'&&$pr['ifsc']==='RZPB0000001','parse stores number+ifsc+vpa');
check(V::parseProviderResponse(array_merge($va,['receivers'=>[$va['receivers'][1],$va['receivers'][0]]]))['va_account_number']==='2323230012345678','parse independent of receiver order');
// 2 receiver extraction from webhook/reconcile entity
$rc=R::fromVa($va);
check($rc['account_numbers']===['2323230012345678']&&$rc['vpa']==='jlk.abc@rzp','receivers extracted from VA entity');
check(R::fromVa(['receivers'=>[['entity'=>'bank_account','account_number'=>'12']]])['account_numbers']===[],'invalid number ignored');
// 5 payments: upi and bank_transfer both canonicalise to the same VA mapping; other methods go to review
$map=['rzp_va_id'=>'va_ABCDEFGH1234','va_account_number'=>'2323230012345678'];
$pay=fn(string $id,string $m)=>['id'=>$id,'entity'=>'payment','status'=>'captured','captured'=>true,'currency'=>'INR','amount'=>25000,'method'=>$m,'notes'=>['cbs_account_no'=>'EVIL'],'acquirer_data'=>['rrn'=>'RRN'.$id]];
$u=Rec::canonicalFromPayment($pay('pay_UPIAAAAAAA01','upi'),$map);$b=Rec::canonicalFromPayment($pay('pay_BANKAAAAAA01','bank_transfer'),$map);
check($u['razorpay_virtual_account_id']==='va_ABCDEFGH1234'&&$u['amount']===250&&$u['event_id']==='pay_UPIAAAAAAA01','upi payment canonical (idempotency key = payment id)');
check($b['razorpay_virtual_account_id']==='va_ABCDEFGH1234'&&$b['bank_transaction_id']==='pay_BANKAAAAAA01'&&!in_array('EVIL',$u,true),'bank_transfer payment canonical, payer notes ignored');
try{Rec::canonicalFromPayment($pay('pay_CARDAAAAAA01','card'),$map);check(false,'card rejected');}catch(UnexpectedValueException){check(true,'non upi/bank_transfer method parked for review');}
// 4 VPA QR
check(R::vpaQrPayload('jlk.abc@rzp','Ravi Kumar')==='upi://pay?pa=jlk.abc%40rzp&pn=Ravi%20Kumar','VPA QR payload');
check(str_contains(\Jayalakshmi\Core\QrSvg::svg(R::vpaQrPayload('jlk.abc@rzp','Ravi')),'<svg'),'VPA QR renders via QrSvg');
try{R::vpaQrPayload('bad','x');check(false,'bad vpa');}catch(InvalidArgumentException){check(true,'invalid VPA rejected');}
// ---- reference per method ----
$upi=['id'=>'pay_UPIAAAAAAA01','method'=>'upi','upi'=>['vpa'=>'payer@okbank'],'acquirer_data'=>['rrn'=>'412345678901','upi_transaction_id'=>'TXN9']];
$ru=R::reference($upi);
check($ru['method']==='upi'&&$ru['reference']==='412345678901'&&$ru['payer_vpa']==='payer@okbank','upi reference = acquirer rrn, payer vpa kept');
$bt=['id'=>'pay_BANKAAAAAA01','method'=>'bank_transfer','acquirer_data'=>['bank_transaction_id'=>'SBIN526000012345'],'bank_transfer'=>['utr'=>'IGNORED']];
$rb=R::reference($bt);
check($rb['method']==='bank_transfer'&&$rb['reference']==='SBIN526000012345'&&$rb['payer_vpa']===null,'bank_transfer reference = UTR, no payer vpa');
check(Rec::canonicalFromPayment($upi+['status'=>'captured','captured'=>true,'currency'=>'INR','amount'=>100],$map)['utr']==='412345678901','reconciler uses the same reference');
// ---- QrService receiver fallback (in-memory sqlite; MySQL NOW()/IF() shimmed) ----
$pdo=new PDO('sqlite::memory:');$pdo->sqliteCreateFunction('NOW',fn()=>date('Y-m-d H:i:s'),0);$pdo->sqliteCreateFunction('IF',fn($c,$a,$b)=>$c?$a:$b,3);
$db=new \Jayalakshmi\Core\Database($pdo);
foreach(['CREATE TABLE qr_profiles(id INTEGER PRIMARY KEY,qr_ref,provider_reference,bank_virtual_account_number)','CREATE TABLE qr_credit_events(id INTEGER PRIMARY KEY AUTOINCREMENT,provider,event_id,qr_profile_id,utr_rrn,amount_paise,external_status,posting_status,posting_reference,exception_reason,payload_hash,created_at,posted_at,method,payer_vpa)',
 'CREATE TABLE razorpay_virtual_accounts(id INTEGER PRIMARY KEY,account_id,customer_id,branch_id,account_no,account_type,rzp_va_id,va_account_number,ifsc,status,vpa_address)',
 'CREATE TABLE razorpay_product_virtual_accounts(id INTEGER PRIMARY KEY,target_type,target_id,customer_id,branch_id,target_ref,rzp_va_id,va_account_number,status,vpa_address)',
 'CREATE TABLE accounts(id INTEGER PRIMARY KEY,account_no,account_type,status,customer_id,branch_id)',
 "INSERT INTO accounts VALUES(1,'ZJ1','SAVING','ACTIVE',10,1),(2,'ZJ2','SAVING','ACTIVE',11,1)",
 "INSERT INTO razorpay_virtual_accounts VALUES(1,1,10,1,'ZJ1','SAVING','va_OURS00000001','5550000001','RZPB0000001','ACTIVE','one@rzp'),(2,2,11,1,'ZJ2','SAVING','va_OURS00000002','5550000002','RZPB0000001','ACTIVE','dup@rzp')",
 "INSERT INTO razorpay_product_virtual_accounts VALUES(1,'GROUP',9,NULL,1,'G1','va_OURS00000003','5550000002','ACTIVE','dup@rzp')"] as $q)$pdo->exec($q);
$qr=new \Jayalakshmi\Domain\QrService($db);
$fb=(new ReflectionClass($qr))->getMethod('razorpayReceiverProfile');
$prof=$fb->invoke($qr,['5550000001'],'');
check($prof!==null&&$prof['target_type']==='SAVINGS'&&$prof['account_id']===1&&$prof['status']==='ACTIVE','exactly one mapping by account_number -> SAVINGS profile (posts via postSavings)');
check($fb->invoke($qr,[],'one@rzp')['account_id']===1,'VPA address also resolves the mapping');
$cred=fn(string $id,array $nums,string $vpa='')=>['bank_transaction_id'=>$id,'event_id'=>$id,'amount'=>100,'credit_status'=>'CREDITED','utr'=>'U'.$id,'virtual_account'=>$nums[0]??'','razorpay_virtual_account_id'=>'va_UNKNOWN0001','receiver_account_numbers'=>$nums,'receiver_vpa'=>$vpa,'method'=>'bank_transfer','payer_vpa'=>null];
$r0=$qr->ingestVerified('RAZORPAY',$cred('pay_NONEAAAAAA01',['9990000000']),'{}');
check($r0['status']==='EXCEPTION'&&$r0['reason']==='UNKNOWN_QR','receiver matches none -> EXCEPTION/UNKNOWN_QR');
$r2=$qr->ingestVerified('RAZORPAY',$cred('pay_TWOAAAAAAA01',['5550000002']),'{}');
check($r2['status']==='EXCEPTION'&&$r2['reason']==='AMBIGUOUS_RECEIVER','receiver matches two mappings -> EXCEPTION/AMBIGUOUS_RECEIVER (review)');
check($qr->ingestVerified('RAZORPAY',$cred('pay_TWOAAAAAAA01',['5550000002']),'{}')['idempotent_replay']===true,'same payment id is idempotent');
check($db->fetchOne("SELECT method FROM qr_credit_events WHERE event_id='pay_TWOAAAAAAA01'")['method']==='bank_transfer','method stored on credit record');
// known VA id never falls back to receivers (VA id first)
$k=$qr->ingestVerified('RAZORPAY',['razorpay_virtual_account_id'=>'va_OURS00000001']+$cred('pay_KNOWNAAAAA01',['5550000002']),'{}');
check(($k['reason']??'')==='UNKNOWN_QR','mapped VA id with mismatching number does not fall back to receivers');
