<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\SmsAlertService;
if(!Env::bool('SMS_REMINDERS_ENABLED',false)){echo "Reminder feature OFF\n";exit;}
$db=Database::fromEnv();$sms=new SmsAlertService($db);
$tomorrow=gmdate('Y-m-d',time()+86400);
// Loan schedule status must still be DUE/PARTIAL; do not notify paid/closed accounts.
$rows=$db->fetchAll("SELECT s.id,l.customer_id,l.loan_account_no,(s.due_paise-s.paid_paise) AS emi_paise FROM loan_schedules s JOIN loans l ON l.id=s.loan_id WHERE s.due_date=? AND s.status IN ('DUE','PARTIAL') AND l.status IN ('ACTIVE','OVERDUE') AND s.paid_paise<s.due_paise LIMIT 3000",[$tomorrow]);
$count=0;
foreach($rows as $r)if($sms->queue((int)$r['customer_id'],'LOAN_INSTALLMENT_DUE:'.$r['id'].':'.$tomorrow,'REMINDER',['account'=>$r['loan_account_no'],'amount_paise'=>(int)$r['emi_paise'],'due_date'=>date('d-m-Y',time()+86400)]))$count++;
echo "Loan reminder events processed={$count} (deduped by event_key).\n";

// ---- Loan EMI overdue warning: once per overdue episode (keyed on the earliest unpaid overdue installment), with the penalty grace end date.
$grace=max(0,min(365,(int)(Env::get('LOAN_PENALTY_GRACE_DAYS')??7)));
$today=gmdate('Y-m-d');
$over=$db->fetchAll("SELECT l.id loan_id,l.customer_id,l.loan_account_no,MIN(s.id) first_id,MIN(s.due_date) first_due,SUM(s.due_paise-s.paid_paise) overdue_paise FROM loan_schedules s JOIN loans l ON l.id=s.loan_id WHERE s.due_date<? AND s.status IN ('DUE','PARTIAL') AND s.paid_paise<s.due_paise AND l.status IN ('ACTIVE','OVERDUE') GROUP BY l.id,l.customer_id,l.loan_account_no LIMIT 3000",[$today]);
$overdue=0;
foreach($over as $r){
    $graceEndDate=gmdate('Y-m-d',strtotime($r['first_due'].' UTC')+86400*$grace);
    if($graceEndDate<$today)continue; // grace already over: a "pay by" date in the past would mislead
    $sms->queue((int)$r['customer_id'],'LOAN_OVERDUE:'.$r['loan_id'].':'.$r['first_id'],'LOAN_EMI_OVERDUE',['loan_account'=>$r['loan_account_no'],'amount_paise'=>(int)$r['overdue_paise'],'grace_end'=>gmdate('d-m-Y',strtotime($graceEndDate.' UTC'))]);
    $overdue++;
}
echo "Loan overdue warnings processed={$overdue} (one per overdue episode).\n";

// ---- FD maturity reminder: FD_MATURITY_REMINDER_DAYS (default 7) days before maturity, only for funded, active FDs.
$days=max(1,min(60,(int)(Env::get('FD_MATURITY_REMINDER_DAYS')??7)));
$mdate=gmdate('Y-m-d',time()+86400*$days);
$fds=$db->fetchAll("SELECT id,customer_id,subaccount_no,maturity_date FROM product_subaccounts WHERE product_kind='FD' AND status='ACTIVE' AND maturity_date=? LIMIT 3000",[$mdate]);
foreach($fds as $f)$sms->queue((int)$f['customer_id'],'FD_MATURITY:'.$f['id'].':'.$f['maturity_date'],'FD_MATURITY_REMINDER',['ref'=>$f['subaccount_no'],'maturity_date'=>gmdate('d-m-Y',strtotime($f['maturity_date'].' UTC'))]);
echo "FD maturity reminders processed=".count($fds)." (maturing on {$mdate}).\n";
