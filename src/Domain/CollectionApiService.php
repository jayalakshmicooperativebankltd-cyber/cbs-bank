<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException};

/**
 * Collection API: a current-account customer issues scoped CBS credentials (key_id + secret)
 * to external developer/merchant clients. Clients authenticate to /api/collect/* with those
 * credentials and create Razorpay payment links that settle into THIS customer's current
 * account. The Society's Razorpay secret never leaves the server. On a verified paid event
 * we POST a signed notification to the client's registered webhook_url.
 */
final class CollectionApiService {
    public function __construct(private Database $db) {}

    /** Beneficiary (current-account holder) name for a given account. */
    private function holderName(int $accountId): string {
        return (string)($this->db->fetchOne('SELECT c.name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?',[$accountId])['name']??'');
    }

    /** Resolve and authorise the customer's own ACTIVE current account. */
    private function ownCurrentAccount(int $customerId,int $accountId): array {
        $a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=?',[$accountId]);
        if(!$a||(int)$a['customer_id']!==$customerId)throw new HttpException(403,'Not your account');
        if(strtoupper((string)$a['status'])!=='ACTIVE'||!in_array(strtoupper((string)$a['account_type']),['CURRENT','CD'],true))
            throw new HttpException(409,'An active Current account is required for the Collection API');
        return $a;
    }

    /** Customer creates a client credential. The plaintext secret & webhook secret are returned ONCE. */
    public function issue(array $x,array $user): array {
        if(($user['role']??'')!=='CUSTOMER')throw new HttpException(403,'Customer only');
        $customerId=(int)($user['customer_id']??0);
        $accountId=(int)($x['account_id']??0);if($accountId<1)throw new HttpException(400,'account_id is required');
        $a=$this->ownCurrentAccount($customerId,$accountId);
        return $this->createClient($customerId,$a,$x);
    }

    /** Shared by customer self-service and Super Admin issuance. Secret is returned once and stored only as a hash. */
    private function createClient(int $customerId,array $a,array $x): array {
        $accountId=(int)$a['id'];
        $label=trim((string)($x['label']??''));if($label!==''&&mb_strlen($label)>120)throw new HttpException(400,'Label too long');
        $webhook=$this->normaliseWebhook($x['webhook_url']??null);
        $keyId='clk_'.bin2hex(random_bytes(9));
        $secret='cls_'.bin2hex(random_bytes(24));
        $webhookSecret=bin2hex(random_bytes(24));
        $hash=password_hash($secret,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_BCRYPT);
        $paySlug=bin2hex(random_bytes(12));
        $clientId=$this->db->insert('INSERT INTO collection_api_clients(customer_id,account_id,branch_id,key_id,secret_hash,webhook_url,webhook_secret,label,pay_slug,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,\'ACTIVE\',NOW(),NOW())',
            [$customerId,$accountId,(int)$a['branch_id'],$keyId,$hash,$webhook,$webhookSecret,$label!==''?$label:null,$paySlug]);
        return [
            'id'=>$clientId,
            'key_id'=>$keyId,
            'secret'=>$secret, // shown once — never stored in plaintext, never retrievable again
            'webhook_secret'=>$webhookSecret,
            'webhook_url'=>$webhook,
            'account_no'=>(string)$a['account_no'],
            'pay_slug'=>$paySlug,
            'dynamic_pay_url'=>(string)Env::get('PUBLIC_CORE_URL','').'/collect/?c='.$paySlug,
            'internal_webhook'=>['events_url'=>(string)Env::get('PUBLIC_CORE_URL','').'/api/collect/events','auth'=>'same X-Api-Key / X-Api-Secret headers','note'=>'Every payment event is also stored here (signed with the webhook secret). Poll with ?since_id=<last id>. Works even without an external webhook URL.'],
            'notice'=>'Store the secret now. It is shown only once and cannot be recovered.',
        ];
    }

    // ---------- Super Admin issuance (for a customer who holds an active Current account) ----------
    /** account id => current virtual account number (ZJMACS...) as every other screen shows it; '' when none is allocated. */
    private function virtualAccountMap(array $user): array {
        try{
            $map=[];
            foreach((new AccountService($this->db))->listAccounts($user) as $r)$map[(int)$r['id']]=(string)($r['virtual_account_display']??'');
            return $map;
        }catch(\Throwable){return [];}
    }
    private static function digits(string $accountNo): string {return preg_replace('/^(JMACCS|JMACC|ZJMACS)/i','',$accountNo)??$accountNo;}

    /** Super Admin (all branches) or branch Admin/Staff (own branch only). */
    private static function issuer(array $user): void {
        if(!in_array($user['role']??'',['SUPER_ADMIN','ADMIN','STAFF'],true))throw new HttpException(403,'Super Admin or branch staff required');
    }

    /** Customers that can receive a payment-link API key: they must have an ACTIVE Current account. */
    public function eligibleCustomers(array $user): array {
        self::issuer($user);
        $sql="SELECT c.id customer_id,c.name,c.cif,a.id account_id,a.account_no,a.branch_id FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.status='ACTIVE' AND UPPER(a.account_type) IN ('CURRENT','CD') AND NOT EXISTS(SELECT 1 FROM accounts x WHERE x.customer_id=c.id AND x.status='ACTIVE' AND UPPER(x.account_type) NOT IN ('CURRENT','CD'))";$args=[];
        if(($user['role']??'')!=='SUPER_ADMIN'){BranchPolicy::assertAccess($user,null);$sql.=' AND a.branch_id=?';$args[]=(int)$user['branch_id'];}
        $rows=$this->db->fetchAll($sql.' ORDER BY c.name,a.id LIMIT 2000',$args);
        $va=$this->virtualAccountMap($user);
        foreach($rows as &$r){$r['virtual_account']=$va[(int)$r['account_id']]??'';$r['account_digits']=self::digits((string)$r['account_no']);}unset($r);
        return $rows;
    }

    public function issueForCustomer(array $x,array $user): array {
        self::issuer($user);
        $customerId=(int)($x['customer_id']??0);$accountId=(int)($x['account_id']??0);
        if($customerId<1||$accountId<1)throw new HttpException(400,'customer_id and account_id are required');
        $a=$this->ownCurrentAccount($customerId,$accountId);
        BranchPolicy::assertAccess($user,(int)$a['branch_id']);
        if($this->db->fetchOne("SELECT 1 ok FROM accounts WHERE customer_id=? AND status='ACTIVE' AND UPPER(account_type) NOT IN ('CURRENT','CD') LIMIT 1",[$customerId]))
            throw new HttpException(409,'This customer also holds a non-Current account; API keys here are for Current-account-only customers');
        $r=$this->createClient($customerId,$a,$x);
        (new AuditService($this->db))->add((int)$user['id'],'ISSUE','COLLECTION_API_CLIENT',(int)$r['id'],['customer_id'=>$customerId,'account_id'=>$accountId,'key_id'=>$r['key_id']]); // never log the secret
        return $r;
    }

    public function adminList(array $user): array {
        self::issuer($user);
        $sql='SELECT c.id,c.key_id,c.label,c.status,c.webhook_url,c.last_used_at,c.created_at,cu.name customer_name,cu.cif,a.account_no FROM collection_api_clients c JOIN accounts a ON a.id=c.account_id JOIN customers cu ON cu.id=c.customer_id';$args=[];
        if(($user['role']??'')!=='SUPER_ADMIN'){BranchPolicy::assertAccess($user,null);$sql.=' WHERE c.branch_id=?';$args[]=(int)$user['branch_id'];}
        $rows=$this->db->fetchAll(str_replace('a.account_no FROM','a.account_no,a.id account_id FROM',$sql).' ORDER BY c.id DESC LIMIT 500',$args);
        $va=$this->virtualAccountMap($user);
        foreach($rows as &$r){$r['virtual_account']=$va[(int)$r['account_id']]??'';$r['account_digits']=self::digits((string)$r['account_no']);}unset($r);
        return $rows;
    }

    public function adminRevoke(int $id,array $user): array {
        self::issuer($user);
        $c=$this->db->fetchOne('SELECT id,status,branch_id FROM collection_api_clients WHERE id=?',[$id]);
        if(!$c)throw new HttpException(404,'API client not found');
        BranchPolicy::assertAccess($user,(int)$c['branch_id']);
        $this->db->execute("UPDATE collection_api_clients SET status='REVOKED',updated_at=NOW() WHERE id=?",[$id]);
        (new AuditService($this->db))->add((int)$user['id'],'REVOKE','COLLECTION_API_CLIENT',$id,['by'=>(string)$user['role']]);
        return ['id'=>$id,'status'=>'REVOKED'];
    }

    public function listClients(array $user): array {
        if(($user['role']??'')!=='CUSTOMER')throw new HttpException(403,'Customer only');
        $rows=$this->db->fetchAll('SELECT c.id,c.key_id,c.label,c.status,c.webhook_url,c.pay_slug,c.last_used_at,c.created_at,a.account_no FROM collection_api_clients c JOIN accounts a ON a.id=c.account_id WHERE c.customer_id=? ORDER BY c.id DESC LIMIT 200',[(int)$user['customer_id']]);
        return array_map(fn($r)=>[
            'id'=>(int)$r['id'],'key_id'=>$r['key_id'],'label'=>$r['label'],'status'=>$r['status'],
            'webhook_url'=>$r['webhook_url'],'account_no'=>$r['account_no'],'pay_slug'=>$r['pay_slug'],
            'last_used_at'=>$r['last_used_at'],'created_at'=>$r['created_at'],
        ],$rows);
    }

    public function setWebhook(int $id,array $x,array $user): array {
        $c=$this->ownClient($id,$user);
        $webhook=$this->normaliseWebhook($x['webhook_url']??null);
        $this->db->execute('UPDATE collection_api_clients SET webhook_url=?,updated_at=NOW() WHERE id=?',[$webhook,$c['id']]);
        return ['id'=>(int)$c['id'],'webhook_url'=>$webhook];
    }

    public function revoke(int $id,array $user): array {
        $c=$this->ownClient($id,$user);
        $this->db->execute("UPDATE collection_api_clients SET status='REVOKED',updated_at=NOW() WHERE id=?",[$c['id']]);
        return ['id'=>(int)$c['id'],'status'=>'REVOKED'];
    }

    private function ownClient(int $id,array $user): array {
        if(($user['role']??'')!=='CUSTOMER')throw new HttpException(403,'Customer only');
        $c=$this->db->fetchOne('SELECT * FROM collection_api_clients WHERE id=?',[$id]);
        if(!$c||(int)$c['customer_id']!==(int)$user['customer_id'])throw new HttpException(404,'API client not found');
        return $c;
    }

    private function normaliseWebhook(mixed $url): ?string {
        $u=trim((string)($url??''));if($u==='')return null;
        if(mb_strlen($u)>512||!filter_var($u,FILTER_VALIDATE_URL)||parse_url($u,PHP_URL_SCHEME)!=='https')
            throw new HttpException(400,'webhook_url must be a valid https URL');
        return $u;
    }

    /** Public: resolve a dynamic payment page by its pay_slug (no secret, no key). */
    public function paySlugInfo(string $slug): array {
        $c=$this->activeBySlug($slug);
        return [
            'customer_name'=>$this->holderName((int)$c['account_id']),
            'account_no'=>(string)($this->db->fetchOne('SELECT account_no FROM accounts WHERE id=?',[(int)$c['account_id']])['account_no']??''),
            'label'=>(string)($c['label']??''),
        ];
    }
    /** Public: payer enters an amount; create a Checkout order that settles into this client's current account. */
    public function createOrderBySlug(string $slug,array $x): array {
        $c=$this->activeBySlug($slug);
        // Optional client reference from the shared page; validated again inside createForClient. It never influences the amount.
        $in=['amount'=>$x['amount']??null];
        $ref=trim((string)($x['reference']??''));
        if($ref!=='')$in['reference']=$ref;
        return (new RazorpayCheckoutService($this->db))->createForClient($c,$in);
    }
    private function activeBySlug(string $slug): array {
        $slug=trim($slug);
        if(!preg_match('/^[a-f0-9]{16,40}$/D',$slug))throw new HttpException(404,'Payment page not found');
        $c=$this->db->fetchOne("SELECT * FROM collection_api_clients WHERE pay_slug=? AND status='ACTIVE'",[$slug]);
        if(!$c)throw new HttpException(404,'Payment page not found or disabled');
        return $c;
    }

    /** Authenticate an external client by key_id + secret (used by /api/collect/*). */
    public function authenticate(string $keyId,string $secret): array {
        $keyId=trim($keyId);$secret=trim($secret);
        if($keyId===''||$secret==='')throw new HttpException(401,'API key and secret are required');
        $c=$this->db->fetchOne('SELECT * FROM collection_api_clients WHERE key_id=?',[$keyId]);
        if(!$c||$c['status']!=='ACTIVE'||!password_verify($secret,(string)$c['secret_hash']))throw new HttpException(401,'Invalid API credentials');
        $this->db->execute('UPDATE collection_api_clients SET last_used_at=NOW() WHERE id=?',[(int)$c['id']]);
        return $c;
    }

    /** Client creates a payment link that settles into the bound current account. */
    /** Client-facing reference: strips the internal "c<clientId>-" namespace added to order receipts. */
    private static function clientRef(string $receipt,int $clientId,?string $stored=null): string {
        if($stored!==null&&$stored!=='')return $stored;
        $p='c'.$clientId.'-';
        return str_starts_with($receipt,$p)?substr($receipt,strlen($p)):$receipt;
    }

    /**
     * Default: a Razorpay Checkout order, so the payer sees the full payment window (UPI QR, cards, netbanking) with no
     * contact step. Send {"type":"hosted"} to get the old Razorpay hosted Payment Link instead.
     */
    public function createLink(array $client,array $x): array {
        if(strtolower(trim((string)($x['type']??'')))!=='hosted')return $this->createCheckoutLink($client,$x);
        return $this->createHostedLink($client,$x);
    }

    private function createCheckoutLink(array $client,array $x): array {
        $reference=trim((string)($x['reference']??''));
        if($reference!==''&&!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$reference))throw new HttpException(400,'reference may contain only letters, digits, _ or - (max 64)');
        $p=(new RazorpayCheckoutService($this->db))->createForClient($client,['amount'=>$x['amount']??null,'reference'=>$reference]);
        $o=$this->db->fetchOne('SELECT receipt,status,ledger_reference,amount_paise FROM razorpay_orders WHERE provider_order_id=?',[(string)$p['order_id']]);
        return [
            'reference_id'=>self::clientRef((string)($o['receipt']??''),(int)$client['id']),
            'customer_name'=>$this->holderName((int)$client['account_id']),
            'amount'=>Util::rupees((int)($o['amount_paise']??0)),
            'status'=>(string)($o['status']??'')==='PAID'?'POSTED':'CREATED',
            'pay_url'=>(string)$p['pay_url'],
            'order_id'=>(string)$p['order_id'],
            'checkout'=>'razorpay_checkout',
            'ledger_reference'=>$o['ledger_reference']??null,
        ];
    }

    private function createHostedLink(array $client,array $x): array {
        $amount=$x['amount']??null;
        $reference=trim((string)($x['reference']??''));
        if($reference!==''&&!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$reference))throw new HttpException(400,'reference may contain only letters, digits, _ or - (max 64)');
        $requestKey=$reference!==''?('CAPI:'.(int)$client['id'].':'.$reference):('CAPI:'.(int)$client['id'].':'.bin2hex(random_bytes(12)));
        $pseudoUser=['role'=>'CUSTOMER','id'=>null,'customer_id'=>(int)$client['customer_id'],'branch_id'=>(int)$client['branch_id']];
        $data=['target_type'=>'CURRENT','target_id'=>(int)$client['account_id'],'amount'=>$amount];
        $link=(new RazorpayPaymentLinkService($this->db))->create($data,$pseudoUser,$requestKey);
        if(!empty($link['reference_id']))
            $this->db->execute('UPDATE razorpay_payment_links SET api_client_id=? WHERE reference_id=? AND (api_client_id IS NULL OR api_client_id=?)',[(int)$client['id'],$link['reference_id'],(int)$client['id']]);
        return [
            'reference_id'=>$link['reference_id']??null,
            'customer_name'=>$this->holderName((int)$client['account_id']),
            'amount'=>$link['amount']??null,
            'status'=>$link['status']??null,
            'pay_url'=>$link['short_url']??null,
            'ledger_reference'=>$link['ledger_reference']??null,
        ];
    }

    /** Return the client's permanent reusable Razorpay QR, creating it on first request. */
    public function ensureReusableQr(array $client): array {
        $existing=$this->db->fetchOne("SELECT * FROM qr_profiles WHERE api_client_id=? AND bank_code='RAZORPAY' AND status='ACTIVE' ORDER BY id DESC LIMIT 1",[(int)$client['id']]);
        if($existing)return $this->qrPublic($existing);
        $a=$this->db->fetchOne('SELECT a.*,c.name customer_name FROM accounts a JOIN customers c ON c.id=a.customer_id WHERE a.id=?',[(int)$client['account_id']]);
        if(!$a||strtoupper((string)$a['status'])!=='ACTIVE'||!in_array(strtoupper((string)$a['account_type']),['CURRENT','CD'],true))throw new HttpException(409,'Active Current account required');
        $qrRef=QrPolicy::qrRef((int)$a['branch_id'],'CURRENT',(int)$a['id']).'-'.strtoupper(substr(bin2hex(random_bytes(4)),0,6));
        $display=substr(((string)$a['customer_name']).' · Current '.(string)$a['account_no'],0,160);
        try{
            $res=(new RazorpayLinkApi())->createQrCode([
                'type'=>'upi_qr','name'=>mb_substr((string)$a['customer_name'],0,50),'usage'=>'multiple_use','fixed_amount'=>false,
                'description'=>'Jayalakshmi Society - Current '.(Util::virtualAccountDisplay((string)$a['account_no'])?:(string)$a['account_no']),
                'notes'=>['qr_ref'=>$qrRef,'customer_name'=>mb_substr((string)$a['customer_name'],0,100),'cbs_account'=>(Util::virtualAccountDisplay((string)$a['account_no'])?:(string)$a['account_no'])],
            ]);
        }catch(HttpException $e){
            // Most common cause: the QR Codes product is not activated on the Razorpay account.
            throw new HttpException(503,'Reusable QR could not be created. Enable the "QR Codes" product on your Razorpay account (Dashboard → Products → QR Codes), then try again. Payment links keep working meanwhile.');
        }
        $qrId=trim((string)($res['id']??''));$img=(string)($res['image_url']??'');
        if(!preg_match('/^qr_[A-Za-z0-9]{8,70}$/D',$qrId)||!filter_var($img,FILTER_VALIDATE_URL)||parse_url($img,PHP_URL_SCHEME)!=='https')
            throw new HttpException(502,'Provider did not return a valid reusable QR');
        $this->db->insert('INSERT INTO qr_profiles(qr_ref,target_type,target_id,customer_id,branch_id,account_id,bank_code,provider_reference,qr_payload,display_name,status,api_client_id,allow_variable_amount,merchant_print_enabled,created_at,updated_at) VALUES(?,?,?,?,?,?,\'RAZORPAY\',?,?,?,\'ACTIVE\',?,1,1,NOW(),NOW())',
            [$qrRef,'CURRENT',(int)$a['id'],(int)$a['customer_id'],(int)$a['branch_id'],(int)$a['id'],$qrId,$img,$display,(int)$client['id']]);
        $row=$this->db->fetchOne('SELECT * FROM qr_profiles WHERE provider_reference=? AND api_client_id=?',[$qrId,(int)$client['id']]);
        return $this->qrPublic($row??[]);
    }

    /** Close the current reusable QR and issue a fresh one (old QR stops accepting payments). */
    public function regenerateQr(array $client): array {
        $existing=$this->db->fetchOne("SELECT * FROM qr_profiles WHERE api_client_id=? AND bank_code='RAZORPAY' AND status='ACTIVE' ORDER BY id DESC LIMIT 1",[(int)$client['id']]);
        if($existing){
            try{(new RazorpayLinkApi())->closeQrCode((string)$existing['provider_reference']);}catch(\Throwable){/* close is best-effort; we still retire our row */}
            $this->db->execute("UPDATE qr_profiles SET status='CLOSED',updated_at=NOW() WHERE id=?",[(int)$existing['id']]);
        }
        return $this->ensureReusableQr($client);
    }

    private function qrPublic(array $q): array {
        return [
            'qr_ref'=>(string)($q['qr_ref']??''),
            'provider_qr_id'=>(string)($q['provider_reference']??''),
            'image_url'=>(string)($q['qr_payload']??''),
            'display_name'=>(string)($q['display_name']??''),
            'customer_name'=>$this->holderName((int)($q['account_id']??0)),
            'status'=>(string)($q['status']??''),
            'account_no'=>(string)($this->db->fetchOne('SELECT account_no FROM accounts WHERE id=?',[(int)($q['account_id']??0)])['account_no']??''),
            'usage'=>'multiple_use',
        ];
    }

    /** Customer-owned wrappers (operate on a client the customer owns). */
    public function createQrForClient(int $clientId,array $user): array {return $this->ensureReusableQr($this->ownClient($clientId,$user));}
    public function regenerateQrForClient(int $clientId,array $user): array {return $this->regenerateQr($this->ownClient($clientId,$user));}
    /** Create a Razorpay Checkout order (native modal) for a client the customer owns. */
    public function checkoutForClient(int $clientId,array $x,array $user): array {return (new RazorpayCheckoutService($this->db))->createForClient($this->ownClient($clientId,$user),$x);}

    /** Best-effort signed notification to the client's webhook after a verified Checkout order credit. */
    public function notifyForOrder(array $o,int $amountPaise,string $reference): void {
        if(empty($o['api_client_id']))return;
        $c=$this->db->fetchOne("SELECT * FROM collection_api_clients WHERE id=? AND status='ACTIVE'",[(int)$o['api_client_id']]);
        if(!$c)return;
        $clientRef=(string)($o['client_reference']??'');
        $body=json_encode(array_filter([
            'event'=>'collection.paid',
            'key_id'=>$c['key_id'],
            'customer_name'=>$this->holderName((int)($o['account_id']??0)),
            'reference_id'=>self::clientRef((string)($o['receipt']??''),(int)$c['id'],(string)($o['client_reference']??'')),
            'order_id'=>(string)($o['provider_order_id']??''),
            'amount'=>Util::rupees($amountPaise),
            'amount_paise'=>$amountPaise,
            'status'=>'POSTED',
            'ledger_reference'=>$reference,
            'account_no'=>(string)($this->db->fetchOne('SELECT account_no FROM accounts WHERE id=?',[(int)($o['account_id']??0)])['account_no']??''),
            'reference'=>$clientRef!==''?$clientRef:null, // added only when the payer's page carried a reference
            'paid_at'=>Util::now(),
        ],fn($v)=>$v!==null),JSON_UNESCAPED_SLASHES);
        $sig=hash_hmac('sha256',(string)$body,(string)$c['webhook_secret']);
        $this->dispatch($c,(string)$body,$sig);
    }

    /** Best-effort signed notification to the client's webhook after a verified QR credit. */
    public function notifyForQrCredit(array $profile,int $amountPaise,string $reference): void {
        if(empty($profile['api_client_id']))return;
        $c=$this->db->fetchOne("SELECT * FROM collection_api_clients WHERE id=? AND status='ACTIVE'",[(int)$profile['api_client_id']]);
        if(!$c)return;
        $body=json_encode([
            'event'=>'collection.qr.paid',
            'key_id'=>$c['key_id'],
            'customer_name'=>$this->holderName((int)($profile['account_id']??0)),
            'qr_ref'=>(string)($profile['qr_ref']??''),
            'provider_qr_id'=>(string)($profile['provider_reference']??''),
            'amount'=>Util::rupees($amountPaise),
            'amount_paise'=>$amountPaise,
            'status'=>'POSTED',
            'ledger_reference'=>$reference,
            'account_no'=>(string)($this->db->fetchOne('SELECT account_no FROM accounts WHERE id=?',[(int)($profile['account_id']??0)])['account_no']??''),
            'paid_at'=>Util::now(),
        ],JSON_UNESCAPED_SLASHES);
        $sig=hash_hmac('sha256',(string)$body,(string)$c['webhook_secret']);
        $this->dispatch($c,(string)$body,$sig);
    }

    /** Read status of a link the client created. */
    public function linkStatus(array $client,string $reference): array {
        $row=$this->db->fetchOne('SELECT id,reference_id,amount_paise,status,short_url,ledger_reference,target_id,provider_link_id FROM razorpay_payment_links WHERE reference_id=? AND api_client_id=?',[$reference,(int)$client['id']]);
        if(!$row){
            // Checkout-based payments (default): find the order by the client's reference or the generated one.
            $o=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE api_client_id=? AND (receipt=? OR receipt=?) ORDER BY id DESC LIMIT 1',[(int)$client['id'],RazorpayCheckoutService::receiptFor((int)$client['id'],$reference),$reference]);
            if(!$o)throw new HttpException(404,'Payment link not found for this client');
            if((string)$o['status']==='CREATED'){
                try{(new RazorpayCheckoutService($this->db))->reconcileOrderFromProvider((string)$o['provider_order_id']);$o=$this->db->fetchOne('SELECT * FROM razorpay_orders WHERE id=?',[(int)$o['id']]);}
                catch(\Throwable $e){/* not paid yet or provider unreachable: return last known status */}
            }
            return ['reference_id'=>self::clientRef((string)$o['receipt'],(int)$client['id']),'customer_name'=>$this->holderName((int)$o['account_id']),'amount'=>Util::rupees((int)$o['amount_paise']),'status'=>(string)$o['status']==='PAID'?'POSTED':(string)$o['status'],'pay_url'=>(string)Env::get('PUBLIC_CORE_URL','').'/pay/?o='.$o['provider_order_id'],'ledger_reference'=>$o['ledger_reference']];
        }
        // Pull-and-post: if still unpaid, ask Razorpay and post the credit if it was paid (no inbound webhook needed).
        if((string)$row['status']==='CREATED'&&!empty($row['provider_link_id'])){
            try{(new RazorpayPaymentLinkService($this->db))->reconcileLink((int)$row['id']);
                $row=$this->db->fetchOne('SELECT id,reference_id,amount_paise,status,short_url,ledger_reference,target_id FROM razorpay_payment_links WHERE id=?',[(int)$row['id']]);
            }catch(\Throwable $e){/* best-effort; return last known status */}
        }
        return ['reference_id'=>$row['reference_id'],'customer_name'=>$this->holderName((int)$row['target_id']),'amount'=>Util::rupees((int)$row['amount_paise']),'status'=>$row['status'],'pay_url'=>$row['short_url'],'ledger_reference'=>$row['ledger_reference']];
    }

    /** Best-effort signed notification to the client's webhook after a verified paid event. */
    public function notifyForReference(string $referenceId,array $result): void {
        $row=$this->db->fetchOne('SELECT * FROM razorpay_payment_links WHERE reference_id=?',[$referenceId]);
        if(!$row||empty($row['api_client_id']))return;
        $c=$this->db->fetchOne("SELECT * FROM collection_api_clients WHERE id=? AND status='ACTIVE'",[(int)$row['api_client_id']]);
        if(!$c)return;
        $body=json_encode([
            'event'=>'collection.paid',
            'key_id'=>$c['key_id'],
            'customer_name'=>$this->holderName((int)($row['target_id']??0)),
            'reference_id'=>$row['reference_id'],
            'amount'=>Util::rupees((int)$row['amount_paise']),
            'amount_paise'=>(int)$row['amount_paise'],
            'status'=>'POSTED',
            'ledger_reference'=>$result['reference']??$row['ledger_reference']??null,
            'account_no'=>(string)($this->db->fetchOne('SELECT account_no FROM accounts WHERE id=?',[(int)$row['target_id']])['account_no']??''),
            'paid_at'=>Util::now(),
        ],JSON_UNESCAPED_SLASHES);
        $sig=hash_hmac('sha256',(string)$body,(string)$c['webhook_secret']);
        $this->dispatch($c,(string)$body,$sig);
        $this->db->execute('UPDATE razorpay_payment_links SET client_notified_at=NOW() WHERE id=?',[(int)$row['id']]);
    }

    /** Every signed client event is also kept in CBS's internal webhook inbox, so a client without a server can poll it. */
    private function dispatch(array $c,string $body,string $sig): void {
        $p=json_decode($body,true);$p=is_array($p)?$p:[];
        try{
            $key=hash('sha256',(string)($p['event']??'').'|'.(string)($p['reference_id']??$p['qr_ref']??$p['order_id']??'').'|'.(string)($p['ledger_reference']??''));
            $this->db->execute('INSERT IGNORE INTO collection_webhook_events(client_id,dedupe_key,event,reference_id,amount_paise,payload,signature,external_status,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())',
                [(int)$c['id'],$key,(string)($p['event']??''),(string)($p['reference_id']??$p['qr_ref']??$p['order_id']??''),(int)($p['amount_paise']??0),$body,$sig,empty($c['webhook_url'])?'INTERNAL_ONLY':'SENT']);
        }catch(\Throwable $e){error_log('COLLECTION_INTERNAL_WEBHOOK: '.get_class($e));} // never blocks ledger posting
        if(!empty($c['webhook_url']))$this->post((string)$c['webhook_url'],$body,$sig);
    }

    /** Client polls its internal webhook inbox: events with id > since_id, oldest first. */
    public function listEvents(array $client,int $sinceId,int $limit): array {
        $limit=max(1,min(200,$limit));
        $rows=$this->db->fetchAll('SELECT id,event,reference_id,amount_paise,payload,signature,created_at FROM collection_webhook_events WHERE client_id=? AND id>? ORDER BY id LIMIT '.$limit,[(int)$client['id'],max(0,$sinceId)]);
        return array_map(fn($r)=>['id'=>(int)$r['id'],'event'=>$r['event'],'reference_id'=>$r['reference_id'],'amount_paise'=>(int)$r['amount_paise'],'payload'=>json_decode((string)$r['payload'],true),'signature'=>$r['signature'],'created_at'=>$r['created_at']],$rows);
    }

    private function post(string $url,string $body,string $sig): void {
        try{
            if(!function_exists('curl_init'))return;
            $ch=curl_init($url);
            curl_setopt_array($ch,[
                CURLOPT_POST=>true,
                CURLOPT_POSTFIELDS=>$body,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-CBS-Signature: '.$sig,'User-Agent: JayalakshmiCBS-Collection/1.0'],
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_TIMEOUT=>5,
                CURLOPT_CONNECTTIMEOUT=>4,
                CURLOPT_SSL_VERIFYPEER=>true,
            ]);
            curl_exec($ch);curl_close($ch);
        }catch(\Throwable){/* best-effort: webhook delivery never blocks ledger posting */}
    }
}
