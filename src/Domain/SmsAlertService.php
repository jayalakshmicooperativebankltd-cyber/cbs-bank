<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\Env;
/** Enqueue ONLY. NEVER send an HTTP request from inside a CBS money transaction. */
final class SmsAlertService {
    public function __construct(private Database $db){}
    /** Calling service must pass an ALREADY verified/committed-in-transaction business event. */
    public function queue(int $customerId,string $key,string $kind,array $data): bool {
        if(!Env::bool('SMS_ALERTS_ENABLED',false) || $customerId<=0 || !in_array($kind,SmsAlertPolicy::CODES,true) || $kind==='OTP')return false;
        try{
            $c=$this->db->fetchOne('SELECT mobile FROM customers WHERE id=?',[$customerId]);
            $mobile=SmsAlertPolicy::mobile((string)($c['mobile']??''));
            if($mobile===null)return false;
            $key='CBS:'.hash('sha256',$key);
            $message=SmsAlertPolicy::message($kind,$data);
            $this->db->execute("INSERT INTO notification_queue (customer_id,channel,target,message,template_code,status,attempt_count,event_key,created_at,updated_at) VALUES (?,'SMS',?,?,?,'QUEUED',0,?,NOW(),NOW()) ON DUPLICATE KEY UPDATE id=id",[$customerId,$mobile,$message,$kind,$key]);
            return true;
        }catch(\Throwable $e){
            // CBS financial posting must never be cancelled by a notification failure.
            error_log('SMS_ALERT_ENQUEUE_ERROR: '.get_class($e));
            return false;
        }
    }
    public function forAccount(int $accountId,string $event,string $kind,array $values): bool {
        try{$a=$this->db->fetchOne('SELECT a.customer_id,a.account_no,a.account_type,a.balance_paise,c.name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?',[$accountId]);}
        catch(\Throwable){return false;}
        if(!$a)return false;
        $values['account']=$values['account']??(string)$a['account_no'];
        $values['account_type']=$values['account_type']??(string)$a['account_type'];
        if(!array_key_exists('balance_paise',$values))$values['balance_paise']=(int)$a['balance_paise'];
        $values['name']=$values['name']??(string)$a['name'];
        return $this->queue((int)$a['customer_id'],$event,$kind,$values);
    }
}
