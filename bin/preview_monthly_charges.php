<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Domain\Util;
// READ-ONLY. Shows what the monthly SMS charge would bill for a month, per branch. Posts nothing.
$db=\Jayalakshmi\Core\Database::fromEnv();
$period=$argv[1]??substr(Util::date(),0,7);
if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$period)){fwrite(STDERR,"Usage: php bin/preview_monthly_charges.php [YYYY-MM]\n");exit(2);}
$start=$period.'-01';
foreach($db->fetchAll("SELECT * FROM cms_fee_policies WHERE code='SMS' ORDER BY account_type") as $p){
    $types=$p['account_type']==='SAVINGS'?['SAVINGS','SAVING']:['CURRENT','CD'];
    $on=(int)$p['enabled']&&$p['effective_date']<=$start;
    echo "SMS {$p['account_type']}: INR ".number_format($p['amount_paise']/100,2)." + GST {$p['gst_bps']} bps, ".($on?'ACTIVE for this month':'NOT active for this month (disabled or future effective date)')."\n";
    $rows=$db->fetchAll("SELECT a.branch_id,COUNT(*) n,SUM(EXISTS(SELECT 1 FROM cms_fee_events e WHERE e.event_key=CONCAT('MONTH:SMS:',?,':',?,':',a.id))) already
        FROM accounts a JOIN cms_account_fee_eligibility f ON f.account_id=a.id AND f.code='SMS' AND f.enabled=1
        WHERE UPPER(a.account_type) IN (?,?) AND a.status='ACTIVE' GROUP BY a.branch_id ORDER BY a.branch_id",[$p['account_type'],$period,$types[0],$types[1]]);
    if(!$rows){echo "  no eligible accounts\n";continue;}
    foreach($rows as $r){
        $todo=(int)$r['n']-(int)$r['already'];$base=$todo*(int)$p['amount_paise'];$gst=intdiv($base*(int)$p['gst_bps']+5000,10000);
        printf("  branch %d: %d eligible, %d already billed, %d to bill = INR %s (GST INR %s)\n",$r['branch_id'],$r['n'],$r['already'],$todo,number_format($base/100,2),number_format($gst/100,2));
    }
}
