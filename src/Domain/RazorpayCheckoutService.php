<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException};

/**
 * Razorpay Standard Checkout (the native "Payment Options" modal) for current-account collection.
 * Creates a Razorpay Order, serves only public, safe fields to the hosted /pay page, and credits the
 * bound current account from the verified payment.captured / order.paid webhook — same ledger policy
 * as the payment-link path. The Razorpay secret never reaches the browser.
 */
final class RazorpayCheckoutService {
    private RazorpayLinkApi $api;
    public function __construct(private Database $db,?RazorpayLinkApi $api=null){$this->api=$api??new RazorpayLinkApi();}

    private static function enabled(): void {
        if(!RazorpaySettings::bool('RAZORPAY_PAYMENT_LINKS_ENABLED',false))throw new HttpException(503,'Razorpay collection is disabled');
    }
    private function currentAccount(int $accountId): array {
        $a=$this->db->fetchOne('SELECT a.*,c.name customer_name,c.mobile customer_mobile FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?',[$accountId]);
        if(!$a||strtoupper((string)$a['status'])!=='ACTIVE'||!in_array(strtoupper((string)$a['account_type']),['CURRENT','CD'],true))throw new HttpException(409,'Active Current account required');
        return $a;
    }

    /** Customer creates a checkout order for their own current account. */
    public function createForCustomer(array $x,array $user): array {
        self::enabled();
        $accountId=(int)($x['account_id']??0);if($accountId<1)throw new HttpException(400,'account_id is required');
        $a=$this->currentAccount($accountId);
        if((int)$a['customer_id']!==(int)($user['customer_id']??0))throw new HttpException(403,'Not your account');
        return $this->makeOrder($a,$x['amount']??null,null);
    }
    /** Branch staff / Super Admin create a checkout order for a Current account in their branch. */
    public function createForStaff(array $x,array $user): array {
        self::enabled();
        if(!in_array($user['role']??'',['SUPER_ADMIN','ADMIN','STAFF'],true))throw new HttpException(403,'Branch staff only');
        $a=$this->currentAccount((int)($x['account_id']??0));
        BranchPolicy::assertAccess($user,(int)$a['branch_id']);
        return $this->makeOrder($a,$x['amount']??null,null,null,'BRANCH_STAFF');
    }
    /** External client creates a checkout order for the bound current account. */
    public function createForClient(array $client,array $x): array {
        self::enabled();
        $a=$this->currentAccount((int)$client['account_id']);
        $receipt=null;
        $ref=trim((string)($x['reference']??''));
        if($ref!==''){
            // The client's own reference, namespaced per client so two clients can never collide. Same reference = same order (safe retry).
            if(!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$ref))throw new HttpException(400,'reference may contain only letters, digits, _ or - (max 64)');
            $receipt=self::receiptFor((int)$client['id'],$ref);
            $prior=$this->db->fetchOne('SELECT provider_order_id,amount_paise FROM razorpay_orders WHERE receipt=? AND api_client_id=?',[$receipt,(int)$client['id']]);
            if($prior){
                if((int)$prior['amount_paise']!==RazorpayLinkPolicy::amountPaise($x['amount']??null))throw new HttpException(409,'This reference was already used with a different amount');
                return $this->checkoutParams((string)$prior['provider_order_id']);
            }
        }
        return $this->makeOrder($a,$x['amount']??null,(int)$client['id'],$receipt,null,$ref!==''?$ref:null);
    }

    /** Razorpay receipts are limited to 40 chars: short references are used as-is (c<id>-<ref>); longer ones are hashed. The full reference is kept in client_reference. */
    public static function receiptFor(int $clientId,string $ref): string {
        $p='c'.$clientId.'-';
        return strlen($p.$ref)<=40?$p.$ref:$p.'h'.substr(sha1($ref),0,20);
    }
    private static ?bool $hasRefCol=null;
    private function hasRefColumn(): bool {
        if(self::$hasRefCol===null){try{self::$hasRefCol=(bool)$this->db->fetchOne("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='razorpay_orders' AND COLUMN_NAME='client_reference'");}catch(\Throwable){self::$hasRefCol=false;}}
        return self::$hasRefCol;
    }

    private function makeOrder(array $a,mixed $amount,?int $apiClientId,?string $receipt=null,?string $source=null,?string $clientRef=null): array {
        $paise=RazorpayLinkPolicy::amountPaise($amount);
        $max=Env::int('RAZORPAY_LINK_MAX_PAISE',100000000);
        if($paise>$max)throw new HttpException(400,'Amount exceeds configured collection limit');
        $receipt=$receipt??('JLORD'.strtoupper(bin2hex(random_bytes(10))));
        // These notes are what the Razorpay Dashboard shows against the order/payment, so the account holder is identifiable there.
        $holder=(string)($this->db->fetchOne('SELECT name FROM customers WHERE id=?',[(int)$a['customer_id']])['name']??'');
        $client=$apiClientId?$this->db->fetchOne('SELECT key_id,label FROM collection_api_clients WHERE id=?',[$apiClientId]):null;
        $notes=[
            'customer_name'=>mb_substr($holder,0,100),
            'account_holder'=>mb_substr($holder,0,100),
            'cbs_account'=>Util::virtualAccountDisplay((string)$a['account_no'])?:(string)$a['account_no'],
            'cbs_customer_id'=>(string)$a['customer_id'],
            'receipt'=>$receipt,
            'source'=>$client?('API_KEY '.$client['key_id'].(!empty($client['label'])?' ('.mb_substr((string)$client['label'],0,60).')':'')):($source??'CUSTOMER_PORTAL'),
        ];
        if($clientRef!==null)$notes['client_reference']=$clientRef;
        $res=$this->api->createOrder([
            'amount'=>$paise,'currency'=>'INR','receipt'=>$receipt,'payment_capture'=>1,
            'notes'=>$notes,
        ]);
        $orderId=trim((string)($res['id']??''));
        if(!preg_match('/^order_[A-Za-z0-9]{8,70}$/D',$orderId)||(int)($res['amount']??-1)!==$paise||strtoupper((string)($res['currency']??''))!=='INR')
            throw new HttpException(502,'Provider did not return a valid order');
        $this->db->insert('INSERT INTO razorpay_orders(provider_order_id,receipt,account_id,customer_id,branch_id,amount_paise,status,api_client_id,created_at,updated_at) VALUES(?,?,?,?,?,?,\'CREATED\',?,NOW(),NOW())',
            [$orderId,$receipt,(int)$a['id'],(int)$a['customer_id'],(int)$a['branch_id'],$paise,$apiClientId]);
        if($clientRef!==null&&$this->hasRefColumn())$this->db->execute('UPDATE razorpay_orders SET client_reference=? WHERE provider_order_id=?',[$clientRef,$orderId]);
        return $this->checkoutParams($orderId);
    }

    /** Public, browser-safe fields needed to open Razorpay Checkout (no secret). */
    public function checkoutParams(string $orderId): array {
        $o=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
        if(!$o)throw new HttpException(404,'Order not found');
        $a=$this->db->fetchOne('SELECT a.account_no,c.name customer_name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?',[(int)$o['account_id']]);

        // Shared links can be opened by anyone. Use only the approved society billing contact.
        $configuredContact=trim((string)Env::get('PAYER_CHECKOUT_CONTACT',''));
        $digits=preg_replace('/[\s().-]+/','',$configuredContact);
        $payerEmail=trim((string)Env::get('PAYER_CHECKOUT_EMAIL',''));
        $hasContact=preg_match('/^(?:\+91|91)?([6-9][0-9]{9})$/D',$digits,$contactMatches)===1;
        $skipContact=$hasContact&&filter_var($payerEmail,FILTER_VALIDATE_EMAIL)!==false;
        $vaDisp=Util::virtualAccountDisplay((string)($a['account_no']??''));
        try{$zj=$this->db->fetchOne('SELECT va_number FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1',[(string)($a['account_no']??'')]);if($zj)$vaDisp=Util::virtualAccountDisplay((string)$zj['va_number']);}catch(\Throwable){}
        return [
            'key_id'=>RazorpaySettings::secret('RAZORPAY_KEY_ID'),
            'order_id'=>$orderId,
            'amount'=>(int)$o['amount_paise'],
            'currency'=>'INR',
            'status'=>(string)$o['status'],
            'ledger_reference'=>(string)($o['ledger_reference']??''),
            'name'=>'JAYA LAKSHMI',
            'description'=>'Current Account Deposit - '.(string)($a['customer_name']??''),
            'account_no'=>(string)($a['account_no']??''),
            'virtual_account_display'=>$vaDisp,
            'customer_name'=>(string)($a['customer_name']??''),
            'prefill'=>$skipContact?['name'=>'','contact'=>'+91'.$contactMatches[1],'email'=>$payerEmail]:['name'=>'','contact'=>null],
            'hide_contact'=>$skipContact,
            'pay_url'=>(string)Env::get('PUBLIC_CORE_URL','').'/pay/?o='.$orderId,
        ];
    }

    /** Credit the bound current account from a verified captured payment. Returns null if the order is not ours. */
    public function receiveVerifiedOrderPaid(string $orderId,int $amountPaise,string $paymentId,?array $payment=null): ?array {
        self::enabled();
        $exists=$this->db->fetchOne('SELECT id FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
        if(!$exists)return null; // not a CBS checkout order; let other handlers process it
        $res=$this->db->transaction(function()use($orderId,$amountPaise,$paymentId){
            $o=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE provider_order_id=? FOR UPDATE',[$orderId]);
            if(!$o)throw new HttpException(409,'Order vanished during processing');
            if((string)$o['status']==='PAID')return ['status'=>'POSTED','reference'=>$o['ledger_reference'],'duplicate'=>true];
            if($amountPaise!==(int)$o['amount_paise'])throw new HttpException(422,'Order amount mismatch');
            $targetId=(int)$o['account_id'];$branchId=(int)$o['branch_id'];
            $a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$targetId]);
            if(!$a||$a['status']!=='ACTIVE'||!in_array(strtoupper((string)$a['account_type']),['CURRENT','CD'],true))throw new HttpException(409,'Target current account unavailable');
            CmsAccounting::assertIncoming($this->db,$a);
            $idem='RZPORD:'.$orderId;
            $prior=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=?',[$idem]);
            if($prior){$ref=(string)$prior['reference'];}
            else{
                $ledger=new LedgerService($this->db);$ledger->ensureGl('GL1300','Bank Clearing','ASSET');
                $ref=Util::ref('RZPORD');
                $this->db->execute('UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?',[$amountPaise,$targetId]);
                $ledger->post('Verified Razorpay Checkout collection',[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amountPaise],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$amountPaise,'account_id'=>$targetId]],$ref,$branchId,'RAZORPAY_ORDER',$idem);
                (new ReceiptService($this->db))->create((int)$o['customer_id'],'RAZORPAY_ORDER_CREDIT',$amountPaise,$ref,'RAZORPAY');
            }
            $this->db->execute("UPDATE razorpay_orders SET status='PAID',provider_payment_id=?,ledger_reference=?,paid_at=NOW(),updated_at=NOW() WHERE id=?",[$paymentId!==''?$paymentId:null,$ref,(int)$o['id']]);
            return ['status'=>'POSTED','reference'=>$ref,'account_no'=>(string)$a['account_no']];
        });
        if(($res['status']??'')==='POSTED'&&empty($res['duplicate'])&&$paymentId!==''){
            $o2=$this->db->fetchOne('SELECT account_id FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
            if($o2)OnlinePlatformFee::afterVerifiedPayment($this->db,'RAZORPAY_ORDER',$paymentId,'CURRENT',(int)$o2['account_id'],$amountPaise,$this->api);
        }
        // Shared-link payment statement for the account holder (payer name, amount, SUCCESS). Outside the ledger transaction.
        if(($res['status']??'')==='POSTED'&&$paymentId!==''&&!SharedLinkPaymentStatement::hasSuccess($this->db,$paymentId)){
            if($payment===null||trim((string)($payment['id']??''))!==$paymentId){
                try{$payment=$this->api->fetchPayment($paymentId);}catch(\Throwable){$payment=['id'=>$paymentId,'amount'=>$amountPaise,'order_id'=>$orderId];}
            }
            $o3=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
            if($o3)SharedLinkPaymentStatement::safeRecord($this->db,$payment,'SUCCESS',(string)($res['reference']??''),SharedLinkPaymentStatement::orderContext($o3));
        }
        // Best-effort: notify the owning Collection API client's webhook (outside the ledger transaction).
        if(($res['status']??'')==='POSTED'&&empty($res['duplicate'])){
            try{$o=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
                if($o&&!empty($o['api_client_id']))(new CollectionApiService($this->db))->notifyForOrder($o,(int)$o['amount_paise'],(string)($res['reference']??''));
            }catch(\Throwable $e){error_log('ORDER_CLIENT_NOTIFY: '.$e->getMessage());}
        }
        return $res;
    }

    /**
     * After Razorpay Checkout succeeds in the browser, verify the payment signature and post to the ledger.
     * Idempotent with the webhook path (same RZPORD idempotency key).
     */
    public function confirmFromBrowser(string $orderId,array $body): array {
        self::enabled();
        $orderId=trim($orderId);
        if(!preg_match('/^order_[A-Za-z0-9]{8,70}$/D',$orderId))throw new HttpException(400,'Invalid order id');
        $paymentId=trim((string)($body['razorpay_payment_id']??''));
        $signature=trim((string)($body['razorpay_signature']??''));
        if($paymentId==='')throw new HttpException(400,'razorpay_payment_id is required');
        $keySecret=RazorpaySettings::secret('RAZORPAY_KEY_SECRET');
        if(!RazorpayLinkPolicy::checkoutSignatureValid($orderId,$paymentId,$signature,$keySecret))
            throw new HttpException(401,'Payment signature invalid');
        $payment=$this->api->fetchPayment($paymentId);
        if(strtolower((string)($payment['status']??''))!=='captured')
            throw new HttpException(422,'Payment not captured yet');
        if(trim((string)($payment['order_id']??''))!==$orderId)
            throw new HttpException(422,'Payment does not belong to this order');
        $amountPaise=(int)($payment['amount']??0);
        if($amountPaise<100)throw new HttpException(422,'Invalid payment amount');
        $res=$this->receiveVerifiedOrderPaid($orderId,$amountPaise,$paymentId,$payment);
        if($res===null)throw new HttpException(404,'Order not found');
        return $res;
    }

    /**
     * Browser reports a failed attempt (Razorpay Checkout `payment.failed`). Nothing from the browser is trusted:
     * the payment is fetched from Razorpay and must belong to this order. A failed attempt is only recorded on the
     * account holder's shared-link statement — it never touches the ledger. If it actually captured, it is credited.
     */
    public function reportBrowserFailure(string $orderId,array $body): array {
        self::enabled();
        $orderId=trim($orderId);
        if(!preg_match('/^order_[A-Za-z0-9]{8,70}$/D',$orderId))throw new HttpException(400,'Invalid order id');
        $paymentId=trim((string)($body['razorpay_payment_id']??''));
        if(!preg_match('/^pay_[A-Za-z0-9]{8,70}$/D',$paymentId))throw new HttpException(400,'Invalid payment id');
        $o=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
        if(!$o)throw new HttpException(404,'Order not found');
        $payment=$this->api->fetchPayment($paymentId);
        if(trim((string)($payment['order_id']??''))!==$orderId)throw new HttpException(422,'Payment does not belong to this order');
        $st=strtolower((string)($payment['status']??''));
        if($st==='captured'){
            $res=$this->receiveVerifiedOrderPaid($orderId,(int)($payment['amount']??0),$paymentId,$payment);
            return $res??['status'=>'UNKNOWN'];
        }
        if($st!=='failed')return ['status'=>'PENDING','provider_status'=>$st];
        (new SharedLinkPaymentStatement($this->db))->record($payment,'FAILED',null,SharedLinkPaymentStatement::orderContext($o));
        return ['status'=>'FAILED_RECORDED'];
    }

    /** Ops/reconcile: credit from Razorpay API when webhook and browser confirm did not run. */
    public function reconcileOrderFromProvider(string $orderId): array {
        self::enabled();
        $orderId=trim($orderId);
        if(!preg_match('/^order_[A-Za-z0-9]{8,70}$/D',$orderId))throw new HttpException(400,'Invalid order id');
        $local=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE provider_order_id=?',[$orderId]);
        if(!$local)throw new HttpException(404,'Order not in CBS');
        if((string)$local['status']==='PAID'&&(string)($local['ledger_reference']??'')!=='')
            return ['status'=>'POSTED','reference'=>$local['ledger_reference'],'duplicate'=>true];
        $list=$this->api->fetchOrderPayments($orderId);
        $items=is_array($list['items']??null)?$list['items']:[];
        foreach($items as $payment){
            if(!is_array($payment))continue;
            if(strtolower((string)($payment['status']??''))!=='captured')continue;
            $paymentId=trim((string)($payment['id']??''));$amountPaise=(int)($payment['amount']??0);
            if($paymentId===''||$amountPaise<100)continue;
            $res=$this->receiveVerifiedOrderPaid($orderId,$amountPaise,$paymentId,$payment);
            if($res!==null)return array_merge($res,['reconciled'=>true]);
        }
        throw new HttpException(409,'No captured payment found for this order at Razorpay');
    }
}
