<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Domain/SmsAlertPolicy.php';
use Jayalakshmi\Domain\SmsAlertPolicy as P;
function check(bool $v,string $msg): void{if(!$v)throw new RuntimeException('FAIL '.$msg);echo "PASS {$msg}\n";}
check(P::mobile('9876543210')==='919876543210','10-digit mobile');
check(P::mobile('+91 9876543210')==='919876543210','India E164 mobile');
check(P::mobile('12345')===null,'reject invalid mobile');
check(P::masked('00112233')==='XX2233','mask account');
check(str_contains(P::message('TXN_CREDIT',['account'=>'00001234','amount_paise'=>12345,'ref'=>'TX-8']),'Rs. 123.45'),'format currency');
check(!str_contains(P::message('TXN_DEBIT',['account'=>'12345555','amount_paise'=>100,'ref'=>'R1']),'12345555'),'no full account');
$S='JAYALAKSHMI MUTUALLY AIDED COOPERATIVE THRIFT AND CREDIT SOCIETY';$M='JAYALAKSHMI MACTCS LTD';$d=date('d-m-Y');
function eq(string $a,string $b,string $m): void{check($a===$b,$m);}
eq(P::message('TXN_CREDIT',['account'=>'00001234','amount_paise'=>12345,'balance_paise'=>50000,'ref'=>'R1']),"Dear Customer, Rs. 123.45 has been credited to your account ending 1234 on {$d}. Available balance: Rs. 500.00. Ref No: R1. - {$M}",'credit template');
eq(P::message('TXN_DEBIT',['account'=>'00001234','amount_paise'=>100,'balance_paise'=>200,'ref'=>'R2']),"Dear Customer, Rs. 1.00 has been debited from your account ending 1234 on {$d}. Available balance: Rs. 2.00. Ref No: R2. If not done by you, contact your bank. - {$M}",'debit template');
eq(P::message('SERVICE',['amount_paise'=>5000,'service'=>'LOAN_REPAYMENT','ref'=>'T9']),"Dear Customer, your payment of Rs. 50.00 towards Loan Repayment has been received successfully on {$d}. Transaction ID: T9. Thank you. - {$M}",'service template');
eq(P::message('LOAN',['ref'=>'LN7','amount_paise'=>1000000]),"Dear Customer, your loan application No. LN7 has been approved for Rs. 10000.00 on {$d}. Our team will contact you regarding the next steps. - {$S}",'loan template');
eq(P::message('ACCOUNT',['ref'=>'REQ1','account'=>'00009999']),"Dear Customer, your account application No. REQ1 has been successfully processed. Your account ending 9999 is now Active. Thank you for choosing {$S}",'account template');
eq(P::message('HOLD',['account'=>'00009999','reason'=>'secret internal text']),"Dear Customer, your account ending 9999 has been placed on hold on {$d} due to Secret Internal Text. For assistance, please contact your bank. - {$S}",'hold template');
eq(P::message('HOLD_RELEASE',['account'=>'00009999']),"Dear Customer, the hold on your account ending 9999 has been released on {$d}. Your account status is now active. For assistance, contact your bank. - {$S}",'release template');
eq(P::message('PRODUCT',['amount_paise'=>10000,'service'=>'RD','ref'=>'RD123','receipt'=>'DEP1']),"Dear Customer, an amount of Rs. 100.00 has been deposited towards your Rd account No. RD123 on {$d}. Receipt No: DEP1. - {$S}",'fd/rd template');
eq(P::message('KYC',['ref'=>'CIF5','status'=>'Active']),"Dear Customer, your KYC verification for customer ID CIF5 has been successfully completed on {$d}. Your account status is Active. Thank you. - {$S}",'kyc template');
eq(P::message('OTP',['purpose'=>'PROFILE_CHANGE','otp'=>'123456','minutes'=>5]),"Dear Customer, your OTP for Profile Change is 123456. It is valid for 5 minutes. Please do not share this OTP with anyone. - {$S}",'otp template');
eq(P::message('REMINDER',['amount_paise'=>250000,'account'=>'LN00004321','due_date'=>'20-11-2026']),"Dear Customer, your loan EMI of Rs. 2500.00 for loan account ending 4321 is due on 20-11-2026. Kindly make the payment on or before the due date to avoid additional charges. - {$S}",'emi template');
