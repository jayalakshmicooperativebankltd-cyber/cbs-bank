<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
final class LedgerService {
    public function __construct(private Database $db){}
    public function ensureGl(string $code,string $name,string $category): void {
        $this->db->execute("INSERT INTO gl_accounts(code,name,category) VALUES(?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name),category=VALUES(category)",[$code,$name,$category]);
    }
    public function post(string $description,array $lines,string $reference,?int $branchId=null,string $source='CORE',?string $idempotencyKey=null,?string $businessDate=null): string {
        LedgerPolicy::assertBalanced($lines);
        if($idempotencyKey){ $existing=$this->db->fetchOne("SELECT reference FROM journal_entries WHERE idempotency_key=? LIMIT 1",[$idempotencyKey]); if($existing) return (string)$existing['reference']; }
        $businessDate=$businessDate??Util::date();
        $entry=$this->db->insert("INSERT INTO journal_entries(reference,description,branch_id,business_date,source_module,idempotency_key,created_at) VALUES(?,?,?,?,?,?,NOW())",[$reference,$description,$branchId,$businessDate,$source,$idempotencyKey]);
        foreach($lines as $line){
            $this->db->execute("INSERT INTO journal_lines(entry_id,gl_code,side,amount_paise,account_id) VALUES(?,?,?,?,?)",[$entry,$line['gl_code']??null,strtoupper((string)$line['side']),(int)$line['amount_paise'],$line['account_id']??null]);
        }
        // Central ledger event hook: account-linked debits/credits across CBS modules.
        // Staged in the SAME transaction as the ledger posting, never sent inline.
        $alerts=[];
        foreach($lines as $line){
            if((string)($line['gl_code']??'')!=='GL2000' || (int)($line['account_id']??0)<=0)continue;
            $side=strtoupper((string)$line['side']);
            if(!in_array($side,['DR','CR'],true))continue;
            $acct=(int)$line['account_id'];$key=$acct.':'.$side;
            $alerts[$key]=['account_id'=>$acct,'side'=>$side,'amount_paise'=>($alerts[$key]['amount_paise']??0)+(int)$line['amount_paise']];
        }
        // Dedicated approved templates (loan disbursed/repayment/recovery, FD closed, charge debits) replace the generic alert for these postings.
        $dedicated=$idempotencyKey!==null&&(bool)preg_match('/^(LOAN_DISBURSE|DEPOSIT_CLOSE|LOAN_REPAY|LOAN_AUTO_RECOVERY|OPF|RECOVER|MONTH|MINBAL_AVG|REQ|ISSUE):/',$idempotencyKey);
        if($alerts&&!$dedicated){
            $sms=new SmsAlertService($this->db);
            foreach($alerts as $a){
                if($a['amount_paise']<=0)continue;
                $type=$a['side']==='CR'?'TXN_CREDIT':'TXN_DEBIT';
                $sms->forAccount($a['account_id'],'LEDGER:'.$reference.':'.$a['account_id'].':'.$a['side'],$type,
                    ['ref'=>$reference,'amount_paise'=>$a['amount_paise']]);
            }
        }
        return $reference;
    }
    public function branchTrial(int $branchId,?string $date=null): array {
        $params=[$branchId]; $where='e.branch_id=?'; if($date){$where.=' AND e.business_date=?';$params[]=$date;}
        $rows=$this->db->fetchAll("SELECT l.gl_code,g.name,g.category,SUM(CASE WHEN l.side='DR' THEN l.amount_paise ELSE 0 END) dr_paise,SUM(CASE WHEN l.side='CR' THEN l.amount_paise ELSE 0 END) cr_paise FROM journal_lines l JOIN journal_entries e ON e.id=l.entry_id LEFT JOIN gl_accounts g ON g.code=l.gl_code WHERE $where GROUP BY l.gl_code,g.name,g.category ORDER BY l.gl_code",$params);
        foreach($rows as &$r){$r['dr']=Util::rupees($r['dr_paise']);$r['cr']=Util::rupees($r['cr_paise']);$r['balance']=Util::rupees((int)$r['dr_paise']-(int)$r['cr_paise']);}
        return $rows;
    }
}
