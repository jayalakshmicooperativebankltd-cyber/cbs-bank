<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env,Request};
use Jayalakshmi\Domain\{AccountService,BankCreditService,BranchPolicy,CustomerAccountAdminService};

$fail=0;
function check(string $name,bool $ok,string $detail=''): void {
    global $fail;
    echo ($ok?'PASS':'FAIL').'  '.$name.($detail!==''?' — '.$detail:'').PHP_EOL;
    if(!$ok) $fail++;
}

$db=Database::fromEnv();
(new CustomerAccountAdminService($db))->ensureSchema();

$health=json_decode((string)@file_get_contents('http://127.0.0.1:8086/api/health'),true);
check('Health endpoint',($health['status']??'')==='ok',(string)($health['service']??'offline'));

try{
    BranchPolicy::assertAccess(['role'=>'ADMIN','branch_id'=>1],2);
    check('Cross-branch denied',false,'no exception');
}catch(Throwable $e){
    check('Cross-branch denied',str_contains($e->getMessage(),'CROSS_BRANCH_ACCESS_DENIED'),$e->getMessage());
}

$accounts=new AccountService($db);
$staff=$db->fetchOne("SELECT id,role,branch_id FROM users WHERE role='ADMIN' AND active=1 AND branch_id IS NOT NULL ORDER BY id LIMIT 1");
$branch=(int)($staff['branch_id']??($db->fetchOne('SELECT id FROM branches ORDER BY id LIMIT 1')['id']??0));
$admin=['id'=>(int)($staff['id']??0),'role'=>'ADMIN','branch_id'=>$branch];
$mobile='9'.substr((string)time(),-9);
try{
    $c=$accounts->createCustomer(['name'=>'CAM Test '.substr($mobile,-4),'mobile'=>$mobile,'pan'=>'ABCDE1234F','customer_type'=>'SAVINGS'],$admin);
    check('Customer PENDING_KYC',($c['status']??'')==='PENDING_KYC' && str_starts_with((string)$c['cif'],'JLCIF'),$c['cif']??'');
    try{
        $accounts->createCustomer(['name'=>'Dup','mobile'=>$mobile],$admin);
        check('Duplicate mobile blocked',false,'second insert allowed');
    }catch(Throwable $e){
        check('Duplicate mobile blocked',str_contains($e->getMessage(),'DUPLICATE_CUSTOMER'),$e->getMessage());
    }
    try{
        $accounts->openAccount(['customer_id'=>$c['id'],'branch_id'=>$branch,'account_type'=>'SAVINGS'],$admin);
        check('Account blocked before KYC approved',false,'request created');
    }catch(Throwable $e){
        check('Account blocked before KYC approved',str_contains($e->getMessage(),'KYC_NOT_APPROVED'),$e->getMessage());
    }
}catch(Throwable $e){
    check('Customer create',false,$e->getMessage());
}

$ctx=['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\n",'content'=>'{"event_id":"T1","amount":5000}','ignore_errors'=>true]];
$unauth=@file_get_contents('http://127.0.0.1:8086/api/banks/BANK_H2H/webhooks',false,stream_context_create($ctx));
check('Webhook rejects unauthenticated',str_contains((string)$http_response_header[0]??'','401')||str_contains((string)$unauth,'UNAUTHENTICATED'),(string)($http_response_header[0]??$unauth));

$key=(string)(Env::get('INTERNAL_PROVIDER_KEY','')??'');
if($key!==''){
    $event='CAMTEST'.time();
    $body=json_encode(['bank_transaction_id'=>$event,'utr'=>$event,'virtual_account'=>'NO-SUCH-VA','amount'=>5000,'status'=>'SUCCESS'],JSON_THROW_ON_ERROR);
    $ctx=['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Internal-Provider-Key: $key\r\n",'content'=>$body,'ignore_errors'=>true]];
    $res=@file_get_contents('http://127.0.0.1:8086/api/banks/BANK_H2H/webhooks',false,stream_context_create($ctx));
    $j=json_decode((string)$res,true);
    check('Unknown VA is exception, not credit',($j['status']??'')==='EXCEPTION' && ($j['reason']??'')==='UNKNOWN_VA',(string)$res);
    $res2=@file_get_contents('http://127.0.0.1:8086/api/banks/BANK_H2H/webhooks',false,stream_context_create($ctx));
    $j2=json_decode((string)$res2,true);
    check('Duplicate webhook does not post twice',!empty($j2['idempotent_replay']), (string)$res2);
}else{
    check('Internal provider key configured',false,'INTERNAL_PROVIDER_KEY empty');
}

echo $fail===0?"RESULT: ALL CHECKS PASSED\n":"RESULT: $fail FAILED\n";
exit($fail===0?0:1);
