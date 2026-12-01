<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\Env;

/**
 * Monthly-average minimum balance service charge (6.6% of the average shortfall, optional cap).
 * Modes (env CMS_MINBAL_MODE): off (default) | shadow (records outcomes only) | live (posts charge, queues SMS notice).
 * In live mode the old fixed month-end-balance MIN_BALANCE charge is skipped so the two never run in parallel.
 */
final class MinBalanceAverage {
    public function __construct(private Database $db, private CmsAccounting $cms) {}

    public static function mode(): string {
        $m=strtolower((string)(Env::get('CMS_MINBAL_MODE')??'off'));
        return in_array($m,['shadow','live'],true)?$m:'off';
    }

    /** Pure decision. $daily: date=>closing paise for the period. $lastNotice: null or ['status','grace_ends']. */
    public static function decide(array $rule,array $daily,string $periodStart,string $periodEnd,?string $openedDate,?array $lastNotice,string $today): array {
        $from=($openedDate&&$openedDate>$periodStart)?$openedDate:$periodStart;
        if($from>$periodEnd)return ['outcome'=>'NOT_OPEN','fee'=>0,'days'=>0,'avg'=>0];
        $balances=[];
        for($t=strtotime($from.' UTC');$t<=strtotime($periodEnd.' UTC');$t+=86400){
            $d=gmdate('Y-m-d',$t);
            if(!array_key_exists($d,$daily))return ['outcome'=>'REVIEW_MISSING_DAYS','fee'=>0,'days'=>0,'avg'=>0,'missing'=>$d];
            $balances[]=(int)$daily[$d];
        }
        $days=count($balances);$avg=intdiv(array_sum($balances),$days);
        $fee=CbsChargeCalculator::minimumBalanceFee((int)$rule['required_paise'],$balances,isset($rule['cap_paise'])?(int)$rule['cap_paise']:null);
        $fee=$rule['rate_bps']==660?$fee:self::feeAtRate($rule,$balances);
        $base=['fee'=>$fee,'days'=>$days,'avg'=>$avg];
        if($fee<=0)return ['outcome'=>'NO_SHORTFALL']+$base;
        $open=$lastNotice&&$lastNotice['status']==='NOTICE';
        if(!$lastNotice||$lastNotice['status']==='CURED')return ['outcome'=>'NOTICE']+$base;
        if($open&&$lastNotice['grace_ends']>$today)return ['outcome'=>'IN_GRACE']+$base;
        return ['outcome'=>'BILL']+$base; // grace over, or already billed in an earlier month
    }
    private static function feeAtRate(array $rule,array $balances): int {
        $days=count($balances);$short=max(0,(int)$rule['required_paise']*$days-array_sum($balances));
        $fee=intdiv($short*(int)$rule['rate_bps']+intdiv($days*10000,2),$days*10000);
        return isset($rule['cap_paise'])?min($fee,(int)$rule['cap_paise']):$fee;
    }

    /** End-of-day closing balances for active accounts. Idempotent; never overwrites an existing day. */
    public function captureSnapshots(string $date): int {
        return $this->db->execute("INSERT IGNORE INTO cbs_daily_balance_snapshots(account_id,snap_date,closing_paise,captured_at)
            SELECT id,?,COALESCE(balance_paise,0),NOW() FROM accounts WHERE status='ACTIVE' AND UPPER(account_type) IN ('SAVINGS','SAVING','CURRENT','CD')",[$date]);
    }

    /** One reminder per account per day while the verified day-end balance is below the minimum. Live mode only. */
    public function dailyReminders(string $date): int {
        if(self::mode()!=='live')return 0;
        $sms=new SmsAlertService($this->db);$n=0;
        foreach($this->db->fetchAll('SELECT * FROM cbs_min_balance_rules WHERE enabled=1 AND effective_date<=?',[$date]) as $rule){
            $types=$rule['account_type']==='SAVINGS'?['SAVINGS','SAVING']:['CURRENT','CD'];
            foreach($this->db->fetchAll("SELECT a.id,a.customer_id,a.account_no,s.closing_paise FROM accounts a JOIN cbs_daily_balance_snapshots s ON s.account_id=a.id AND s.snap_date=? WHERE a.status='ACTIVE' AND UPPER(a.account_type) IN (?,?) AND s.closing_paise<? ORDER BY a.id",[$date,$types[0],$types[1],(int)$rule['required_paise']]) as $a){
                $sms->queue((int)$a['customer_id'],'MINBAL_DAILY:'.$a['id'].':'.$date,'MIN_BALANCE_DAILY_REMINDER',['account_type'=>ucfirst(strtolower((string)$rule['account_type'])),'account'=>$a['account_no'],'balance_paise'=>(int)$a['closing_paise'],'minimum_paise'=>(int)$rule['required_paise'],'shortfall_paise'=>(int)$rule['required_paise']-(int)$a['closing_paise']]);$n++;
            }
        }
        return $n;
    }

    /** Runs the month-end evaluation. Call on the last calendar day, before any new service debits. */
    public function runMonth(string $period,?int $branchId=null): array {
        $mode=self::mode();
        if($mode==='off')return ['mode'=>'off'];
        $today=Util::date();
        $this->captureSnapshots($today);
        $start=$period.'-01';$end=gmdate('Y-m-t',strtotime($start.' UTC'));
        $out=['mode'=>$mode,'notice'=>0,'billed'=>0,'in_grace'=>0,'no_shortfall'=>0,'review'=>[],'errors'=>[]];
        foreach($this->db->fetchAll("SELECT * FROM cbs_min_balance_rules WHERE enabled=1 AND effective_date<=?",[$start]) as $rule){
            $types=$rule['account_type']==='SAVINGS'?['SAVINGS','SAVING']:['CURRENT','CD'];
            $sql="SELECT id,created_at,balance_paise,customer_id FROM accounts WHERE UPPER(account_type) IN (?,?) AND status='ACTIVE'";$args=$types;
            if($branchId!==null){$sql.=' AND branch_id=?';$args[]=$branchId;}
            foreach($this->db->fetchAll($sql.' ORDER BY id',$args) as $acc){
                try{$this->db->transaction(function()use($rule,$acc,$period,$start,$end,$today,$mode,&$out){
                    $id=(int)$acc['id'];
                    $a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$id]);
                    if(!$a||$a['status']!=='ACTIVE')return;
                    $daily=[];foreach($this->db->fetchAll('SELECT snap_date,closing_paise FROM cbs_daily_balance_snapshots WHERE account_id=? AND snap_date BETWEEN ? AND ?',[$id,$start,$end]) as $r)$daily[$r['snap_date']]=(int)$r['closing_paise'];
                    // Reconcile: today's snapshot must equal the live ledger balance before any debit.
                    if(isset($daily[$today])&&$daily[$today]!==(int)$a['balance_paise']){$out['review'][]=['account_id'=>$id,'reason'=>'SNAPSHOT_MISMATCH'];return;}
                    $opened=$acc['created_at']?substr((string)$acc['created_at'],0,10):null;
                    $last=$this->db->fetchOne('SELECT status,grace_ends FROM cbs_min_balance_notices WHERE account_id=? ORDER BY id DESC LIMIT 1',[$id]);
                    $d=self::decide($rule,$daily,$start,$end,$opened,$last,$today);
                    $this->db->execute('INSERT IGNORE INTO cbs_min_balance_runs(account_id,period_key,mode,outcome,day_count,avg_paise,required_paise,fee_paise,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())',[$id,$period,$mode,$d['outcome'],$d['days'],$d['avg'],(int)$rule['required_paise'],$d['fee']]);
                    switch($d['outcome']){
                        case 'REVIEW_MISSING_DAYS':$out['review'][]=['account_id'=>$id,'reason'=>'MISSING_DAY '.$d['missing']];return;
                        case 'NO_SHORTFALL':
                            $out['no_shortfall']++;
                            if($mode==='live'&&$last&&$last['status']==='NOTICE')$this->db->execute("UPDATE cbs_min_balance_notices SET status='CURED' WHERE account_id=? AND status='NOTICE'",[$id]);
                            return;
                        case 'IN_GRACE':$out['in_grace']++;return;
                        case 'NOTICE':
                            $out['notice']++;
                            if($mode!=='live')return;
                            $graceEnds=gmdate('Y-m-d',strtotime($today.' UTC')+86400*(int)$rule['grace_days']);
                            $this->db->execute("INSERT IGNORE INTO cbs_min_balance_notices(account_id,period_key,notice_date,grace_ends,status,created_at) VALUES(?,?,?,?,'NOTICE',NOW())",[$id,$period,$today,$graceEnds]);
                            (new SmsAlertService($this->db))->queue((int)$a['customer_id'],'MINBAL_NOTICE:'.$id.':'.$period,'MIN_BALANCE_NOTICE',['account'=>$a['account_no'],'grace_date'=>$graceEnds]);
                            return;
                        case 'BILL':
                            $out['billed']++;
                            if($mode!=='live')return;
                            $this->cms->billMinBalanceAverageInTransaction($id,(int)$d['fee'],$period,'AVG '.$d['avg'].' of '.$rule['required_paise'].' over '.$d['days'].' days');
                            $this->db->execute("UPDATE cbs_min_balance_notices SET status='BILLED' WHERE account_id=? AND status='NOTICE'",[$id]);
                            return;
                    }
                });}catch(\Throwable $e){$out['errors'][]=['account_id'=>(int)$acc['id'],'error'=>$e->getMessage()];}
            }
        }
        return $out;
    }
}
