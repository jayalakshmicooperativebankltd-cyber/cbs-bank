<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException};

/**
 * Statement of payments made by third parties on links a customer shared
 * (/pay checkout link, /collect dynamic page, Razorpay payment link).
 *
 * One row per Razorpay payment attempt (keyed by payment id): payer name, contact,
 * amount and SUCCESS / FAILED. This is a reporting record only — it never moves money;
 * the ledger stays owned by RazorpayCheckoutService / RazorpayPaymentLinkService.
 * Only provider-verified data is recorded (signed webhook, signature-checked browser
 * return, or a server-side fetch from the Razorpay API).
 */
final class SharedLinkPaymentStatement {
    public function __construct(private Database $db) {}

    /** Best-effort recording: a statement failure must never break ledger posting or a webhook ack. */
    public static function safeRecord(Database $db,array $payment,string $status,?string $ledgerRef=null,?array $ctx=null): void {
        try{(new self($db))->record($payment,$status,$ledgerRef,$ctx);}
        catch(\Throwable $e){error_log('SHARED_LINK_STATEMENT: '.$e->getMessage());}
    }

    public static function hasSuccess(Database $db,string $paymentId): bool {
        try{return (bool)$db->fetchOne("SELECT 1 FROM shared_link_payments WHERE provider_payment_id=? AND status='SUCCESS'",[$paymentId]);}
        catch(\Throwable){return false;}
    }

    /**
     * @param array $payment Razorpay payment entity (verified).
     * @param array|null $ctx customer_id, branch_id, target_type, target_id, link_kind, link_ref — resolved from the payment when null.
     * @return bool true when a row was written.
     */
    public function record(array $payment,string $status,?string $ledgerRef=null,?array $ctx=null): bool {
        $status=strtoupper($status);
        if(!in_array($status,['SUCCESS','FAILED'],true))throw new HttpException(400,'Invalid statement status');
        $pid=trim((string)($payment['id']??''));
        if(!preg_match('/^pay_[A-Za-z0-9]{8,70}$/D',$pid))return false;
        $ctx=$ctx??$this->resolve($payment);
        if(!$ctx)return false; // not a payment on a CBS link

        $notes=is_array($payment['notes']??null)?$payment['notes']:[];
        $name=self::clean($notes['payer_name']??'',100);
        // The checkout may hide the contact field and submit the Society's billing contact; never show that as the payer's.
        $mobile=self::mobile($notes['payer_mobile']??'');
        if($mobile===''){
            $c=self::mobile($payment['contact']??'');
            if($c!==''&&$c!==self::mobile(Env::get('PAYER_CHECKOUT_CONTACT','')))$mobile=$c;
        }
        $email=strtolower(trim((string)($payment['email']??'')));
        if(filter_var($email,FILTER_VALIDATE_EMAIL)===false||$email===strtolower(trim((string)Env::get('PAYER_CHECKOUT_EMAIL',''))))$email='';
        $vpa=self::clean($payment['vpa']??($payment['upi']['vpa']??''),120);
        $method=strtoupper(self::clean($payment['method']??'',30));
        $amount=(int)($payment['amount']??0);
        if($amount<1)return false;
        $reason=null;
        if($status==='FAILED'){
            $reason=self::clean($payment['error_description']??'',255);
            if($reason==='')$reason=self::clean(($payment['error_reason']??'')?:($payment['error_code']??'Payment failed'),255);
        }
        $ts=(int)($payment['created_at']??0);
        $ledgerRef=$ledgerRef!==null&&$ledgerRef!==''?mb_substr($ledgerRef,0,64):null;

        $this->db->execute(
            'INSERT INTO shared_link_payments(customer_id,branch_id,target_type,target_id,link_kind,link_ref,provider_payment_id,payer_name,payer_contact,payer_email,payer_vpa,method,amount_paise,status,failure_reason,ledger_reference,attempted_at,paid_at,created_at,updated_at)'
            .' VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'.($ts>0?'FROM_UNIXTIME(?)':'NOW()').','.($status==='SUCCESS'?'NOW()':'NULL').',NOW(),NOW())'
            // A SUCCESS row is final: later FAILED/duplicate events may only fill blanks.
            .' ON DUPLICATE KEY UPDATE'
            .' payer_name=COALESCE(payer_name,VALUES(payer_name)),payer_contact=COALESCE(payer_contact,VALUES(payer_contact)),'
            .' payer_email=COALESCE(payer_email,VALUES(payer_email)),payer_vpa=COALESCE(payer_vpa,VALUES(payer_vpa)),method=COALESCE(method,VALUES(method)),'
            .' ledger_reference=COALESCE(VALUES(ledger_reference),ledger_reference),'
            .' failure_reason=IF(status=\'SUCCESS\' OR VALUES(status)=\'SUCCESS\',NULL,VALUES(failure_reason)),'
            .' paid_at=IF(VALUES(status)=\'SUCCESS\',COALESCE(paid_at,NOW()),paid_at),'
            .' status=IF(status=\'SUCCESS\',\'SUCCESS\',VALUES(status)),updated_at=NOW()',
            array_merge([
                (int)$ctx['customer_id'],isset($ctx['branch_id'])?(int)$ctx['branch_id']:null,(string)$ctx['target_type'],(int)$ctx['target_id'],
                (string)$ctx['link_kind'],mb_substr((string)$ctx['link_ref'],0,80),$pid,
                $name!==''?$name:null,$mobile!==''?$mobile:null,$email!==''?$email:null,$vpa!==''?$vpa:null,$method!==''?$method:null,
                $amount,$status,$reason,$ledgerRef,
            ],$ts>0?[$ts]:[])
        );
        return true;
    }

    /** Map a Razorpay payment to the CBS link it was made on. */
    private function resolve(array $payment): ?array {
        $orderId=trim((string)($payment['order_id']??''));
        if($orderId!==''){
            $o=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
            if($o)return self::orderContext($o);
        }
        $notes=is_array($payment['notes']??null)?$payment['notes']:[];
        $ref=trim((string)($notes['cbs_reference']??''));
        $l=null;
        if($ref!=='')$l=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE reference_id=?',[$ref]);
        if(!$l&&!empty($payment['id']))$l=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE provider_payment_id=?',[(string)$payment['id']]);
        return $l?self::linkContext($l):null;
    }

    public static function orderContext(array $o): array {
        return ['customer_id'=>(int)$o['customer_id'],'branch_id'=>(int)$o['branch_id'],'target_type'=>'CURRENT','target_id'=>(int)$o['account_id'],
            'link_kind'=>!empty($o['api_client_id'])?'COLLECT_PAGE':'CHECKOUT_LINK','link_ref'=>(string)$o['provider_order_id']];
    }
    public static function linkContext(array $l): array {
        return ['customer_id'=>(int)$l['customer_id'],'branch_id'=>(int)$l['branch_id'],'target_type'=>(string)$l['target_type'],'target_id'=>(int)$l['target_id'],
            'link_kind'=>'PAYMENT_LINK','link_ref'=>(string)$l['reference_id']];
    }

    /** Customer panel: the logged-in customer's own shared-link payment statement. */
    public function forCustomer(array $user,array $q): array {
        if(($user['role']??'')!=='CUSTOMER'||(int)($user['customer_id']??0)<1)throw new HttpException(403,'Customer login required');
        $where=['p.customer_id=?'];$args=[(int)$user['customer_id']];
        $st=strtoupper(trim((string)($q['status']??'')));
        if($st!==''){if(!in_array($st,['SUCCESS','FAILED'],true))throw new HttpException(400,'status must be SUCCESS or FAILED');$where[]='p.status=?';$args[]=$st;}
        foreach(['from'=>'>=','to'=>'<'] as $k=>$op){
            $d=trim((string)($q[$k]??''));if($d==='')continue;
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d)||!checkdate((int)substr($d,5,2),(int)substr($d,8,2),(int)substr($d,0,4)))throw new HttpException(400,"$k must be YYYY-MM-DD");
            $where[]=$k==='to'?'p.attempted_at < DATE_ADD(?,INTERVAL 1 DAY)':'p.attempted_at >= ?';$args[]=$d;
        }
        $rows=$this->db->fetchAll(
            'SELECT p.*,COALESCE(a.account_no,l.loan_account_no) target_account_no FROM shared_link_payments p'
            .' LEFT JOIN accounts a ON a.id=p.target_id AND p.target_type<>\'LOAN\''
            .' LEFT JOIN loans l ON l.id=p.target_id AND p.target_type=\'LOAN\''
            .' WHERE '.implode(' AND ',$where).' ORDER BY p.attempted_at DESC,p.id DESC LIMIT 1000',$args);
        $sum=['success_count'=>0,'success_amount'=>'0.00','failed_count'=>0,'failed_amount'=>'0.00'];$sp=0;$fp=0;
        $out=[];
        foreach($rows as $r){
            $p=(int)$r['amount_paise'];
            if($r['status']==='SUCCESS'){$sum['success_count']++;$sp+=$p;}else{$sum['failed_count']++;$fp+=$p;}
            $out[]=[
                'id'=>(int)$r['id'],'date'=>(string)$r['attempted_at'],'paid_at'=>$r['paid_at'],
                'payer_name'=>$r['payer_name']??'','payer_contact'=>self::maskMobile((string)($r['payer_contact']??'')),
                'payer_email'=>self::maskEmail((string)($r['payer_email']??'')),'payer_vpa'=>$r['payer_vpa']??'',
                'method'=>$r['method']??'','amount'=>self::rupees($p),'status'=>(string)$r['status'],
                'failure_reason'=>$r['failure_reason']??'','ledger_reference'=>$r['ledger_reference']??'',
                'payment_id'=>(string)$r['provider_payment_id'],'link_kind'=>(string)$r['link_kind'],'link_ref'=>(string)$r['link_ref'],
                'target_type'=>(string)$r['target_type'],'account_no'=>(string)($r['target_account_no']??''),
            ];
        }
        $sum['success_amount']=self::rupees($sp);$sum['failed_amount']=self::rupees($fp);
        return ['summary'=>$sum,'rows'=>$out];
    }

    private static function rupees(int $paise): string {return number_format($paise/100,2,'.','');}
    private static function clean(mixed $v,int $max): string {
        $s=preg_replace('/[\x00-\x1F\x7F]+/u',' ',(string)(is_scalar($v)?$v:''))??'';
        return mb_substr(trim(preg_replace('/\s+/u',' ',$s)??''),0,$max);
    }
    private static function mobile(mixed $v): string {
        $d=preg_replace('/\D+/','',(string)(is_scalar($v)?$v:''))??'';
        if(strlen($d)===12&&str_starts_with($d,'91'))$d=substr($d,2);
        return preg_match('/^[6-9]\d{9}$/D',$d)?$d:'';
    }
    private static function maskMobile(string $m): string {return $m===''?'':str_repeat('X',max(0,strlen($m)-4)).substr($m,-4);}
    private static function maskEmail(string $e): string {
        if($e===''||!str_contains($e,'@'))return '';
        [$u,$d]=explode('@',$e,2);return mb_substr($u,0,2).str_repeat('*',max(1,mb_strlen($u)-2)).'@'.$d;
    }
}
