<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException};

/** Mapping-owned collections: provider Payment Link -> one CBS account or loan. */
final class RazorpayPaymentLinkService {
    private RazorpayLinkApi $api;
    public function __construct(private Database $db,?RazorpayLinkApi $api=null) {$this->api=$api??new RazorpayLinkApi();}
    private static function enabled(): void {
        if(!RazorpaySettings::bool('RAZORPAY_PAYMENT_LINKS_ENABLED',false))throw new HttpException(503,'Razorpay Payment Links disabled');
    }
    private static function actor(array $user): void {
        if(!in_array(($user['role']??''),['SUPER_ADMIN','ADMIN','STAFF','CUSTOMER'],true))throw new HttpException(403,'Not authorised for Payment Links');
    }
    /** Customers may collect via Razorpay only into a Current account — never Savings or Loan repayment. */
    private static function customerCurrentOnly(array $user,string $kind): void {
        if(($user['role']??'')==='CUSTOMER' && $kind!=='CURRENT')throw new HttpException(403,'Razorpay Payment Links are available only for Current accounts');
    }
    private function target(string $kind,int $id,array $user): array {
        self::actor($user);self::customerCurrentOnly($user,$kind);
        if(!in_array($kind,['SAVINGS','CURRENT','LOAN'],true)||$id<1)throw new HttpException(400,'Select a Savings, Current or Loan target');
        if($kind==='LOAN') {
            $row=$this->db->fetchOne('SELECT l.*,c.name customer_name,c.mobile customer_mobile FROM loans l JOIN customers c ON c.id=l.customer_id WHERE l.id=?',[$id]);
            if(!$row || !in_array((string)$row['status'],['ACTIVE','OVERDUE'],true))throw new HttpException(409,'Active or overdue loan required');
            $ref=(string)$row['loan_account_no'];
        } else {
            $row=$this->db->fetchOne('SELECT a.*,c.name customer_name,c.mobile customer_mobile FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?',[$id]);
            $allowed=$kind==='CURRENT'?['CURRENT','CD']:['SAVINGS','SAVING'];
            if(!$row || strtoupper((string)$row['status'])!=='ACTIVE' || !in_array(strtoupper((string)$row['account_type']),$allowed,true))throw new HttpException(409,'Active account with matching type required');
            $ref=(string)$row['account_no'];
        }
        if(($user['role']??'')==='CUSTOMER') {
            if((int)$row['customer_id']!==(int)($user['customer_id']??0))throw new HttpException(403,'Not your account');
        } else {
            BranchPolicy::assertAccess($user,(int)$row['branch_id']);
        }
        return ['target_type'=>$kind,'target_id'=>$id,'customer_id'=>(int)$row['customer_id'],'branch_id'=>(int)$row['branch_id'],
            'name'=>(string)$row['customer_name'],'phone'=>RazorpayLinkPolicy::contact($row['customer_mobile']),
            'reference'=>$ref];
    }
    public function create(array $data,array $user,string $requestKey): array {
        self::enabled();self::actor($user);
        $requestKey=IdempotencyPolicy::requireKey($requestKey);
        $kind=strtoupper(trim((string)($data['target_type']??'')));
        $targetId=(int)($data['target_id']??0);
        $amount=RazorpayLinkPolicy::amountPaise($data['amount']??null);
        $max=Env::int('RAZORPAY_LINK_MAX_PAISE',100000000); // configurable, default INR 10 lakh per request
        if($amount>$max)throw new HttpException(400,'Amount exceeds configured collection limit');
        $target=$this->target($kind,$targetId,$user);
        $prior=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE request_key=?',[$requestKey]);
        if($prior) {
            if((int)$prior['customer_id']!==$target['customer_id']||(string)$prior['target_type']!==$kind||(int)$prior['target_id']!==$targetId||(int)$prior['amount_paise']!==$amount)
                throw new HttpException(409,'Request key already used for another amount/account');
            return $this->visible($prior);
        }
        $ref='JLKPL'.strtoupper(bin2hex(random_bytes(12)));
        try{$this->db->insert("INSERT INTO razorpay_payment_links (request_key,reference_id,customer_id,branch_id,target_type,target_id,amount_paise,mobile_last4,status,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,'CREATING',?,NOW(),NOW())",
            [$requestKey,$ref,$target['customer_id'],$target['branch_id'],$kind,$targetId,$amount,substr($target['phone'],-4),$user['id']??null]);}
        catch(\PDOException $e) { // concurrent retry of same idempotency key
            $existing=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE request_key=?',[$requestKey]);
            if(!$existing)throw $e;
            if((int)$existing['customer_id']!==$target['customer_id']||(string)$existing['target_type']!==$kind||(int)$existing['target_id']!==$targetId||(int)$existing['amount_paise']!==$amount)
                throw new HttpException(409,'Request key already used for another amount/account');
            return $this->visible($existing);
        }
        $purpose=['SAVINGS'=>'Savings Deposit','CURRENT'=>'Current Account Deposit','LOAN'=>'Loan Repayment'][$kind];
        if(($target['name']??'')!=='')$purpose.=' - '.$target['name']; // show the account holder's name on the payer's page
        try {
            $result=$this->api->create(RazorpayLinkPolicy::createPayload($amount,$ref,$target['phone'],$target['name'],$purpose));
            $providerId=trim((string)($result['id']??''));$url=(string)($result['short_url']??'');
            if(!preg_match('/^plink_[A-Za-z0-9]{8,70}$/D',$providerId)||!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https')
                throw new HttpException(502,'Provider did not return a valid Payment Link');
            if((string)($result['reference_id']??'')!==$ref || (int)($result['amount']??-1)!==$amount || strtoupper((string)($result['currency']??''))!=='INR')
                throw new HttpException(502,'Provider link identity or amount mismatch');
            $this->db->execute("UPDATE razorpay_payment_links SET provider_link_id=?,short_url=?,status='CREATED',updated_at=NOW() WHERE reference_id=? AND status='CREATING'",[$providerId,$url,$ref]);
            $row=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE reference_id=?',[$ref]);
            return $this->visible($row??[])+['sms_status'=>(string)($result['sms_status']??'not_reported')];
        } catch(\Throwable $e) {
            // API timeouts can be ambiguous; do not auto-generate a second link with same request key.
            $this->db->execute("UPDATE razorpay_payment_links SET status='RECONCILE_REQUIRED',error_code='PROVIDER_CREATE_UNCONFIRMED',updated_at=NOW() WHERE reference_id=? AND status='CREATING'",[$ref]);
            throw $e;
        }
    }
    private function visible(array $r): array {
        return ['id'=>(int)($r['id']??0),'reference_id'=>(string)($r['reference_id']??''),'target_type'=>(string)($r['target_type']??''),'target_id'=>(int)($r['target_id']??0),
            'customer_id'=>(int)($r['customer_id']??0),'amount'=>Util::rupees((int)($r['amount_paise']??0)),
            'short_url'=>$r['short_url']??null,'status'=>(string)($r['status']??''),'ledger_reference'=>$r['ledger_reference']??null,'suspense_reference'=>$r['suspense_reference']??null];
    }
    public function list(array $user,?int $customerId=null): array {
        self::actor($user);
        $where='1=1';$args=[];
        if(($user['role']??'')==='CUSTOMER'){$where.=' AND customer_id=?';$args[]=(int)$user['customer_id'];}
        elseif(($user['role']??'')==='SUPER_ADMIN') {if($customerId!==null){$where.=' AND customer_id=?';$args[]=$customerId;}}
        else {$where.=' AND branch_id=?';$args[]=(int)$user['branch_id'];if($customerId!==null){$where.=' AND customer_id=?';$args[]=$customerId;}}
        return array_map(fn($r)=>$this->visible($r),$this->db->fetchAll('SELECT * FROM razorpay_payment_links WHERE '.$where.' ORDER BY id DESC LIMIT 100',$args));
    }
    public function targets(string $kind,array $user): array {
        self::actor($user);
        $kind=strtoupper(trim($kind));
        if(!in_array($kind,['SAVINGS','CURRENT','LOAN'],true))throw new HttpException(400,'Invalid target type');
        self::customerCurrentOnly($user,$kind);
        $condition='';$args=[];
        if(($user['role']??'')==='CUSTOMER'){$condition=' AND t.customer_id=?';$args[]=(int)$user['customer_id'];}
        elseif(($user['role']??'')!=='SUPER_ADMIN'){$condition=' AND t.branch_id=?';$args[]=(int)$user['branch_id'];}
        if($kind==='LOAN')return $this->db->fetchAll("SELECT t.id,CONCAT(t.loan_account_no,' · ',c.name) label FROM loans t JOIN customers c ON c.id=t.customer_id WHERE t.status IN ('ACTIVE','OVERDUE')".$condition." ORDER BY t.id DESC LIMIT 2000",$args);
        $types=$kind==='CURRENT'?"'CURRENT','CD'":"'SAVING','SAVINGS'";
        $rows=$this->db->fetchAll("SELECT t.id,t.account_no,c.name customer_name FROM accounts t JOIN customers c ON c.id=t.customer_id WHERE t.status='ACTIVE' AND UPPER(t.account_type) IN ($types)".$condition." ORDER BY t.id DESC LIMIT 2000",$args);
        return $this->mapAccountTargetLabels($rows);
    }

    /** Dropdown labels: ZJMACS virtual account · customer name (not internal JMACC account_no). */
    private function mapAccountTargetLabels(array $rows): array {
        $out=[];
        foreach($rows as $r){
            $va=Util::virtualAccountDisplay((string)($r['account_no']??''));
            try{
                $zj=$this->db->fetchOne('SELECT va_number FROM zjmacs_virtual_accounts WHERE cbs_account_id=? LIMIT 1',[(string)($r['account_no']??'')]);
                if($zj)$va=Util::virtualAccountDisplay((string)$zj['va_number']);
            }catch(\Throwable){}
            $name=(string)($r['customer_name']??'');
            $vaShow=$va!==''?$va:'Allocation Pending';
            $out[]=['id'=>(int)$r['id'],'label'=>$vaShow.' · '.$name,'virtual_account_display'=>$va,'customer_name'=>$name];
        }
        return $out;
    }
    public function detail(int $id,array $user): array {
        self::actor($user);$row=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE id=?',[$id]);
        if(!$row)throw new HttpException(404,'Payment Link not found');
        if(($user['role']??'')==='CUSTOMER') {if((int)$row['customer_id']!==(int)$user['customer_id'])throw new HttpException(403,'Not your Payment Link');}
        else BranchPolicy::assertAccess($user,(int)$row['branch_id']);
        return $this->visible($row);
    }
    /** Owner-authorised reconcile: verify the caller owns the link, then pull status from Razorpay and post if paid. */
    public function reconcileOwned(int $id,array $user): array {
        $this->detail($id,$user); // authorises (customer ownership / branch access) or throws
        return $this->reconcileLink($id);
    }
    /** Server-only safety net when a signed webhook was delayed or missed. */
    public function reconcileLink(int $id): array {
        self::enabled();
        $r=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE id=?',[$id]);
        if(!$r||!in_array((string)$r['status'],['CREATED','POSTED','SUSPENSE'],true)||empty($r['provider_link_id']))
            throw new HttpException(409,'Link is not ready for reconciliation');
        $provider=$this->api->fetch((string)$r['provider_link_id']);
        if(!hash_equals((string)$r['provider_link_id'],(string)($provider['id']??'')) ||
           !hash_equals((string)$r['reference_id'],(string)($provider['reference_id']??'')) ||
           (int)$r['amount_paise']!==(int)($provider['amount']??-1) || strtoupper((string)($provider['currency']??''))!=='INR')
            throw new HttpException(422,'Provider reconciliation mismatch');
        if(strtolower((string)($provider['status']??''))!=='paid')return ['status'=>(string)$provider['status'],'reference_id'=>$r['reference_id'],'action'=>'NO_POST'];
        $event=RazorpayLinkPolicy::paidEvent(['event'=>'payment_link.paid','payload'=>['payment_link'=>['entity'=>$provider]]]);
        return $this->receiveVerifiedPaid($event);
    }
    /** Signature must be checked against the EXACT raw body BEFORE invoking this method. */
    public function receiveVerifiedPaid(array $event): array {
        self::enabled();
        $linkId=(string)$event['link_id'];
        $row=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE provider_link_id=?',[$linkId]);
        if(!$row){
            // Link created outside CBS: park once for review (idempotent on payment id), ack 200, never credit.
            $pid=(string)($event['payment_id']??'')?:$linkId;
            (new RazorpayVaExceptions($this->db))->record('UNKNOWN_LINK',$pid,$pid,null,(int)($event['amount_paise']??0),substr('Unknown payment link '.$linkId.' ref '.(string)($event['reference_id']??''),0,500));
            return ['status'=>'PARKED_UNKNOWN_LINK','link_id'=>$linkId];
        }
        if(!RazorpayLinkPolicy::sameLink($event,$row))throw new HttpException(422,'Payment Link reference / amount mismatch');
        try {
            $posted=$this->db->transaction(function()use($linkId,$event){
                $row=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE provider_link_id=? FOR UPDATE',[$linkId]);
                if(!$row||!RazorpayLinkPolicy::sameLink($event,$row))throw new HttpException(422,'Payment Link changed during processing');
                if(in_array((string)$row['status'],['POSTED','SUSPENSE'],true))return ['status'=>$row['status'],'reference'=>$row['ledger_reference']??$row['suspense_reference'],'duplicate'=>true];
                if($row['status']!=='CREATED')throw new HttpException(409,'Payment Link requires manual reconciliation');
                if(!empty($event['payment_id'])) {
                    $used=$this->db->fetchOne('SELECT id FROM razorpay_payment_links WHERE provider_payment_id=? AND id<>?',[$event['payment_id'],$row['id']]);
                    if($used)throw new HttpException(422,'Payment ID already mapped to a different link');
                }
                $amount=(int)$row['amount_paise'];$targetId=(int)$row['target_id'];$branchId=(int)$row['branch_id'];$kind=(string)$row['target_type'];
                if($kind==='LOAN') {
                    $l=$this->db->fetchOne('SELECT customer_id,branch_id FROM loans WHERE id=? FOR UPDATE',[$targetId]);
                    if(!$l||(int)$l['customer_id']!==(int)$row['customer_id']||(int)$l['branch_id']!==$branchId)throw new HttpException(409,'Loan link ownership changed');
                    $result=(new LoanService($this->db))->repayExternalPaymentLinkInTransaction($targetId,$amount,$linkId,$branchId);
                    $journalRef=(string)($result['reference']??'');
                } elseif(in_array($kind,['SAVINGS','CURRENT'],true)) {
                    $a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$targetId]);
                    $allowed=$kind==='SAVINGS'?['SAVING','SAVINGS']:['CURRENT','CD'];
                    if(!$a||(int)$a['customer_id']!==(int)$row['customer_id']||(int)$a['branch_id']!==$branchId||$a['status']!=='ACTIVE'||!in_array(strtoupper((string)$a['account_type']),$allowed,true))throw new HttpException(409,'Target account unavailable or mismatched');
                    CmsAccounting::assertIncoming($this->db,$a);
                    $ledger=new LedgerService($this->db);$ledger->ensureGl('GL1300','Bank Clearing','ASSET');
                    $journalRef=Util::ref('RZPL');$idem='RZPL:'.$linkId;
                    $prior=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=?',[$idem]);
                    if($prior)$journalRef=(string)$prior['reference'];
                    else {
                        $this->db->execute('UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?',[$amount,$targetId]);
                        $ledger->post('Verified Razorpay Payment Link collection',[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$amount,'account_id'=>$targetId]],$journalRef,$branchId,'RAZORPAY_LINK',$idem);
                        (new ReceiptService($this->db))->create((int)$row['customer_id'],'RAZORPAY_LINK_CREDIT',$amount,$journalRef,'RAZORPAY');
                    }
                } else throw new HttpException(409,'Unsupported Payment Link target');
                $this->db->execute("UPDATE razorpay_payment_links SET status='POSTED',provider_payment_id=?,ledger_reference=?,error_code=NULL,paid_at=NOW(),updated_at=NOW() WHERE id=?",
                    [$event['payment_id']!==''?$event['payment_id']:null,$journalRef,$row['id']]);
                return ['status'=>'POSTED','reference'=>$journalRef,'target_type'=>$kind,'target_id'=>$targetId];
            });
            if(($posted['status']??'')==='POSTED'&&empty($posted['duplicate'])&&!empty($event['payment_id'])){
                $row2=$this->db->fetchOne('SELECT amount_paise FROM razorpay_payment_links WHERE provider_link_id=?',[$linkId]);
                OnlinePlatformFee::afterVerifiedPayment($this->db,'RAZORPAY_LINK',(string)$event['payment_id'],(string)$posted['target_type'],(int)$posted['target_id'],(int)($row2['amount_paise']??0),$this->api);
            }
            // Shared-link payment statement for the account holder (outside the ledger transaction; best-effort).
            $pid=(string)($event['payment_id']??'');
            if(($posted['status']??'')==='POSTED'&&$pid!==''&&!SharedLinkPaymentStatement::hasSuccess($this->db,$pid)){
                $pay=is_array($event['payment']??null)?$event['payment']:null;
                if($pay===null){try{$pay=$this->api->fetchPayment($pid);}catch(\Throwable){$pay=['id'=>$pid,'amount'=>(int)$event['amount_paise']];}}
                $lrow=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE provider_link_id=?',[$linkId]);
                if($lrow)SharedLinkPaymentStatement::safeRecord($this->db,$pay,'SUCCESS',(string)($posted['reference']??''),SharedLinkPaymentStatement::linkContext($lrow));
            }
            return $posted;
        } catch(HttpException $e) {
            // Only a verified, fully paid event can enter suspense; invalid mapping never can.
            if(in_array($e->status,[400,403,409],true))return $this->placeSuspense($linkId,$event,'POSTING_BLOCKED');
            throw $e;
        } catch(\Throwable $e) {
            // Database/system faults must cause a webhook retry, not an unverified success.
            throw $e;
        }
    }
    private function placeSuspense(string $linkId,array $event,string $reason): array {
        return $this->db->transaction(function()use($linkId,$event,$reason){
            $r=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE provider_link_id=? FOR UPDATE',[$linkId]);
            if(!$r||!RazorpayLinkPolicy::sameLink($event,$r))throw new HttpException(422,'Suspense Payment Link mismatch');
            if(in_array((string)$r['status'],['POSTED','SUSPENSE'],true))return ['status'=>$r['status'],'duplicate'=>true];
            if($r['status']!=='CREATED')throw new HttpException(409,'Payment Link not eligible for suspense');
            $amount=(int)$r['amount_paise'];$ledger=new LedgerService($this->db);
            $ledger->ensureGl('GL1300','Bank Clearing','ASSET');$ledger->ensureGl('GL2200','Suspense / unidentified credits','LIABILITY');
            $idem='RZPL:SUSP:'.$linkId;$ref=Util::ref('RZPSUSP');
            $old=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=?',[$idem]);
            if($old)$ref=(string)$old['reference'];
            else {
                $ledger->post('Payment Link collection pending CBS allocation',[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL2200','side'=>'CR','amount_paise'=>$amount]],$ref,(int)$r['branch_id'],'RAZORPAY_SUSPENSE',$idem);
                $sref=Util::ref('SUSP');
                $this->db->insert("INSERT INTO suspense_items (suspense_ref,branch_id,external_reference,amount_paise,description,status,created_by,created_at) VALUES (?,?,?,?,?,'OPEN',NULL,NOW())",[$sref,$r['branch_id'],$linkId,$amount,'Razorpay link '.$r['reference_id'].' '.$reason]);
            }
            $this->db->execute("UPDATE razorpay_payment_links SET status='SUSPENSE',provider_payment_id=?,suspense_reference=?,error_code=?,paid_at=NOW(),updated_at=NOW() WHERE id=?",[$event['payment_id']!==''?$event['payment_id']:null,$ref,$reason,$r['id']]);
            return ['status'=>'SUSPENSE','reference'=>$ref,'reason'=>$reason];
        });
    }
}
