<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Domain/SmsAlertPolicy.php';
require dirname(__DIR__).'/src/Domain/MerchantAlertStaff.php';
use Jayalakshmi\Domain\MerchantAlertStaff as M;
function check(bool $v,string $msg): void{if(!$v)throw new RuntimeException('FAIL '.$msg);echo "PASS {$msg}\n";}
$st=[['mobile'=>'919800000001','status'=>'ACTIVE'],['mobile'=>'919800000002','status'=>'PENDING'],['mobile'=>'919800000003','status'=>'REMOVED'],['mobile'=>'919800000004','status'=>'ACTIVE']];
check(M::pick('919811111111',false,$st)===['919811111111'],'owner only when not away');
check(M::pick('919811111111',true,$st)===['919811111111','919800000001','919800000004'],'owner + ACTIVE staff when away');
check(M::pick('',true,[])===[],'no recipients');
check(M::pick('919800000001',true,$st)===['919800000001','919800000004'],'owner mobile de-duplicated');
check(M::MAX_ACTIVE===5,'max 5');
check(M::otpLocked(5,60)&&!M::otpLocked(4,60),'locked row blocks OTP resend within 15 min');
check(!M::otpLocked(5,901),'lock expires after 15 min');
