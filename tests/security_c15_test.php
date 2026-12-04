<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{AuthService,Database,Env};
use Jayalakshmi\Domain\{RazorpayPaymentLinkService,RazorpaySettings};
function check(bool $v,string $m): void{if(!$v)throw new RuntimeException('FAIL '.$m);echo "PASS {$m}\n";}
// 1 MFA enforcement
check(AuthService::mfaBlocks('SUPER_ADMIN',false,null,'production'),'production: SUPER_ADMIN without MFA blocked');
check(AuthService::mfaBlocks('ADMIN',false,'1','staging'),'MFA_ENFORCE=1 blocks ADMIN anywhere');
check(!AuthService::mfaBlocks('ADMIN',true,null,'production'),'enrolled ADMIN allowed');
check(!AuthService::mfaBlocks('SUPER_ADMIN',false,'0','production'),'MFA_ENFORCE=0 disables');
check(!AuthService::mfaBlocks('SUPER_ADMIN',false,null,'staging'),'default off outside production');
check(!AuthService::mfaBlocks('CUSTOMER',false,null,'production')&&!AuthService::mfaBlocks('STAFF',false,null,'production'),'other roles unaffected');
// 2 unknown payment link parked once, 200-style result, nothing credited (in-memory sqlite; INSERT IGNORE shimmed)
$pdo=new class('sqlite::memory:') extends PDO{public function prepare(string $q,array $o=[]):PDOStatement|false{return parent::prepare(str_replace('INSERT IGNORE','INSERT OR IGNORE',$q),$o);}};
$pdo->exec('CREATE TABLE razorpay_payment_links(id INTEGER PRIMARY KEY,provider_link_id)');
$pdo->exec('CREATE TABLE razorpay_va_exceptions(id INTEGER PRIMARY KEY AUTOINCREMENT,kind,external_ref,provider_payment_id,rzp_va_id,amount_paise,detail,status,UNIQUE(kind,external_ref))');
$db=new Database($pdo);
$r=new ReflectionProperty(Env::class,'values');$r->setValue(null,array_merge($r->getValue(),['RAZORPAY_PAYMENT_LINKS_ENABLED'=>'true']));(new ReflectionProperty(RazorpaySettings::class,'cache'))->setValue(null,[]);
$svc=new RazorpayPaymentLinkService($db);
$ev=['link_id'=>'plink_OUTSIDE0001','reference_id'=>'EXT-1','amount_paise'=>50000,'payment_id'=>'pay_OUTSIDEAAAA01','payment'=>null];
$a=$svc->receiveVerifiedPaid($ev);$b=$svc->receiveVerifiedPaid($ev);
check($a['status']==='PARKED_UNKNOWN_LINK'&&$b['status']==='PARKED_UNKNOWN_LINK','unknown link returns parked result (no 503)');
$rows=$db->fetchAll('SELECT * FROM razorpay_va_exceptions');
check(count($rows)===1&&$rows[0]['kind']==='UNKNOWN_LINK'&&$rows[0]['external_ref']==='pay_OUTSIDEAAAA01'&&$rows[0]['status']==='OPEN','parked once, idempotent on payment id');
