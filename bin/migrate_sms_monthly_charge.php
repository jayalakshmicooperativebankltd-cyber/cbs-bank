<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
// Monthly SMS charge: INR 15.00 (1500 paise) per eligible account per month, one invoice per account/month
// (event key MONTH:SMS:<type>:<YYYY-MM>:<account>). Seeded DISABLED with a far-future effective date: turn it on from
// Super Admin -> Accounting policy after the board schedule and GST treatment are confirmed.
// MIN_BALANCE rows are seeded only so the monthly-average charge can read GST/enabled; the fee amount comes from the average calculation.
$db->execute("INSERT IGNORE INTO cms_fee_policies(code,account_type,amount_paise,gst_bps,threshold_paise,frequency,effective_date,enabled,updated_at) VALUES
 ('SMS','SAVINGS',1500,0,0,'MONTHLY','2099-01-01',0,NOW()),
 ('SMS','CURRENT',1500,0,0,'MONTHLY','2099-01-01',0,NOW()),
 ('MIN_BALANCE','SAVINGS',0,0,0,'MONTHLY','2099-01-01',0,NOW()),
 ('MIN_BALANCE','CURRENT',0,0,0,'MONTHLY','2099-01-01',0,NOW())");
// Existing rows are never overwritten (INSERT IGNORE). Report what is there.
foreach($db->fetchAll("SELECT code,account_type,amount_paise,gst_bps,enabled,effective_date FROM cms_fee_policies WHERE code IN ('SMS','MIN_BALANCE') ORDER BY code,account_type") as $r)
    printf("%-12s %-8s amount INR %s, GST %s bps, %s, effective %s\n",$r['code'],$r['account_type'],number_format($r['amount_paise']/100,2),$r['gst_bps'],$r['enabled']?'ENABLED':'disabled',$r['effective_date']);
