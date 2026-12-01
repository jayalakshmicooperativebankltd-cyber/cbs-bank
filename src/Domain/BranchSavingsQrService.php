<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException,Request};

/**
 * Additive branch-owned QR collections, SAVINGS ONLY.
 * A bank-issued branch VPA receives money; the CBS SAVINGS liability is posted
 * exactly once only after signed BANK confirmation and reliable member mapping.
 * SMS relay is an untrusted EARLY NOTIFICATION channel, never a posting rail.
 */
final class BranchSavingsQrService {
    public function __construct(private Database $db) {}
    private static function super(array $user): void {
        if(($user['role']??'')!=='SUPER_ADMIN')throw new HttpException(403,'Super Admin only');
    }
    private function ownSavings(int $accountId,array $user): array {
        if(($user['role']??'')!=='CUSTOMER')throw new HttpException(403,'Customer login required');
        $a=$this->db->fetchOne('SELECT a.*,b.name branch_name FROM accounts a JOIN branches b ON b.id=a.branch_id WHERE a.id=? AND a.customer_id=?',[$accountId,(int)($user['customer_id']??0)]);
        if(!$a||!BranchSavingsQrPolicy::savings((string)$a['account_type']))throw new HttpException(404,'Savings account not found');
        if(strtoupper((string)$a['status'])!=='ACTIVE')throw new HttpException(409,'Savings account not active');
        return $a;
    }
    public function branches(array $user): array {
        self::super($user);
        return $this->db->fetchAll('SELECT b.id branch_id,b.code,b.name,b.active,q.bank_code,q.bank_vpa,q.payee_name,q.evidence_ref,q.reference_echo_verified,q.reference_echo_evidence,q.sms_sender,q.status,q.updated_at FROM branches b LEFT JOIN branch_savings_qr q ON q.branch_id=b.id ORDER BY b.id');
    }
    private static function originalImage(?string $image,int $branchId): ?string {
        if($image===null||trim($image)==='')return null;
        if(!preg_match('~^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$~D',$image,$m))throw new HttpException(400,'Only PNG/JPEG base64 image upload supported');
        if(strlen($m[2])>620000)throw new HttpException(400,'QR image exceeds 450KB');
        $binary=base64_decode($m[2],true);
        if($binary===false||strlen($binary)>450000||strlen($binary)<100)throw new HttpException(400,'Invalid QR image');
        $info=@getimagesizefromstring($binary);
        if(!is_array($info)||!in_array($info['mime']??'',['image/png','image/jpeg'],true)||$info[0]<80||$info[1]<80||$info[0]>3000||$info[1]>3000)throw new HttpException(400,'Invalid QR image dimensions/type');
        $dir=dirname(__DIR__,2).'/storage/branch-savings-qr';
        if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new HttpException(500,'Cannot create private QR upload storage');
        $name='b'.$branchId.'-'.bin2hex(random_bytes(12)).($info['mime']==='image/png'?'.png':'.jpg');
        if(file_put_contents($dir.'/'.$name,$binary,LOCK_EX)===false)throw new HttpException(500,'QR upload failed');
        @chmod($dir.'/'.$name,0600);
        return 'storage/branch-savings-qr/'.$name;
    }
    public function saveBranch(int $branchId,array $x,array $user): array {
        self::super($user);
        $b=$this->db->fetchOne('SELECT * FROM branches WHERE id=?',[$branchId]);
        if(!$b||!(int)($b['active']??0))throw new HttpException(404,'Active branch required');
        $official=trim((string)($x['official_upi_payload']??''));
        $extracted=BranchSavingsQrPolicy::vpaFromOfficialPayload($official);
        $vpa=strtolower(trim((string)($x['bank_vpa']??'')));
        if(!hash_equals($extracted,$vpa))throw new HttpException(400,'UPI payload VPA must match bank-confirmed branch VPA');
        // Static bank QR must not include a FIXED amount/tr/signature that cannot be re-used per customer.
        BranchSavingsQrPolicy::customerPayload($official,'JLKS'.str_repeat('A',16));
        $parts=parse_url($official);parse_str((string)($parts['query']??''),$officialFields);
        $officialPayee=trim((string)($officialFields['pn']??''));
        if($officialPayee!==''&&strcasecmp($officialPayee,trim((string)($x['payee_name']??'')))!==0)throw new HttpException(400,'Payee name must equal bank QR pn field');
        $bank=strtoupper(trim((string)($x['bank_code']??'')));
        $name=trim((string)($x['payee_name']??''));
        $evidence=trim((string)($x['evidence_ref']??''));
        $echoEvidence=trim((string)($x['reference_echo_evidence']??''));
        $echo=!empty($x['reference_echo_verified']);
        $sender=strtoupper(trim((string)($x['sms_sender']??'')));
        $status=strtoupper(trim((string)($x['status']??'SUSPENDED')));
        if(!preg_match('/^[A-Z0-9_-]{2,48}$/D',$bank)||strlen($name)<3||strlen($name)>300||strlen($evidence)<6||strlen($evidence)>160)throw new HttpException(400,'Bank code, payee name, and evidence reference required');
        if($echo&&strlen($echoEvidence)<6)throw new HttpException(400,'Bank reference echo UAT evidence required');
        if($sender!==''&&!preg_match('/^[A-Z0-9-]{3,48}$/D',$sender))throw new HttpException(400,'Invalid SMS sender');
        if(!in_array($status,['ACTIVE','SUSPENDED'],true))throw new HttpException(400,'QR status invalid');
        $original=self::originalImage(isset($x['original_qr_image'])?(string)$x['original_qr_image']:null,$branchId);
        // IMPORTANT: screenshot is for bank evidence ONLY. The decoded payload is
        // separately entered and MUST be independently checked against the image in UAT.
        $this->db->execute('INSERT INTO branch_savings_qr(branch_id,bank_code,bank_vpa,payee_name,official_upi_payload,evidence_ref,sms_sender,qr_original_image_path,reference_echo_verified,reference_echo_evidence,status,updated_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE bank_code=VALUES(bank_code),bank_vpa=VALUES(bank_vpa),payee_name=VALUES(payee_name),official_upi_payload=VALUES(official_upi_payload),evidence_ref=VALUES(evidence_ref),sms_sender=VALUES(sms_sender),qr_original_image_path=COALESCE(VALUES(qr_original_image_path),qr_original_image_path),reference_echo_verified=VALUES(reference_echo_verified),reference_echo_evidence=VALUES(reference_echo_evidence),status=VALUES(status),updated_by=VALUES(updated_by),updated_at=NOW()',[$branchId,$bank,$vpa,$name,$official,$evidence,$sender,$original,$echo?1:0,$echoEvidence,$status,(int)$user['id']]);
        (new AuditService($this->db))->add((int)$user['id'],'BRANCH_SAVINGS_QR_CONFIG','BRANCH',$branchId,['bank_code'=>$bank,'vpa_hash'=>hash('sha256',$vpa),'evidence_ref'=>$evidence,'reference_echo_verified'=>$echo,'status'=>$status]);
        return ['branch_id'=>$branchId,'status'=>$status,'reference_echo_verified'=>$echo];
    }
    private function ensureToken(array $a): string {
        $accountId=(int)$a['id'];$old=$this->db->fetchOne('SELECT customer_reference,branch_id,customer_id FROM branch_savings_qr_accounts WHERE account_id=?',[$accountId]);
        if($old){if((int)$old['branch_id']!==(int)$a['branch_id']||(int)$old['customer_id']!==(int)$a['customer_id'])throw new HttpException(409,'Savings QR mapping requires administrator review');return (string)$old['customer_reference'];}
        $ref='JLKS'.strtoupper(bin2hex(random_bytes(8)));
        try{
            $this->db->insert('INSERT INTO branch_savings_qr_accounts(account_id,branch_id,customer_id,customer_reference) VALUES(?,?,?,?)',[$accountId,(int)$a['branch_id'],(int)$a['customer_id'],$ref]);
        }catch(\PDOException $e){
            $existing=$this->db->fetchOne('SELECT customer_reference,branch_id,customer_id FROM branch_savings_qr_accounts WHERE account_id=?',[$accountId]);
            if(!$existing||(int)$existing['branch_id']!==(int)$a['branch_id']||(int)$existing['customer_id']!==(int)$a['customer_id'])throw $e;
            $ref=(string)$existing['customer_reference'];
        }
        return $ref;
    }
    /** Active Razorpay-issued QR (one per Savings account). Its signed webhook is the ONLY posting rail. */
    private function razorpayProfile(int $accountId): ?array {
        $q=$this->db->fetchOne("SELECT * FROM qr_profiles WHERE target_type='SAVINGS' AND target_id=? AND bank_code='RAZORPAY' AND status='ACTIVE' AND provider_reference LIKE 'qr%'",[$accountId]);
        return $q?:null;
    }
    /**
     * Create (or return) this Savings account's own Razorpay UPI QR. Payments to it arrive via the
     * signed Razorpay webhook (qr_code.credited) which public/webhook/razorpay.php hands to
     * QrService::ingestVerified(); matching is by the Razorpay QR id stored here, so a payment can
     * never be redirected to another member. Super Admin for any account, customer for own account.
     */
    public function provisionRazorpayQr(int $accountId,array $user): array {
        if(($user['role']??'')==='CUSTOMER')$a=$this->ownSavings($accountId,$user);
        else{
            self::super($user);
            $a=$this->db->fetchOne('SELECT * FROM accounts WHERE id=?',[$accountId]);
            if(!$a||!BranchSavingsQrPolicy::savings((string)$a['account_type']))throw new HttpException(404,'Savings account not found');
            if(strtoupper((string)$a['status'])!=='ACTIVE')throw new HttpException(409,'Savings account not active');
        }
        if($this->razorpayProfile($accountId))return ['account_id'=>$accountId,'status'=>'ACTIVE','created'=>false];
        $c=$this->db->fetchOne('SELECT name FROM customers WHERE id=?',[(int)$a['customer_id']]);$cust=(string)($c['name']??'Member');
        $existing=$this->db->fetchOne("SELECT * FROM qr_profiles WHERE target_type='SAVINGS' AND target_id=?",[$accountId]);
        $qrRef=$existing?(string)$existing['qr_ref']:QrPolicy::qrRef((int)$a['branch_id'],'SAVINGS',$accountId);
        try{
            $res=(new RazorpayLinkApi())->createQrCode([
                'type'=>'upi_qr','name'=>mb_substr($cust,0,50),'usage'=>'multiple_use','fixed_amount'=>false,
                'description'=>'Jayalakshmi Society - Savings '.(string)$a['account_no'],
                'notes'=>['qr_ref'=>$qrRef,'cbs_account'=>(string)$a['account_no']],
            ]);
        }catch(HttpException $e){
            throw new HttpException(503,'Razorpay QR could not be created. Enable "QR Codes" on your Razorpay account (Dashboard > Products), then retry.');
        }
        $qrId=trim((string)($res['id']??''));$content=trim((string)($res['image_content']??''));$img=trim((string)($res['image_url']??''));
        if(!preg_match('/^qr_[A-Za-z0-9]{8,70}$/D',$qrId))throw new HttpException(502,'Provider did not return a valid QR');
        // Prefer the raw UPI string (so our branded poster can re-render it); fall back to Razorpay's hosted image URL.
        $payload=str_starts_with($content,'upi://pay?')?$content:$img;
        if($payload===''||(!str_starts_with($payload,'upi://pay?')&&parse_url($payload,PHP_URL_SCHEME)!=='https'))throw new HttpException(502,'Provider returned no usable QR');
        $display=substr($cust.' · Savings '.(string)$a['account_no'],0,160);
        if($existing){
            $this->db->execute("UPDATE qr_profiles SET bank_code='RAZORPAY',provider_reference=?,qr_payload=?,display_name=?,status='ACTIVE',allow_variable_amount=1,merchant_print_enabled=0,updated_at=NOW() WHERE id=?",[$qrId,$payload,$display,(int)$existing['id']]);
        }else{
            $this->db->insert("INSERT INTO qr_profiles(qr_ref,target_type,target_id,customer_id,branch_id,account_id,bank_code,provider_reference,qr_payload,display_name,status,allow_variable_amount,merchant_print_enabled,created_by,created_at,updated_at) VALUES(?,'SAVINGS',?,?,?,?,'RAZORPAY',?,?,?,'ACTIVE',1,0,?,NOW(),NOW())",[$qrRef,$accountId,(int)$a['customer_id'],(int)$a['branch_id'],$accountId,$qrId,$payload,$display,isset($user['id'])?(int)$user['id']:null]);
        }
        (new AuditService($this->db))->add(isset($user['id'])?(int)$user['id']:null,'SAVINGS_RAZORPAY_QR_CREATED','ACCOUNT',$accountId,['provider_reference'=>$qrId]);
        return ['account_id'=>$accountId,'status'=>'ACTIVE','created'=>true];
    }
    public function customerList(array $user): array {
        if(($user['role']??'')!=='CUSTOMER')throw new HttpException(403,'Customer only');
        $rows=$this->db->fetchAll("SELECT a.id,a.account_no,a.account_type,a.branch_id,a.customer_id,a.status,b.name branch_name,q.status qr_status,q.reference_echo_verified FROM accounts a JOIN branches b ON b.id=a.branch_id LEFT JOIN branch_savings_qr q ON q.branch_id=a.branch_id WHERE a.customer_id=? AND UPPER(a.account_type) IN ('SAVING','SAVINGS') ORDER BY a.id",[(int)$user['customer_id']]);
        $out=[];
        foreach($rows as $a){
            if(strtoupper((string)$a['status'])==='ACTIVE'&&$this->razorpayProfile((int)$a['id'])){
                $out[]=['account_id'=>(int)$a['id'],'account_no'=>$a['account_no'],'branch_id'=>(int)$a['branch_id'],'branch_name'=>$a['branch_name'],'status'=>'ACTIVE','source'=>'RAZORPAY','customer_reference'=>null,'auto_post_available'=>true];
                continue;
            }
            $active=strtoupper((string)$a['status'])==='ACTIVE' && strtoupper((string)($a['qr_status']??''))==='ACTIVE';
            $out[]=['account_id'=>(int)$a['id'],'account_no'=>$a['account_no'],'branch_id'=>(int)$a['branch_id'],'branch_name'=>$a['branch_name'],'status'=>$active?'ACTIVE':'NOT_AVAILABLE','source'=>'BRANCH_VPA','can_activate_razorpay'=>strtoupper((string)$a['status'])==='ACTIVE','customer_reference'=>$active?$this->ensureToken($a):null,'auto_post_available'=>$active&&(bool)$a['reference_echo_verified']];
        }
        return $out;
    }
    public function poster(int $accountId,array $user): string {
        $a=$this->ownSavings($accountId,$user);
        $rz=$this->razorpayProfile($accountId);
        if($rz&&str_starts_with((string)$rz['qr_payload'],'upi://pay?'))
            return BranchSavingsQrPoster::svg((string)$rz['qr_payload'],(string)$a['account_no'],(string)$a['branch_name'],dirname(__DIR__,2).'/branding/jayalakshmi-official-seal.png');
        $q=$this->db->fetchOne("SELECT * FROM branch_savings_qr WHERE branch_id=? AND status='ACTIVE'",[(int)$a['branch_id']]);
        if(!$q)throw new HttpException(409,'Branch bank QR not yet active');
        $token=$this->ensureToken($a);
        $payload=BranchSavingsQrPolicy::customerPayload((string)$q['official_upi_payload'],$token);
        return BranchSavingsQrPoster::svg($payload,(string)$a['account_no'],(string)$a['branch_name'],dirname(__DIR__,2).'/branding/jayalakshmi-official-seal.png');
    }
    public function relayDevices(array $user): array {
        self::super($user);
        return $this->db->fetchAll('SELECT d.device_code,d.branch_id,b.name branch_name,d.label,d.enabled,d.created_at FROM branch_savings_relay_devices d JOIN branches b ON b.id=d.branch_id ORDER BY d.created_at DESC LIMIT 300');
    }
    public function registerRelayDevice(array $x,array $user): array {
        self::super($user);
        $master=(string)Env::get('SAVINGS_QR_RELAY_HMAC_MASTER','');
        if(strlen($master)<32)throw new HttpException(503,'Configure SAVINGS_QR_RELAY_HMAC_MASTER (32+ random characters) in server ENV');
        $branch=(int)($x['branch_id']??0);$label=trim((string)($x['label']??''));
        if($label===''||strlen($label)>100||!$this->db->fetchOne("SELECT id FROM branches WHERE id=? AND active=1",[$branch]))throw new HttpException(400,'Active branch and device label required');
        $code=strtoupper(bin2hex(random_bytes(16)));
        $this->db->insert('INSERT INTO branch_savings_relay_devices(device_code,branch_id,label,created_by) VALUES(?,?,?,?)',[$code,$branch,$label,(int)$user['id']]);
        (new AuditService($this->db))->add((int)$user['id'],'QR_SMS_RELAY_REGISTER','BRANCH',$branch,['device_code'=>$code,'label'=>$label]);
        return ['device_code'=>$code,'api_secret'=>hash_hmac('sha256','JLK-QR-RELAY-'.$code,$master),'branch_id'=>$branch,'warning'=>'API secret is displayed ONCE. Save in the Android SMS relay app.'];
    }
    public function setRelayDevice(string $code,bool $enabled,array $user): array {
        self::super($user);
        if(!preg_match('/^[A-F0-9]{32}$/D',$code))throw new HttpException(400,'Invalid device code');
        $this->db->execute('UPDATE branch_savings_relay_devices SET enabled=? WHERE device_code=?',[$enabled?1:0,$code]);
        (new AuditService($this->db))->add((int)$user['id'],$enabled?'QR_RELAY_ENABLE':'QR_RELAY_DISABLE','RELAY_DEVICE',$code);
        return ['device_code'=>$code,'enabled'=>$enabled];
    }
    public function relaySms(Request $request): array {
        $raw=$request->raw();if(strlen($raw)>6000)throw new HttpException(413,'Relay payload too large');
        $body=$request->json();$code=strtoupper(trim((string)($body['device_code']??'')));
        $ts=trim((string)($request->header('x-jlk-timestamp')??''));
        $nonce=trim((string)($request->header('x-jlk-nonce')??''));
        $sig=strtolower(trim((string)($request->header('x-jlk-signature')??'')));
        if(!preg_match('/^[A-F0-9]{32}$/D',$code)||!preg_match('/^[0-9]{10}$/D',$ts)||abs(time()-(int)$ts)>300||!preg_match('/^[A-Za-z0-9_-]{16,80}$/D',$nonce)||!preg_match('/^[a-f0-9]{64}$/D',$sig))throw new HttpException(401,'Invalid relay authentication');
        $master=(string)Env::get('SAVINGS_QR_RELAY_HMAC_MASTER','');if(strlen($master)<32)throw new HttpException(503,'SMS relay not configured');
        $secret=hash_hmac('sha256','JLK-QR-RELAY-'.$code,$master);
        $expected=hash_hmac('sha256',$ts.'.'.$nonce.'.'.$raw,$secret);
        if(!hash_equals($expected,$sig))throw new HttpException(401,'SMS relay signature invalid');
        $device=$this->db->fetchOne("SELECT * FROM branch_savings_relay_devices WHERE device_code=? AND enabled=1",[$code]);
        if(!$device)throw new HttpException(403,'Unregistered/disabled SMS relay');
        try{$this->db->insert('INSERT INTO branch_savings_relay_nonces(device_code,nonce) VALUES(?,?)',[$code,$nonce]);}
        catch(\PDOException){throw new HttpException(409,'Replay SMS request');}
        $from=trim((string)($body['sender']??''));$msg=trim((string)($body['message']??''));
        if($msg===''||strlen($msg)>2000)throw new HttpException(400,'Invalid SMS text');
        $q=$this->db->fetchOne("SELECT sms_sender FROM branch_savings_qr WHERE branch_id=? AND status='ACTIVE'",[(int)$device['branch_id']]);
        if(!$q||!BranchSavingsQrPolicy::senderMatches($from,(string)$q['sms_sender']))throw new HttpException(403,'Sender not on bank SMS allowlist');
        $p=BranchSavingsQrPolicy::parseSms($msg);
        $account=null;$token=$p['customer_reference'];
        if($token!==null){
            $map=$this->db->fetchOne('SELECT account_id FROM branch_savings_qr_accounts WHERE customer_reference=? AND branch_id=?',[$token,(int)$device['branch_id']]);
            if($map)$account=(int)$map['account_id'];
        }
        $hash=hash('sha256',strtoupper($from).'|'.$msg);
        // A credit-looking bank SMS with recognizable UTR, amount and exact token
        // can notify its owner, but still CANNOT credit the CBS ledger.
        $creditLooking=(bool)preg_match('/\b(credited|credit|received|deposited)\b/i',$msg) && !(bool)preg_match('/\b(debited|debit)\b/i',$msg);
        if(!$creditLooking||$p['amount_paise']===null||$p['utr']===null)$account=null;
        $status=$account!==null?'PENDING_BANK':'UNMATCHED';
        try{
            $id=$this->db->insert('INSERT INTO branch_savings_relay_sms(device_code,branch_id,sms_hash,sender,amount_paise,utr,customer_reference,matched_account_id,status) VALUES(?,?,?,?,?,?,?,?,?)',[$code,(int)$device['branch_id'],$hash,$from,$p['amount_paise'],$p['utr'],$token,$account,$status]);
        }catch(\PDOException){return ['status'=>'DUPLICATE_RECEIVED','ledger_posted'=>false];}
        if($account!==null){
            $a=$this->db->fetchOne('SELECT customer_id FROM accounts WHERE id=?',[$account]);
            if($a){
                $this->db->insert("INSERT INTO notifications(customer_id,channel,message,status,created_at) VALUES(?,'APP',?,'UNREAD',NOW())",[(int)$a['customer_id'],'UPI payment SMS signal received. Bank confirmation is pending; Savings balance has NOT been credited.']);
                // DLT approval required before a provisional SMS can be sent to customer.
                if($p['amount_paise']!==null&&SmsGateway::templateId('QR_PENDING')!==''){
                    (new SmsAlertService($this->db))->forAccount($account,'QR_PENDING_SMS:'.$id,'QR_PENDING',['ref'=>(string)($p['utr']??$token),'amount_paise'=>$p['amount_paise']]);
                }
            }
        }
        return ['status'=>$status,'relay_event_id'=>$id,'ledger_posted'=>false,'customer_notification'=>$account!==null];
    }
    public function bankCredit(Request $request): array {
        $raw=$request->raw();if(strlen($raw)>100000)throw new HttpException(413,'Bank event too large');
        // No sandbox, SMS, UI, internal-provider-key or unauthenticated JSON bypass.
        if(!Env::bool('ENABLE_REAL_BANK_RAILS',false)||Env::bool('ENABLE_BANK_SANDBOX',false))throw new HttpException(503,'Real-bank adapter required');
        $adapter=BankAdapterRegistry::active();
        if(!$adapter->ready())throw new HttpException(503,'Bank adapter not ready');
        $signature=(string)($request->header('x-bank-signature')??'');
        if($signature===''||!$adapter->verifyWebhook($raw,$signature,$request->headers))throw new HttpException(401,'Unauthenticated bank payment event');
        $data=$request->json();
        return $this->applyVerifiedCredit(strtoupper($adapter->code()),$data,$raw);
    }
    /** ONLY call from an authenticated bank callback that cryptographically verifies payload. */
    private function applyVerifiedCredit(string $provider,array $data,string $raw): array {
        $event=trim((string)($data['bank_transaction_id']??$data['event_id']??''));
        $utr=strtoupper(trim((string)($data['utr']??$data['rrn']??'')));
        $token=strtoupper(trim((string)($data['customer_reference']??'')));
        $vpa=strtolower(trim((string)($data['payee_vpa']??'')));
        $bankStatus=strtoupper(trim((string)($data['status']??'')));
        if(!preg_match('/^[A-Za-z0-9:_-]{6,160}$/D',$event)||!preg_match('/^[A-Za-z0-9_-]{10,96}$/D',$utr)||!BranchSavingsQrPolicy::validVpa($vpa))throw new HttpException(400,'Bank event identity, UTR and exact receiving VPA required');
        $amount=BranchSavingsQrPolicy::amountPaise($data['amount']??'');
        $result=$this->db->transaction(function()use($provider,$event,$utr,$token,$vpa,$bankStatus,$amount,$raw){
            $old=$this->db->fetchOne('SELECT * FROM branch_savings_qr_events WHERE provider=? AND event_id=? FOR UPDATE',[$provider,$event]);
            if($old){
                if((string)$old['status']==='POSTED')return ['status'=>'POSTED','idempotent_replay'=>true,'reference'=>$old['ledger_reference']];
                if((string)$old['status']!=='PENDING_VERIFICATION')return ['status'=>$old['status'],'reason'=>$old['reason'],'idempotent_replay'=>true];
                if((string)$old['utr']!==$utr||(int)$old['amount_paise']!==$amount||strtolower((string)$old['bank_vpa'])!==$vpa)throw new HttpException(409,'Conflicting replay of bank event');
                $id=(int)$old['id'];
            } else {
                try{$id=$this->db->insert("INSERT INTO branch_savings_qr_events(provider,event_id,bank_vpa,utr,amount_paise,customer_reference,status,payload_hash) VALUES(?,?,?,?,?,?,'PENDING_VERIFICATION',?)",[$provider,$event,$vpa,$utr,$amount,$token,hash('sha256',$raw)]);}
                catch(\PDOException){throw new HttpException(409,'Duplicate UTR or concurrent bank event');}
            }
            if(!BranchSavingsQrPolicy::verifiedStatus($bankStatus))return ['status'=>'PENDING_VERIFICATION','event_id'=>$event,'ledger_posted'=>false];
            $branch=$this->db->fetchOne('SELECT * FROM branch_savings_qr WHERE bank_vpa=? AND bank_code=? AND status=\'ACTIVE\' FOR UPDATE',[$vpa,$provider]);
            // Shared VPA across branches is ambiguous. This must never auto-post.
            $duplicates=$this->db->fetchOne("SELECT COUNT(*) n FROM branch_savings_qr WHERE bank_vpa=? AND status='ACTIVE'",[$vpa]);
            $why='';$map=null;$account=null;
            if(!$branch || (int)($duplicates['n']??0)!==1)$why='BRANCH_BANK_VPA_AMBIGUOUS_OR_INACTIVE';
            elseif(!(int)$branch['reference_echo_verified'])$why='BANK_REFERENCE_ECHO_NOT_UAT_VERIFIED';
            elseif(!preg_match('/^JLKS[0-9A-F]{16}$/D',$token))$why='BANK_CUSTOMER_REFERENCE_MISSING';
            else {
                $map=$this->db->fetchOne('SELECT * FROM branch_savings_qr_accounts WHERE customer_reference=? FOR UPDATE',[$token]);
                if(!$map||(int)$map['branch_id']!==(int)$branch['branch_id'])$why='CUSTOMER_REFERENCE_MISMATCH';
                else {
                    $account=$this->db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[(int)$map['account_id']]);
                    if(!$account||(int)$account['branch_id']!==(int)$branch['branch_id']||(int)$account['customer_id']!==(int)$map['customer_id']||!BranchSavingsQrPolicy::savings((string)$account['account_type'])||strtoupper((string)$account['status'])!=='ACTIVE')$why='SAVINGS_ACCOUNT_INACTIVE_OR_MISMATCH';
                    else {try{CmsAccounting::assertIncoming($this->db,$account);}catch(HttpException){$why='ACCOUNT_HOLD_OR_ACCOUNTING_REVIEW';}}
                }
            }
            if($why!==''){
                $this->db->execute("UPDATE branch_savings_qr_events SET status='EXCEPTION',reason=?,branch_id=?,account_id=?,updated_at=NOW() WHERE id=?",[$why,$branch['branch_id']??null,$account['id']??null,$id]);
                $this->db->insert("INSERT INTO reconciliation_items(recon_ref,branch_id,source,source_reference,amount_paise,external_status,ledger_status,status,notes,created_at) VALUES(?,?,'BRANCH_SAVINGS_QR',? ,?,'BANK_VERIFIED','NOT_POSTED','EXCEPTION',?,NOW())",[Util::ref('RECON'),$branch['branch_id']??null,$utr,$amount,$why]);
                return ['status'=>'EXCEPTION','reason'=>$why,'ledger_posted'=>false,'event_id'=>$event];
            }
            $acctId=(int)$account['id'];$branchId=(int)$account['branch_id'];
            $dupKey='BSQR:'.$provider.':'.$utr;
            $existing=$this->db->fetchOne('SELECT reference FROM journal_entries WHERE idempotency_key=? FOR UPDATE',[$dupKey]);
            if($existing)throw new HttpException(409,'UTR already posted in ledger; manual review required');
            $this->db->execute('UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?',[$amount,$acctId]);
            $ledger=new LedgerService($this->db);
            $ledger->ensureGl('GL1300','Bank Clearing','ASSET');
            $reference=Util::ref('BSQR');
            $ledger->post('Signed branch bank UPI QR credit to Savings account',[
                ['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],
                ['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$amount,'account_id'=>$acctId],
            ],$reference,$branchId,'BRANCH_SAVINGS_QR',$dupKey);
            (new ReceiptService($this->db))->create((int)$account['customer_id'],'BANK_QR_SAVINGS_CREDIT',$amount,$reference,'BANK');
            $this->db->execute("UPDATE branch_savings_qr_events SET status='POSTED',reason='',branch_id=?,account_id=?,ledger_reference=?,customer_reference=?,updated_at=NOW() WHERE id=?",[$branchId,$acctId,$reference,$token,$id]);
            $this->db->execute("UPDATE branch_savings_relay_sms SET status='BANK_VERIFIED' WHERE branch_id=? AND utr=? AND amount_paise=? AND customer_reference=? AND status='PENDING_BANK'",[$branchId,$utr,$amount,$token]);
            (new AuditService($this->db))->add(null,'BRANCH_SAVINGS_QR_POSTED','ACCOUNT',$acctId,['bank_code'=>$provider,'event_id'=>$event,'utr'=>$utr,'reference'=>$reference,'amount_paise'=>$amount]);
            $this->db->insert("INSERT INTO reconciliation_items(recon_ref,branch_id,source,source_reference,amount_paise,external_status,ledger_status,status,notes,created_at) VALUES(?,?,'BRANCH_SAVINGS_QR',?,?,'BANK_VERIFIED','POSTED','POSTED',?,NOW())",[Util::ref('RECON'),$branchId,$utr,$amount,'SAVINGS_ACCOUNT_ID='.$acctId]);
            return ['status'=>'POSTED','reference'=>$reference,'account_id'=>$acctId,'amount_paise'=>$amount,'ledger_posted'=>true,'event_id'=>$event];
        });
        if(($result['status']??'')==='POSTED' && empty($result['idempotent_replay'])){
            try{(new CmsAccounting($this->db))->recover((int)$result['account_id']);}
            catch(\Throwable $e){
                error_log('BSQR_RECOVERY_REVIEW '.get_class($e));
                try{(new AuditService($this->db))->add(null,'BRANCH_SAVINGS_QR_RECOVERY_REVIEW','ACCOUNT',(int)$result['account_id'],['reference'=>$result['reference']]);}catch(\Throwable){}
            }
        }
        return $result;
    }
    public function events(array $user): array {
        self::super($user);
        return ['bank_events'=>$this->db->fetchAll("SELECT id,provider,event_id,branch_id,account_id,customer_reference,utr,amount_paise,status,reason,ledger_reference,created_at FROM branch_savings_qr_events ORDER BY id DESC LIMIT 100"),
            'sms_events'=>$this->db->fetchAll("SELECT id,branch_id,sender,amount_paise,utr,customer_reference,matched_account_id,status,created_at FROM branch_savings_relay_sms ORDER BY id DESC LIMIT 100")];
    }
}
