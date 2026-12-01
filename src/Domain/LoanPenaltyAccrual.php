<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\Env;

/**
 * Overdue-principal penalty accrual (policy: 10% of the approved annual rate; Daily Finance 2.92% p.a.).
 * Modes (env LOAN_PENALTY_MODE): off (default) | shadow (records rows only, never payable) | live (payable via recovery).
 * Penalty never compounds: it is computed on overdue PRINCIPAL only.
 */
final class LoanPenaltyAccrual {
    public function __construct(private Database $db) {}

    public static function mode(): string {
        $m=strtolower((string)(Env::get('LOAN_PENALTY_MODE')??'off'));
        return in_array($m,['shadow','live'],true)?$m:'off';
    }

    /**
     * Pure: constant-overdue-principal segments for days (from, to].
     * $schedule rows: ['due_date'=>'Y-m-d','due_paise'=>int]; $payments rows: ['date'=>'Y-m-d','principal_paise'=>int].
     * A day d is penalty-eligible for an installment when d > due_date + grace. A payment dated d already reduces day d.
     * Daily Finance: grace starts after the final (100th) due date and the whole remaining principal is overdue.
     */
    public static function segments(array $schedule,array $payments,string $fromExclusive,string $toInclusive,int $graceDays,bool $daily): array {
        if(!$schedule||$toInclusive<=$fromExclusive)return [];
        $day=new \DateTimeImmutable($fromExclusive.' 00:00:00 UTC');
        $end=new \DateTimeImmutable($toInclusive.' 00:00:00 UTC');
        if(($end->getTimestamp()-$day->getTimestamp())/86400>3660)throw new \OverflowException('Accrual window too long');
        $lastDue=max(array_column($schedule,'due_date'));
        $totalDue=array_sum(array_map(fn($r)=>(int)$r['due_paise'],$schedule));
        $out=[];$cur=null;
        for($day=$day->modify('+1 day');$day<=$end;$day=$day->modify('+1 day')){
            $d=$day->format('Y-m-d');
            if($daily){
                $eligible=($d>gmdate('Y-m-d',strtotime($lastDue.' UTC')+86400*$graceDays))?$totalDue:0;
            }else{
                $eligible=0;
                foreach($schedule as $r)if($d>gmdate('Y-m-d',strtotime($r['due_date'].' UTC')+86400*$graceDays))$eligible+=(int)$r['due_paise'];
            }
            $paid=0;foreach($payments as $p)if($p['date']<=$d)$paid+=(int)$p['principal_paise'];
            $over=max(0,$eligible-$paid);
            if($cur&&$cur['overdue_principal_paise']===$over){$cur['eligible_days']++;$cur['to']=$d;}
            else{if($cur)$out[]=$cur;$cur=['overdue_principal_paise'=>$over,'eligible_days'=>1,'from'=>$d,'to'=>$d];}
        }
        if($cur)$out[]=$cur;
        return array_values(array_filter($out,fn($s)=>$s['overdue_principal_paise']>0));
    }

    /** Accrues through $through (inclusive, normally yesterday) for one loan. Idempotent per (loan, mode, period_to). */
    public function accrueLoan(int $loanId,string $through): array {
        $mode=self::mode();
        if($mode==='off')return ['status'=>'OFF'];
        return $this->db->transaction(function()use($loanId,$through,$mode){
            $l=$this->db->fetchOne('SELECT * FROM loans WHERE id=? FOR UPDATE',[$loanId]);
            if(!$l||!in_array($l['status'],['ACTIVE','OVERDUE'],true))return ['status'=>'SKIPPED'];
            $sub=$this->db->fetchOne("SELECT * FROM product_subaccounts WHERE entity_id=? AND product_kind IN ('LOAN','GOLD_LOAN')",[$loanId]);
            if(!$sub)return ['status'=>'LEGACY_SKIPPED'];
            $product=$this->db->fetchOne('SELECT code,product_type FROM loan_products WHERE id=?',[$l['product_id']]);
            $daily=strtoupper((string)($product['product_type']??''))==='DAILY';
            $state=$this->db->fetchOne('SELECT * FROM cbs_loan_penalty_state WHERE loan_id=? AND mode=? FOR UPDATE',[$loanId,$mode]);
            if(!$state){
                $eff=(string)(Env::get('LOAN_PENALTY_EFFECTIVE_DATE')??Util::date());
                if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$eff))return ['status'=>'BAD_EFFECTIVE_DATE'];
                $grace=max(0,min(365,(int)(Env::get('LOAN_PENALTY_GRACE_DAYS')??7)));
                $from=gmdate('Y-m-d',strtotime($eff.' UTC')-86400);
                $this->db->execute('INSERT INTO cbs_loan_penalty_state(loan_id,mode,accrued_through,grace_days) VALUES(?,?,?,?)',[$loanId,$mode,$from,$grace]);
                $state=['accrued_through'=>$from,'grace_days'=>$grace];
            }
            $from=(string)$state['accrued_through'];
            if($through<=$from)return ['status'=>'UP_TO_DATE'];
            $rate=(int)$sub['annual_rate_bps'];
            if(!$daily&&$rate<=0){
                $this->db->execute('UPDATE cbs_loan_penalty_state SET accrued_through=? WHERE loan_id=? AND mode=?',[$through,$loanId,$mode]);
                return ['status'=>'NO_RATE'];
            }
            $schedule=$this->db->fetchAll('SELECT due_date,due_paise FROM loan_schedules WHERE loan_id=? ORDER BY installment_no',[$loanId]);
            $payments=[];
            foreach($this->db->fetchAll("SELECT DATE(posted_at) d,principal_delta_paise FROM product_subaccount_events WHERE subaccount_id=? AND event_type='REPAY'",[$sub['id']]) as $e)$payments[]=['date'=>$e['d'],'principal_paise'=>-(int)$e['principal_delta_paise']];
            $segs=self::segments($schedule,$payments,$from,$through,(int)$state['grace_days'],$daily);
            $penalty=$segs?CbsChargeCalculator::penaltyForPeriods($segs,$rate,$daily):0;
            if($penalty>0){
                $this->db->execute('INSERT IGNORE INTO cbs_loan_penalty_accruals(loan_id,mode,period_from,period_to,rate_bps,grace_days,penalty_paise,details,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())',
                    [$loanId,$mode,gmdate('Y-m-d',strtotime($from.' UTC')+86400),$through,$daily?292:intdiv($rate,10),(int)$state['grace_days'],$penalty,json_encode($segs,JSON_UNESCAPED_SLASHES)]);
            }
            $this->db->execute('UPDATE cbs_loan_penalty_state SET accrued_through=? WHERE loan_id=? AND mode=?',[$through,$loanId,$mode]);
            return ['status'=>'ACCRUED','mode'=>$mode,'penalty_paise'=>$penalty,'segments'=>count($segs)];
        });
    }
}
