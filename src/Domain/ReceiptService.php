<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
final class ReceiptService {
    public function __construct(private Database $db){}
    public function create(?int $customerId,string $service,int $amount,string $reference,string $channel='SYSTEM',int $charges=0,int $tax=0): array {
        $no=Util::ref('RCP'); $total=$amount+$charges+$tax;
        $id=$this->db->insert("INSERT INTO receipts(receipt_no,reference,customer_id,service_type,amount_paise,charges_paise,tax_paise,total_paise,status,channel,created_at) VALUES(?,?,?,?,?,?,?,?, 'SUCCESS',?,NOW())",[$no,$reference,$customerId,$service,$amount,$charges,$tax,$total,$channel]);
        // Financial entries already generate a per-account alert. Avoid a second receipt SMS.
        if($customerId!==null && $customerId>0){
            try{
                $hasAccountPosting=$this->db->fetchOne("SELECT l.id FROM journal_entries e JOIN journal_lines l ON l.entry_id=e.id JOIN accounts a ON a.id=l.account_id WHERE e.reference=? AND a.customer_id=? AND l.gl_code='GL2000' LIMIT 1",[$reference,$customerId]);
                if(!$hasAccountPosting&&$service!=='LOAN_REPAYMENT')(new SmsAlertService($this->db))->queue($customerId,'RECEIPT:'.$reference.':'.$customerId,'SERVICE',
                    ['ref'=>$reference,'service'=>$service,'amount_paise'=>$total]);
            }catch(\Throwable){error_log('SMS_RECEIPT_ALERT_ENQUEUE_ERROR');}
        }
        return ['id'=>$id,'receipt_no'=>$no,'reference'=>$reference,'amount'=>Util::rupees($amount),'charges'=>Util::rupees($charges),'tax'=>Util::rupees($tax),'total'=>Util::rupees($total),'status'=>'SUCCESS'];
    }
}
