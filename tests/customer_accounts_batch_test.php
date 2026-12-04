<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\{AccountService,Util};
function check(bool $v,string $m): void{if(!$v)throw new RuntimeException('FAIL '.$m);echo "PASS {$m}\n";}
// sqlite stand-ins for MySQL-only functions; counts every statement the service prepares
$pdo=new class('sqlite::memory:') extends PDO{public int $n=0;public function prepare(string $q,array $o=[]):PDOStatement|false{$this->n++;return parent::prepare($q,$o);}};
$pdo->sqliteCreateFunction('GREATEST',fn($a,$b)=>max($a,$b),2);
$pdo->sqliteCreateFunction('CONCAT',fn(...$a)=>implode('',$a));
foreach([
'accounts(id INTEGER PRIMARY KEY,customer_id INTEGER,account_no,account_type,balance_paise INTEGER,status)',
'loans(id INTEGER PRIMARY KEY,customer_id INTEGER,status)','loan_schedules(id INTEGER PRIMARY KEY,loan_id INTEGER,due_date,due_paise INTEGER,paid_paise INTEGER)',
'cms_fee_events(id INTEGER PRIMARY KEY,account_id INTEGER,status,total_paise INTEGER,recovered_paise INTEGER)',
'virtual_account_mappings(id INTEGER PRIMARY KEY,account_id INTEGER,virtual_account_number,ifsc,status)',
'customer_bank_info(id INTEGER PRIMARY KEY,customer_id INTEGER,virtual_account_number,ifsc,account_type)',
'zjmacs_virtual_accounts(id INTEGER PRIMARY KEY,cbs_account_id,va_number,state)',
'razorpay_virtual_accounts(id INTEGER PRIMARY KEY,account_no,va_account_number,ifsc,status)'] as $t)$pdo->exec("CREATE TABLE $t");
$pdo->exec("INSERT INTO accounts VALUES (1,7,'1001','SAVINGS',500000,'ACTIVE'),(2,7,'1002','CURRENT',900000,'ACTIVE'),(3,7,'ZJMACS1234567890','SAVING',100,'ACTIVE'),(4,7,'1004','LOAN',0,'ACTIVE'),(5,7,'1005','SAVINGS',10,'ACTIVE'),(9,8,'2001','SAVINGS',1,'ACTIVE')");
$pdo->exec("INSERT INTO loans VALUES (1,7,'ACTIVE')");$pdo->exec("INSERT INTO loan_schedules VALUES (1,1,'2020-01-01',10000,2500)");
$pdo->exec("INSERT INTO cms_fee_events VALUES (1,1,'DUE',1180,180),(2,1,'DUE',500,0),(3,1,'PAID',999,999),(4,2,'DUE',100,0)");
$pdo->exec("INSERT INTO virtual_account_mappings VALUES (1,1,'JMACC111111','IFSC1','ACTIVE'),(2,1,'JMACC222222','IFSC2','ACTIVE'),(3,2,'JMACC1002','IFSC3','ACTIVE'),(4,5,'JMACC555555','IFSC5','PENDING')");
$pdo->exec("INSERT INTO customer_bank_info VALUES (1,7,'JMACC900001','BK1','Savings Account'),(2,7,'JMACC900002','BK2','CURRENT'),(3,7,'JMACC900003','BK3','')");
$pdo->exec("INSERT INTO zjmacs_virtual_accounts VALUES (1,'1005','ZJMACS5555555555','ACTIVE')");
$pdo->exec("INSERT INTO razorpay_virtual_accounts VALUES (1,'1001','RZPVA0001','RZPB0000001','ACTIVE'),(2,'1002','RZPVA0002','RZPB0000001','CLOSED')");
$db=new Database($pdo);$svc=new AccountService($db);
// the pre-c16 implementation, verbatim (per-account queries), driving the same private helpers
$legacy=function(int $customerId) use ($db,$svc): array {
    $call=fn(string $m,...$a)=>(new ReflectionMethod($svc,$m))->invokeArgs($svc,$a);
    $rows=$db->fetchAll("SELECT a.id,a.account_no,a.account_type,a.balance_paise,a.status,COALESCE((SELECT SUM(GREATEST(s.due_paise-s.paid_paise,0)) FROM loans l JOIN loan_schedules s ON s.loan_id=l.id WHERE l.customer_id=a.customer_id AND l.status IN ('ACTIVE','OVERDUE') AND s.due_date<CURRENT_DATE),0) AS loan_overdue_paise FROM accounts a WHERE a.customer_id=? ORDER BY a.id",[$customerId]);
    foreach($rows as &$r){
        $r['type']=$r['account_type'];$r['balance']=Util::rupees($r['balance_paise']);
        $feeDue=(int)($db->fetchOne("SELECT COALESCE(SUM(total_paise-recovered_paise),0) d FROM cms_fee_events WHERE account_id=? AND status='DUE'",[(int)$r['id']])['d']??0);
        $r['unpaid_fees']=Util::rupees($feeDue);$r['net_after_unpaid_fees']=Util::rupees((int)$r['balance_paise']-$feeDue);
        $dec=new ReflectionMethod($svc,'decorateOverdueDisplay');$dec->invokeArgs($svc,[&$r]);
        $va=$db->fetchOne("SELECT virtual_account_number,ifsc,status FROM virtual_account_mappings WHERE account_id=? ORDER BY id DESC LIMIT 1",[(int)$r['id']]);
        $activeVa=($va && ($va['status']??'')==='ACTIVE')?$call('normalizeVirtualAccountNumber',(string)($va['virtual_account_number']??'')):'';
        $acctNoNorm=$call('normalizeVirtualAccountNumber',(string)($r['account_no']??''));
        if($activeVa==='' || ($acctNoNorm!=='' && strcasecmp($activeVa,$acctNoNorm)===0)){
            $activeVa='';
            $scheme=strtoupper(str_replace([' ','_','-'],'',(string)($r['account_type']??'')));
            $types=in_array($scheme,['CD','CURRENT','CURRENTDEPOSIT','CURRENTACCOUNT'],true)?['CURRENT','CD']:(in_array($scheme,['SB','SAVING','SAVINGS','SAVINGACCOUNT','SAVINGSACCOUNT'],true)?['SAVINGS','SAVING','SB']:[]);
            $bank=null;
            if($types){$marks=implode(',',array_fill(0,count($types),'?'));
                $bank=$db->fetchOne("SELECT virtual_account_number,ifsc FROM customer_bank_info WHERE customer_id=? AND COALESCE(virtual_account_number,'')<>'' AND UPPER(REPLACE(REPLACE(REPLACE(COALESCE(account_type,''),' ',''),'_',''),'-','')) IN ($marks) ORDER BY id DESC LIMIT 1",array_merge([$customerId],$types));}
            if(!$bank) $bank=$db->fetchOne("SELECT virtual_account_number,ifsc FROM customer_bank_info WHERE customer_id=? AND COALESCE(virtual_account_number,'')<>'' ORDER BY id DESC LIMIT 1",[$customerId]);
            $bankVa=$call('normalizeVirtualAccountNumber',(string)($bank['virtual_account_number']??''));
            if($bankVa!=='' && ($acctNoNorm==='' || strcasecmp($bankVa,$acctNoNorm)!==0)){$activeVa=$bankVa;$va=['virtual_account_number'=>$bankVa,'ifsc'=>$bank['ifsc']??null,'status'=>'ACTIVE'];}
        }
        $r['va_status']=$activeVa!==''?'ACTIVE':($va['status']??'NOT_ALLOCATED');$r['va_ifsc']=$activeVa!==''?($va['ifsc']??null):null;
        $r['virtual_account']=$activeVa!==''?$activeVa:null;$r['va_display']=$activeVa!==''?$activeVa:($va?'Allocation Pending':'NOT ALLOCATED');
        try{$zj=$db->fetchOne("SELECT va_number,state FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1",[(string)$r['account_no']]);}catch(\Throwable){$zj=null;}
        $zjva=$zj?(string)$zj['va_number']:(preg_match('/^ZJMACS[0-9]{10}$/',(string)$r['account_no'])?(string)$r['account_no']:'');
        if($zjva!==''){$st=$zj?(string)$zj['state']:'RESERVED';$r['virtual_account']=$zjva;$r['va_status']=$st;$d=Util::virtualAccountDisplay($zjva);$r['va_display']=$d!==''?$d:($st!=='ACTIVE'?'Allocation Pending ('.$st.')':'Allocation Pending');}
        $en=new ReflectionMethod($svc,'enrichVirtualAccountFields');$en->invokeArgs($svc,[&$r]);
        unset($r['balance_paise'],$r['account_type'],$r['id']);
    }
    return $rows;
};
foreach([7,8,99] as $cid){
    $pdo->n=0;$old=$legacy($cid);$qOld=$pdo->n;$pdo->n=0;$new=$svc->customerAccounts($cid);$qNew=$pdo->n;
    check($old===$new,"customer $cid: old and new output identical (".count($new)." accounts)");
    echo "  queries old=$qOld new=$qNew\n";
}
$pdo->n=0;$svc->customerAccounts(7);check($pdo->n<=6,'customer 7 (5 accounts) uses <=6 queries, constant in account count');
