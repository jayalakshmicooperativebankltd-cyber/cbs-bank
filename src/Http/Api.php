<?php
declare(strict_types=1);
namespace Jayalakshmi\Http;
use Jayalakshmi\Core\{AuthService,Database,Env,HttpException,RawResponse,Request,Router};
use Jayalakshmi\Domain\{RazorpayPaymentLinkService,RazorpayWebhookConfig,AccountService,AdminService,AuditEodService,CmsService,CollectionService,LoanService,PaymentService,Service452,TransferService,Util,CompatibilityService,ExtendedCoreService,CustomerPortalService,EmployeeRoleService,PermissionPolicy,CustomerAccountAdminService,BankCreditService,QrService};
final class Api {
    private AuthService $auth; private AccountService $accounts; private AdminService $admin; private LoanService $loans; private CollectionService $collection; private TransferService $transfers; private PaymentService $payments; private AuditEodService $auditEod; private CmsService $cms; private Service452 $svc452; private CompatibilityService $compat; private ExtendedCoreService $extended; private CustomerPortalService $customerPortal; private EmployeeRoleService $employees; private CustomerAccountAdminService $cam; private BankCreditService $bankCredits; private \Jayalakshmi\Domain\CmsAccounting $accounting; private \Jayalakshmi\Domain\ProductSubaccounts $productSubaccounts; private \Jayalakshmi\Domain\IndusIndIecService $iec; private QrService $qr;
    public function __construct(private Database $db,private string $root){$this->auth=new AuthService($db);$this->accounts=new AccountService($db);$this->admin=new AdminService($db);$this->loans=new LoanService($db);$this->collection=new CollectionService($db);$this->transfers=new TransferService($db);$this->payments=new PaymentService($db);$this->auditEod=new AuditEodService($db);$this->cms=new CmsService($db);$this->svc452=new Service452($db,$root.'/config');$this->compat=new CompatibilityService($db,$root.'/config/api_route_inventory_v5.json');$this->extended=new ExtendedCoreService($db);$this->customerPortal=new CustomerPortalService($db);$this->employees=new EmployeeRoleService($db);$this->cam=new CustomerAccountAdminService($db);$this->ensureSchemas();$this->bankCredits=new BankCreditService($db);$this->iec=new \Jayalakshmi\Domain\IndusIndIecService($db);$this->accounting=new \Jayalakshmi\Domain\CmsAccounting($db);$this->productSubaccounts=new \Jayalakshmi\Domain\ProductSubaccounts($db);$this->qr=new QrService($db);}
    // Schema self-heal runs on construct. Several API calls can arrive at once (e.g. the Super Admin
    // dashboard loads 4 in parallel), and the INSERT ... SELECT / UPDATE backfills inside these
    // routines take overlapping InnoDB row locks and deadlock under concurrency (MySQL 1213, which
    // surfaced as "Internal server error"). Serialize the self-heal with a MySQL advisory lock so
    // only one request runs it at a time; if another request already holds it, the schema is being
    // applied and this request can safely skip it.
    // changes11: the self-heal is idempotent, so once it has completed for this exact code version it is
    // skipped (a flag in storage/cache keyed on the files' mtimes). Any code update changes the key and re-runs it.
    private function schemaFlagKey(): string {
        $src=dirname(__DIR__);$m='';
        foreach(['/Http/Api.php','/Domain/EmployeeRoleService.php','/Domain/CustomerAccountAdminService.php'] as $p)$m.=(string)@filemtime($src.$p).'|';
        $m.=(string)@filemtime(dirname(__DIR__,2).'/database/zjmacs_va_v1.sql');
        return dirname(__DIR__,2).'/storage/cache/schema_ok_'.substr(hash('sha256',$m.\Jayalakshmi\Core\Env::get('DB_NAME','')),0,16).'.flag';
    }
    private function ensureSchemas(): void {
        $flag=$this->schemaFlagKey();
        if(is_file($flag))return;
        if($this->ensureSchemasNow())@file_put_contents($flag,date('c'));
    }
    private function ensureSchemasNow(): bool {
        $lock=$this->db->fetchOne("SELECT GET_LOCK('cbs_ensure_schema',5) g");
        if((int)($lock['g']??0)!==1) return false;
        try{$this->employees->ensureSchema();$this->cam->ensureSchema();$this->ensureZjmacsSchema();}
        finally{$this->db->fetchOne("SELECT RELEASE_LOCK('cbs_ensure_schema')");}
        return true;
    }
    /** Additive self-heal for the ZJMACS VA add-on tables (idempotent CREATE TABLE IF NOT EXISTS). */
    private function ensureZjmacsSchema(): void {
        $has=$this->db->fetchOne("SELECT 1 ok FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='zjmacs_virtual_accounts'");
        if($has)return;
        $file=dirname(__DIR__,2).'/database/zjmacs_va_v1.sql';
        if(!is_file($file))return;
        $sql=(string)file_get_contents($file);
        foreach(array_filter(array_map('trim',preg_split('/;\s*(?:\r?\n|$)/',$sql))) as $ddl){if($ddl!==''&&!str_starts_with($ddl,'--'))try{$this->db->pdo()->exec($ddl);}catch(\Throwable $e){error_log('ZJMACS schema ensure skipped: '.$e->getMessage());}}
    }
    private function body(Request $r): array{return $r->json();}
    private function admin(Request $r,array $roles=['ADMIN','STAFF','CHECKER','AUDITOR'],?string $module=null,string $action='view'): array{$u=$this->auth->require($r,$roles);$u=EmployeeRoleService::hydrate($this->db,$u);if($module)PermissionPolicy::assert($u,$module,$action);return $u;}
    private function customer(Request $r): array{return $this->auth->require($r,['CUSTOMER']);}
    private function collector(Request $r): array{return $this->auth->require($r,['COLLECTION']);}
    /** Authenticate an external Collection API client via X-Api-Key / X-Api-Secret headers (or Authorization: Bearer key:secret). */
    private function apiClient(Request $r): array{
        $key=(string)($r->header('x-api-key')??'');$sec=(string)($r->header('x-api-secret')??'');
        if($key===''||$sec===''){$auth=(string)($r->header('authorization')??'');if(preg_match('/^Bearer\s+(\S+?):(\S+)$/i',$auth,$m)){$key=$m[1];$sec=$m[2];}}
        return (new \Jayalakshmi\Domain\CollectionApiService($this->db))->authenticate($key,$sec);
    }
    // ===== ZJMACS Virtual Account add-on (UAT) — actor is built ONLY from the trusted session. =====
    private function zjmacsActor(array $u): array {
        $map=['ADMIN'=>'BRANCH_ADMIN','SUPER_ADMIN'=>'SUPER_ADMIN','STAFF'=>'STAFF','CHECKER'=>'CHECKER','AUDITOR'=>'AUDITOR','CUSTOMER'=>'CUSTOMER','COLLECTION'=>'COLLECTION'];
        $a=['id'=>(string)$u['id'],'role'=>$map[$u['role']]??(string)$u['role']];
        if(($u['branch_id']??null)!==null)$a['branch_id']=(string)(int)$u['branch_id'];
        if($u['role']==='CUSTOMER' && ($u['customer_id']??null)!==null)$a['customer_id']=\Jayalakshmi\Zjmacs\Integration\LegacyCbsAdapter::customerRef((int)$u['customer_id']);
        return $a;
    }
    private function zjGateway(): \Jayalakshmi\Zjmacs\Integration\LegacyCbsAdapter{return new \Jayalakshmi\Zjmacs\Integration\LegacyCbsAdapter($this->db);}
    private function zjVa(): \Jayalakshmi\Zjmacs\VirtualAccountService{return new \Jayalakshmi\Zjmacs\VirtualAccountService($this->db->pdo(),$this->zjGateway());}
    private function zjHolds(): \Jayalakshmi\Zjmacs\CyberHoldService{return new \Jayalakshmi\Zjmacs\CyberHoldService($this->db->pdo());}
    private function zjStatements(): \Jayalakshmi\Zjmacs\StatementService{return new \Jayalakshmi\Zjmacs\StatementService($this->db->pdo(),$this->zjGateway());}
    /** Translate ZJMACS domain exceptions into clean HTTP codes (and resist account enumeration via a generic 403). */
    private function zj(callable $fn){try{return $fn();}catch(HttpException $e){throw $e;}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}catch(\DomainException $e){throw new HttpException(409,$e->getMessage());}catch(\RuntimeException $e){throw new HttpException(403,$e->getMessage());}catch(\LogicException $e){throw new HttpException(409,$e->getMessage());}}
    public function routes(Router $rt): void {
        $rt->add('GET','/api/health',fn()=>['status'=>'ok','service'=>'JAYALAKSHMI_CBS_PHP','version'=>'7.0','database'=>(bool)$this->db->fetchOne('SELECT 1 ok'),'time'=>Util::now()]);
        $rt->add('POST','/api/auth/login',function(Request $r){$x=$this->body($r);$id=trim((string)(($x['cif']??'')!==''?$x['cif']:($x['username']??'')));return $this->auth->login($id,(string)($x['password']??''),$_SERVER['REMOTE_ADDR']??'unknown');});
        $rt->add('GET','/api/me',fn(Request $r)=>$this->auth->current($r));
        $rt->add('POST','/api/auth/mfa/verify',fn(Request $r)=>($x=$this->body($r))?$this->auth->verifyMfa((string)($x['challenge_token']??''),(string)($x['code']??'')):[]);
        $rt->add('POST','/api/security/mfa/setup',fn(Request $r)=>$this->auth->setupMfa($this->auth->current($r)));
        $rt->add('POST','/api/security/mfa/enable',fn(Request $r)=>$this->auth->enableMfa($this->auth->current($r),(string)($this->body($r)['code']??'')));
        $rt->add('POST','/api/security/mfa/disable',fn(Request $r)=>$this->auth->disableMfa($this->auth->current($r),(string)($this->body($r)['code']??'')));


        // Razorpay one-time collection links -> verified paid webhook -> exact CBS target ledger.
        // No API secrets ever go to mobile/browser. Each customer/loan request has its own reference.
        $rt->add('GET','/api/admin/razorpay/webhook-config',function(Request $r){$this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'collections','view');return RazorpayWebhookConfig::info();});
        $rt->add('GET','/api/superadmin/razorpay/webhook-config',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);return RazorpayWebhookConfig::info();});
        // Super Admin Razorpay keys and feature flags. Secrets are write-only; GET never returns them.
        $rt->add('GET','/api/superadmin/razorpay/settings',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);return \Jayalakshmi\Domain\RazorpaySettings::view();});
        $rt->add('POST','/api/superadmin/razorpay/settings',fn(Request $r)=>\Jayalakshmi\Domain\RazorpaySettings::save($this->db,$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        // Smart Collect virtual account per Savings/Current account (credits arrive via the verified webhook above).
        $rt->add('GET','/api/superadmin/razorpay/virtual-accounts/{accountId}',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayVirtualAccountService($this->db))->detailForAccount((int)$p['accountId'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/razorpay/virtual-accounts/{accountId}',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayVirtualAccountService($this->db))->createForAccount((int)$p['accountId'],$this->auth->require($r,['SUPER_ADMIN'])));
        // Read-only Smart Collect VA mapping/reconciliation status; secrets never leave the server.
        $rt->add('GET','/api/superadmin/razorpay/smart-collect/status',function(Request $r){
            $this->auth->require($r,['SUPER_ADMIN']);
            $rows=$this->db->fetchAll("SELECT r.account_id,r.account_no,r.account_type,r.branch_id,r.status,r.rzp_va_id,r.va_account_number,r.ifsc,"
                ."s.last_success_epoch,s.last_run_epoch,s.last_status,s.last_error "
                ."FROM razorpay_virtual_accounts r LEFT JOIN razorpay_sc_reconcile_state s ON s.rzp_va_id=r.rzp_va_id "
                ."ORDER BY r.id DESC LIMIT 500");
            return ['data'=>$rows];
        });
        // ===== Smart Collect V2 (multi-product): provisioning, overview, retry, exception review. Super Admin; secrets never returned. =====
        $rt->add('GET','/api/superadmin/razorpay/va/overview',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);return (new \Jayalakshmi\Domain\RazorpayVaProvisioner($this->db))->overview();});
        $rt->add('POST','/api/superadmin/razorpay/va/provision',function(Request $r){$u=$this->auth->require($r,['SUPER_ADMIN']);$b=$this->body($r);return (new \Jayalakshmi\Domain\RazorpayVaProvisioner($this->db))->provision(strtoupper(trim((string)($b['target_type']??''))),(int)($b['target_id']??0),$u);});
        $rt->add('POST','/api/superadmin/razorpay/va/scan',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);$p=new \Jayalakshmi\Domain\RazorpayVaProvisioner($this->db);return ['queued'=>$p->scanMissing(200),'run'=>$p->runQueue(25)];});
        $rt->add('GET','/api/superadmin/razorpay/va/exceptions',fn(Request $r)=>['data'=>(new \Jayalakshmi\Domain\RazorpayVaExceptions($this->db))->list($this->auth->require($r,['SUPER_ADMIN','CHECKER']),isset($r->query['status'])?strtoupper((string)$r->query['status']):null)]);
        $rt->add('POST','/api/superadmin/razorpay/va/exceptions/{id}/propose',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayVaExceptions($this->db))->propose((int)$p['id'],(string)($this->body($r)['note']??''),$this->auth->require($r,['SUPER_ADMIN','CHECKER'])));
        $rt->add('POST','/api/superadmin/razorpay/va/exceptions/{id}/approve',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayVaExceptions($this->db))->approve((int)$p['id'],$this->auth->require($r,['SUPER_ADMIN','CHECKER'])));
        $rt->add('GET','/api/admin/razorpay/payment-link-targets',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->targets((string)($r->query['type']??''),$this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'collections','view')));
        $rt->add('POST','/api/admin/razorpay/payment-links',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->create($this->body($r),$this->admin($r,['ADMIN','STAFF'],'collections','create'),(string)($r->header('idempotency-key')??'')));
        $rt->add('GET','/api/admin/razorpay/payment-links',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->list($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'collections','view'),isset($r->query['customer_id'])?(int)$r->query['customer_id']:null));
        $rt->add('GET','/api/admin/razorpay/payment-links/{id}',fn(Request $r,$p)=>(new RazorpayPaymentLinkService($this->db))->detail((int)$p['id'],$this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'collections','view')));
        $rt->add('GET','/api/customer/razorpay/payment-link-targets',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->targets((string)($r->query['type']??''),$this->customer($r)));
        $rt->add('POST','/api/customer/razorpay/payment-links',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->create($this->body($r),$this->customer($r),(string)($r->header('idempotency-key')??'')));
        $rt->add('GET','/api/customer/razorpay/payment-links',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->list($this->customer($r)));
        $rt->add('GET','/api/customer/razorpay/payment-links/{id}',fn(Request $r,$p)=>(new RazorpayPaymentLinkService($this->db))->detail((int)$p['id'],$this->customer($r)));
        // Pull-and-post: actively ask Razorpay if a link was paid and post the credit (works without an inbound webhook).
        $rt->add('POST','/api/customer/razorpay/payment-links/{id}/reconcile',fn(Request $r,$p)=>(new RazorpayPaymentLinkService($this->db))->reconcileOwned((int)$p['id'],$this->customer($r)));
        $rt->add('POST','/api/admin/razorpay/payment-links/{id}/reconcile',fn(Request $r,$p)=>(new RazorpayPaymentLinkService($this->db))->reconcileOwned((int)$p['id'],$this->admin($r,['ADMIN','STAFF'],'collections','create')));
        $rt->add('POST','/api/superadmin/razorpay/payment-links/{id}/reconcile',fn(Request $r,$p)=>(new RazorpayPaymentLinkService($this->db))->reconcileOwned((int)$p['id'],$this->auth->require($r,['SUPER_ADMIN'])));

        // Collection API — current-account customer issues scoped CBS keys+webhook to developer/merchant
        // clients. Clients call /api/collect/* to create Razorpay links that settle into this current
        // account. The Society's Razorpay secret stays server-side; clients only ever hold their own key.
        $rt->add('GET','/api/admin/collection-clients/eligible',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->eligibleCustomers($this->admin($r,['ADMIN','STAFF'],'collections','view')));
        $rt->add('GET','/api/admin/collection-clients',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->adminList($this->admin($r,['ADMIN','STAFF'],'collections','view')));
        $rt->add('POST','/api/admin/collection-clients',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->issueForCustomer($this->body($r),$this->admin($r,['ADMIN','STAFF'],'collections','create')));
        $rt->add('POST','/api/admin/collection-clients/{id}/revoke',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->adminRevoke((int)$p['id'],$this->admin($r,['ADMIN','STAFF'],'collections','create')));
        $rt->add('GET','/api/superadmin/collection-clients/eligible',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->eligibleCustomers($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/collection-clients',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->adminList($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/collection-clients',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->issueForCustomer($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/collection-clients/{id}/revoke',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->adminRevoke((int)$p['id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/customer/collection-clients',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->issue($this->body($r),$this->customer($r)));
        $rt->add('GET','/api/customer/collection-clients',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->listClients($this->customer($r)));
        $rt->add('POST','/api/customer/collection-clients/{id}/webhook',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->setWebhook((int)$p['id'],$this->body($r),$this->customer($r)));
        $rt->add('POST','/api/customer/collection-clients/{id}/revoke',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->revoke((int)$p['id'],$this->customer($r)));
        $rt->add('POST','/api/customer/collection-clients/{id}/qr',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->createQrForClient((int)$p['id'],$this->customer($r)));
        $rt->add('POST','/api/customer/collection-clients/{id}/qr/regenerate',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->regenerateQrForClient((int)$p['id'],$this->customer($r)));
        $rt->add('POST','/api/customer/collection-clients/{id}/checkout',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->checkoutForClient((int)$p['id'],$this->body($r),$this->customer($r)));
        // External client endpoints (key_id + secret auth, no session).
        $rt->add('GET','/api/collect/events',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->listEvents($this->apiClient($r),(int)($r->query['since_id']??0),(int)($r->query['limit']??50)));
        $rt->add('POST','/api/collect/payment-links',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->createLink($this->apiClient($r),$this->body($r)));
        $rt->add('GET','/api/collect/payment-links/{reference}',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->linkStatus($this->apiClient($r),(string)$p['reference']));
        // Razorpay Standard Checkout (native payment modal) — creates an Order; credit settles into the current account.
        $rt->add('POST','/api/admin/razorpay/checkout-orders',fn(Request $r)=>(new \Jayalakshmi\Domain\RazorpayCheckoutService($this->db))->createForStaff($this->body($r),$this->admin($r,['ADMIN','STAFF'],'collections','create')));
        $rt->add('POST','/api/customer/razorpay/checkout-orders',fn(Request $r)=>(new \Jayalakshmi\Domain\RazorpayCheckoutService($this->db))->createForCustomer($this->body($r),$this->customer($r)));
        $rt->add('POST','/api/collect/orders',fn(Request $r)=>(new \Jayalakshmi\Domain\RazorpayCheckoutService($this->db))->createForClient($this->apiClient($r),$this->body($r)));
        // Public: browser-safe params for the hosted /pay checkout page (no secret; order id only).
        $rt->add('GET','/api/pay/order/{orderId}',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayCheckoutService($this->db))->checkoutParams((string)$p['orderId']));
        $rt->add('POST','/api/pay/order/{orderId}/confirm',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayCheckoutService($this->db))->confirmFromBrowser((string)$p['orderId'],$this->body($r)??[]));
        // Public: payer's browser reports a failed attempt; verified against Razorpay before it is recorded on the statement.
        $rt->add('POST','/api/pay/order/{orderId}/failed',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayCheckoutService($this->db))->reportBrowserFailure((string)$p['orderId'],$this->body($r)??[]));
        // Customer: statement of payments made by others on links this customer shared (who paid, how much, success/failed).
        $rt->add('GET','/api/customer/shared-link-payments',fn(Request $r)=>(new \Jayalakshmi\Domain\SharedLinkPaymentStatement($this->db))->forCustomer($this->customer($r),$r->query));
        // changes11: read-only status of Razorpay Virtual Account (Smart Collect) payments for the logged-in customer.
        $rt->add('GET','/api/customer/razorpay/va/payments',fn(Request $r)=>(new \Jayalakshmi\Domain\CustomerVaPaymentStatus($this->db))->forCustomer($this->customer($r)));
        // Public dynamic payment page (permanent per-client link): payer enters amount, we create an order.
        $rt->add('GET','/api/collect/page/{slug}',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->paySlugInfo((string)$p['slug']));
        $rt->add('POST','/api/collect/page/{slug}/order',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->createOrderBySlug((string)$p['slug'],$this->body($r)));
        // Permanent reusable QR (multiple_use) that settles into the bound current account.
        $rt->add('GET','/api/collect/qr',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->ensureReusableQr($this->apiClient($r)));
        $rt->add('POST','/api/collect/qr',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->ensureReusableQr($this->apiClient($r)));
        $rt->add('POST','/api/collect/qr/regenerate',fn(Request $r)=>(new \Jayalakshmi\Domain\CollectionApiService($this->db))->regenerateQr($this->apiClient($r)));
        $rt->add('GET','/api/superadmin/razorpay/payment-link-targets',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->targets((string)($r->query['type']??''),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/razorpay/payment-links',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->create($this->body($r),$this->auth->require($r,['SUPER_ADMIN']),(string)($r->header('idempotency-key')??'')));
        $rt->add('GET','/api/superadmin/razorpay/payment-links',fn(Request $r)=>(new RazorpayPaymentLinkService($this->db))->list($this->auth->require($r,['SUPER_ADMIN']),isset($r->query['customer_id'])?(int)$r->query['customer_id']:null));

        // ADDITIVE Branch Savings QR only: never activates legacy Current/Loan QR rails.
        $branchSavingsQr=new \Jayalakshmi\Domain\BranchSavingsQrService($this->db);
        $rt->add('GET','/api/superadmin/savings-qr/branches',fn(Request $r)=>$branchSavingsQr->branches($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/savings-qr/branches/{id}',fn(Request $r,$p)=>$branchSavingsQr->saveBranch((int)$p['id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/savings-qr/relay-devices',fn(Request $r)=>$branchSavingsQr->relayDevices($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/savings-qr/relay-devices',fn(Request $r)=>$branchSavingsQr->registerRelayDevice($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/savings-qr/relay-devices/{code}/status',fn(Request $r,$p)=>$branchSavingsQr->setRelayDevice((string)$p['code'],(bool)($this->body($r)['enabled']??false),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/savings-qr/events',fn(Request $r)=>$branchSavingsQr->events($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/customer/savings-qr/profiles',fn(Request $r)=>$branchSavingsQr->customerList($this->customer($r)));
        $rt->add('GET','/api/customer/savings-qr/{id}/poster.svg',fn(Request $r,$p)=>new RawResponse($branchSavingsQr->poster((int)$p['id'],$this->customer($r)),'image/svg+xml',200,['Cache-Control'=>'no-store','Content-Disposition'=>'attachment; filename="jayalakshmi-savings-upi.svg"','X-Content-Type-Options'=>'nosniff']));
        // Phase 4 shop-alert staff: owner only, own account only (ownership checked in service).
        $alertStaff=new \Jayalakshmi\Domain\MerchantAlertStaff($this->db);
        $rt->add('GET','/api/customer/alert-accounts',fn(Request $r)=>$alertStaff->accounts($this->customer($r)));
        $rt->add('GET','/api/customer/alert-staff/{id}',fn(Request $r,$p)=>$alertStaff->list((int)$p['id'],$this->customer($r)));
        $rt->add('POST','/api/customer/alert-staff/{id}',fn(Request $r,$p)=>$alertStaff->add((int)$p['id'],$this->body($r),$this->customer($r)));
        $rt->add('POST','/api/customer/alert-staff/{id}/away',fn(Request $r,$p)=>$alertStaff->setAway((int)$p['id'],(bool)($this->body($r)['away']??false),$this->customer($r)));
        $rt->add('POST','/api/customer/alert-staff/{id}/{sid}/otp',fn(Request $r,$p)=>$alertStaff->resendOtp((int)$p['id'],(int)$p['sid'],$this->customer($r)));
        $rt->add('POST','/api/customer/alert-staff/{id}/{sid}/verify',fn(Request $r,$p)=>$alertStaff->verify((int)$p['id'],(int)$p['sid'],(string)($this->body($r)['code']??''),$this->customer($r)));
        $rt->add('DELETE','/api/customer/alert-staff/{id}/{sid}',fn(Request $r,$p)=>$alertStaff->remove((int)$p['id'],(int)$p['sid'],$this->customer($r)));
        $rt->add('GET','/api/customer/savings-qr/{id}/poster-info',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\RazorpayVirtualAccountService($this->db))->posterInfo((int)$p['id'],$this->customer($r)));
        $rt->add('GET','/api/customer/savings-qr/{id}/vpa-qr.svg',fn(Request $r,$p)=>new RawResponse((new \Jayalakshmi\Domain\RazorpayVirtualAccountService($this->db))->vpaQrSvg((int)$p['id'],$this->customer($r)),'image/svg+xml',200,['Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff']));
        $rt->add('POST','/api/customer/savings-qr/{id}/razorpay',fn(Request $r,$p)=>$branchSavingsQr->provisionRazorpayQr((int)$p['id'],$this->customer($r)));
        $rt->add('POST','/api/superadmin/savings-qr/accounts/{id}/razorpay',fn(Request $r,$p)=>$branchSavingsQr->provisionRazorpayQr((int)$p['id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/relay/savings-qr/sms',fn(Request $r)=>$branchSavingsQr->relaySms($r));
        $rt->add('POST','/api/bank/savings-qr/credit',fn(Request $r)=>$branchSavingsQr->bankCredit($r));

        // V7 QR Service. Live credits are posted only from authenticated bank/provider callbacks.
        $rt->add('POST','/api/bank/qr/{bank_code}/credit',fn(Request $r,$p)=>$this->qr->ingest((string)$p['bank_code'],$r));
        $rt->add('GET','/api/superadmin/qr/config',fn(Request $r)=>$this->qr->config($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/qr/config',fn(Request $r)=>$this->qr->saveConfig($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/qr/profiles',fn(Request $r)=>$this->qr->list($this->auth->require($r,['SUPER_ADMIN']),isset($r->query['customer_id'])?(int)$r->query['customer_id']:null));
        $rt->add('POST','/api/superadmin/qr/provision',fn(Request $r)=>$this->qr->provision($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/qr/sync',fn(Request $r)=>$this->qr->sync($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/qr/{id}/request-bank',fn(Request $r,$p)=>$this->qr->requestBank((int)$p['id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/qr/{id}/confirm-bank',fn(Request $r,$p)=>$this->qr->confirmBank((int)$p['id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/qr/{id}/status',fn(Request $r,$p)=>$this->qr->setStatus((int)$p['id'],(string)($this->body($r)['status']??''),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/admin/qr/profiles',fn(Request $r)=>$this->qr->list($this->admin($r),isset($r->query['customer_id'])?(int)$r->query['customer_id']:null));
        $rt->add('POST','/api/admin/qr/provision',fn(Request $r)=>$this->qr->provision($this->body($r),$this->admin($r,['ADMIN','STAFF'],'qr-service','create')));
        $rt->add('POST','/api/admin/qr/groups',fn(Request $r)=>$this->qr->createGroup($this->body($r),$this->admin($r,['ADMIN','STAFF'],'qr-service','create')));
        $rt->add('POST','/api/admin/qr/{id}/confirm-bank',fn(Request $r,$p)=>$this->qr->confirmBank((int)$p['id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'],'qr-service','create')));
        $rt->add('GET','/api/admin/qr/targets',fn(Request $r)=>$this->qr->targets((string)($r->query['type']??''),$this->admin($r)));
        $rt->add('GET','/api/admin/qr/groups',fn(Request $r)=>$this->qr->listGroups($this->admin($r)));
        $rt->add('GET','/api/admin/qr/groups/{group_id}/detail',fn(Request $r,$p)=>$this->qr->groupDetail((int)$p['group_id'],$this->admin($r)));
        $rt->add('GET','/api/admin/qr/groups/{group_id}',fn(Request $r,$p)=>$this->qr->groupBalance((int)$p['group_id'],$this->admin($r)));
        $rt->add('POST','/api/admin/qr/groups/{group_id}/allocate',fn(Request $r,$p)=>$this->qr->allocateGroup((int)$p['group_id'],$this->body($r),$this->admin($r,['ADMIN','CHECKER','STAFF'],'qr-service','create')));
        $rt->add('GET','/api/customer/qr/profiles',fn(Request $r)=>$this->qr->list($this->customer($r)));
        $rt->add('POST','/api/customer/qr/{id}/merchant-print',fn(Request $r,$p)=>$this->qr->customerMerchant((int)$p['id'],(bool)($this->body($r)['enabled']??false),$this->customer($r)));
        $rt->add('GET','/api/qr/{id}/image.svg',fn(Request $r,$p)=>new RawResponse($this->qr->svg((int)$p['id'],$this->auth->current($r)),'image/svg+xml',200,['Cache-Control'=>'no-store','Content-Disposition'=>'inline; filename="payment-qr.svg"']));
        $rt->add('GET','/api/qr/{id}/print-data',fn(Request $r,$p)=>$this->qr->printData((int)$p['id'],$this->auth->current($r)));

        // CMS Accounting V8: Super Admin only; actual bank lien requires separate bank confirmation.
        $rt->add('GET','/api/superadmin/charge-rules',fn(Request $r)=>(new \Jayalakshmi\Domain\ChargeRulesAdmin($this->db))->overview($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/charge-rules/min-balance',fn(Request $r)=>(new \Jayalakshmi\Domain\ChargeRulesAdmin($this->db))->saveMinBalance($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/charge-rules/online-platform',fn(Request $r)=>(new \Jayalakshmi\Domain\ChargeRulesAdmin($this->db))->saveOnlinePlatform($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/accounting/overview',fn(Request $r)=>$this->accounting->overview($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/config',fn(Request $r)=>$this->accounting->saveConfig($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/policy',fn(Request $r)=>$this->accounting->savePolicy($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/accounting/holds/{account_id}',fn(Request $r,$p)=>$this->accounting->holds((int)$p['account_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/holds',fn(Request $r)=>$this->accounting->createHold($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/holds/{id}/release',fn(Request $r,$p)=>$this->accounting->releaseHold((int)$p['id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/fee-requests',fn(Request $r)=>$this->accounting->submitFee($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/fee-requests/{id}/decision',fn(Request $r,$p)=>$this->accounting->decideFee((int)$p['id'],(string)($this->body($r)['decision']??''),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/sms-eligibility',fn(Request $r)=>$this->accounting->setSmsEligibility($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/monthly',fn(Request $r)=>$this->accounting->monthly((string)($this->body($r)['period']??''),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/accounting/recover',fn(Request $r)=>$this->accounting->recoverAll($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/accounting/statement/{account_id}',fn(Request $r,$p)=>$this->accounting->statement((int)$p['account_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        // Unified V7 internal product subledgers: branch/own-customer access enforced inside service.
        $rt->add('GET','/api/superadmin/product-ledgers',fn(Request $r)=>$this->productSubaccounts->list($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/product-ledgers/gold/{loan_id}/verify',fn(Request $r,$p)=>$this->productSubaccounts->verifyGold((int)$p['loan_id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/product-ledgers/loan-rates',fn(Request $r)=>$this->productSubaccounts->loanRates($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/product-ledgers/loan-rates',fn(Request $r)=>$this->productSubaccounts->changeLoanRate($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/product-ledgers/deposit-plans',fn(Request $r)=>$this->productSubaccounts->plans($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/product-ledgers/deposit-plans',fn(Request $r)=>$this->productSubaccounts->saveDepositPlan($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/product-ledgers/deposits/open',fn(Request $r)=>$this->productSubaccounts->openDeposit($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/product-ledgers/deposits/{id}/fund',fn(Request $r,$p)=>$this->productSubaccounts->fundDeposit((int)$p['id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/product-ledgers/deposits/{id}/close',fn(Request $r,$p)=>$this->productSubaccounts->closeDeposit((int)$p['id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/product-ledgers/accrue',fn(Request $r)=>$this->productSubaccounts->accrueAll((string)($this->body($r)['date']??Util::date()),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/admin/product-ledgers',fn(Request $r)=>$this->productSubaccounts->list($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'loans','view'),isset($r->query['customer_id'])?(int)$r->query['customer_id']:null));
        $rt->add('GET','/api/admin/product-ledgers/deposit-plans',fn(Request $r)=>$this->productSubaccounts->plans($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'accounts','view')));
        $rt->add('POST','/api/admin/product-ledgers/deposits/open',fn(Request $r)=>$this->productSubaccounts->openDeposit($this->body($r),$this->admin($r,['ADMIN','STAFF'],'accounts','create')));
        $rt->add('POST','/api/admin/product-ledgers/deposits/{id}/fund',fn(Request $r,$p)=>$this->productSubaccounts->fundDeposit((int)$p['id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'],'accounts','edit')));
        $rt->add('GET','/api/customer/product-ledgers',fn(Request $r)=>$this->productSubaccounts->list($this->customer($r)));
        $rt->add('GET','/api/collection/product-ledgers',fn(Request $r)=>$this->productSubaccounts->list($this->collector($r)));
        $rt->add('GET','/api/product-ledgers/{id}/statement',fn(Request $r,$p)=>$this->productSubaccounts->statement((int)$p['id'],$this->auth->current($r)));
        $rt->add('GET','/api/product-ledgers/{id}/statement.pdf',function(Request $r,$p){
            $s=$this->productSubaccounts->statement((int)$p['id'],$this->auth->current($r));
            $lines=['Internal Product Ledger '.$s['subaccount_no'],'Product '.$s['kind'].' / '.$s['plan_code'],'Rate snapshot (bps): '.$s['rate_snapshot_bps'],'Principal: INR '.$s['principal'],'Accrued interest: INR '.$s['accrued_interest'],'Status: '.$s['status'],'Bank payment virtual account: '.$s['bank_va_status']];
            foreach($s['events'] as $e)$lines[]=$e['posted_at'].' | '.$e['event_type'].' | principal INR '.$e['principal_change'].' | interest INR '.$e['interest_change'].' | payment INR '.$e['payment'].' | '.($e['journal_reference']??'-');
            if(in_array($s['kind'],['LOAN','GOLD_LOAN'],true)){
                $loan=$this->db->fetchOne('SELECT l.* FROM loans l JOIN product_subaccounts s ON s.entity_id=l.id WHERE s.id=?',[(int)$p['id']]);
                if($loan){
                    $id=(int)$loan['id'];
                    $fee=$this->db->fetchOne('SELECT * FROM cbs_loan_fee_snapshots WHERE loan_id=?',[$id]);
                    $fin=$this->db->fetchOne("SELECT details FROM audit_events WHERE action='FINALIZE_RATE' AND entity_type='LOAN' AND entity_id=? ORDER BY id DESC LIMIT 1",[(string)$id]);
                    $fd=$fin?(json_decode((string)$fin['details'],true)?:[]):[];
                    $pre=in_array($loan['status'],['APPLIED','APPROVED'],true);
                    $pct=fn($bps)=>number_format((int)$bps/100,2).'%';
                    $propRate=isset($fd['proposed_rate_bps'])?(int)$fd['proposed_rate_bps']:(int)$s['rate_snapshot_bps'];
                    $propFee=isset($fd['proposed_processing_paise'])?(int)$fd['proposed_processing_paise']:(int)($fee['processing_paise']??0);
                    $lines[]='Loan '.$loan['loan_account_no'].' | Loan status: '.$loan['status'];
                    $lines[]='Sanctioned INR '.Util::rupees($loan['sanctioned_paise']);
                    $lines[]='Proposed annual rate: '.$pct($propRate).' | Proposed processing fee INR '.Util::rupees($propFee);
                    if($fin||!in_array($loan['status'],['APPLIED'],true))$lines[]='Final annual rate: '.$pct($fd['final_rate_bps']??$s['rate_snapshot_bps']).' | Final processing fee INR '.Util::rupees($fd['final_processing_paise']??($fee['processing_paise']??0));
                    else $lines[]='Final annual rate / processing fee: pending Super Admin approval';
                    if(!empty($fd['reason']))$lines[]='Change reason: '.$fd['reason'];
                    $lines[]=($pre?'Estimated net payable INR '.Util::rupees(max(0,(int)$loan['sanctioned_paise']-(int)($fee['processing_paise']??0)-(int)($fee['upfront_paise']??0))).' (before disbursement)':'Net disbursed INR '.Util::rupees($loan['net_disbursed_paise']));
                    if($fee)$lines[]='Processing fee INR '.Util::rupees($fee['processing_paise']).' | Upfront INR '.Util::rupees($fee['upfront_paise']);
                    if(in_array($loan['status'],['ACTIVE','OVERDUE','CLOSED'],true)){
                        $dis=null;foreach($s['events'] as $e)if($e['event_type']==='DISBURSE')$dis=$e;
                        $sav=$this->db->fetchOne("SELECT account_no FROM accounts WHERE customer_id=? AND branch_id=? AND account_type IN ('SAVINGS','SAVING') AND status='ACTIVE' ORDER BY id LIMIT 1",[$loan['customer_id'],$loan['branch_id']]);
                        $lines[]='--- DISBURSEMENT ---';
                        $lines[]='Disbursed on '.($dis['posted_at']??'-').' | Ref '.($dis['journal_reference']??'-');
                        $lines[]='Loan amount INR '.Util::rupees($loan['sanctioned_paise']).' less deductions INR '.Util::rupees((int)($fee['processing_paise']??0)+(int)($fee['upfront_paise']??0));
                        $lines[]='Net credited to savings account '.($sav['account_no']??'-').': INR '.Util::rupees($loan['net_disbursed_paise']);
                        $pp=0;$ip=0;$n=0;foreach($s['events'] as $e)if($e['event_type']==='REPAY'){$pp-=(int)$e['principal_delta_paise'];$ip-=(int)$e['interest_delta_paise'];$n++;}
                        $lines[]='--- CURRENT POSITION ---';
                        $lines[]='Repayments made: '.$n.' | Principal repaid INR '.Util::rupees($pp).' | Interest paid INR '.Util::rupees($ip);
                        $lines[]='Outstanding principal INR '.Util::rupees($loan['outstanding_paise']);
                        if($loan['status']!=='CLOSED'){try{$q=$this->loans->interestQuote($id,$this->auth->current($r));$lines[]='Interest due as of '.$q['as_of'].': INR '.$q['interest_due'];}catch(\Throwable){}}
                    }
                    foreach($this->db->fetchAll('SELECT * FROM loan_schedules WHERE loan_id=? ORDER BY installment_no',[$id]) as $d){
                        $lines[]='Installment '.$d['installment_no'].' | '.$d['due_date'].' | Due INR '.Util::rupees($d['due_paise']).' | Paid principal INR '.Util::rupees($d['paid_paise']);
                    }
                    $penalty=$this->db->fetchOne('SELECT * FROM cbs_loan_penalties WHERE loan_id=?',[$id]);
                    if($penalty)$lines[]='Penalty INR '.Util::rupees($penalty['amount_paise']).' | '.($penalty['paid_at']?'Recovered '.$penalty['paid_at']:'Unpaid');
                    foreach($this->db->fetchAll("SELECT period_from,period_to,rate_bps,penalty_paise,paid_at FROM cbs_loan_penalty_accruals WHERE loan_id=? AND mode='live' ORDER BY id",[$id]) as $pa){
                        $lines[]='Penalty on overdue principal '.$pa['period_from'].' to '.$pa['period_to'].' | rate '.number_format((int)$pa['rate_bps']/100,2).'% p.a. | INR '.Util::rupees($pa['penalty_paise']).' | '.($pa['paid_at']?'Recovered '.$pa['paid_at']:'Unpaid');
                    }
                    foreach($this->db->fetchAll("SELECT amount_paise,created_at FROM cbs_loan_waivers WHERE loan_id=? AND status='APPROVED' ORDER BY id",[$id]) as $w){
                        $lines[]='Approved interest waiver INR '.Util::rupees($w['amount_paise']).' | Requested '.$w['created_at'];
                    }
                }
            }
            return new RawResponse(\Jayalakshmi\Core\ProductStatementPdf::fromLines($lines,'JAYALAKSHMI PRODUCT STATEMENT'),'application/pdf',200,['Content-Disposition'=>'inline; filename="product-statement.pdf"']);
        });
        $rt->add('GET','/api/admin/dashboard',fn(Request $r)=>$this->admin->dashboard($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'dashboard','view')));
        $rt->add('GET','/api/admin/advanced/dashboard',fn(Request $r)=>$this->admin->dashboard($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'dashboard','view')));
        $rt->add('GET','/api/admin/branches',fn(Request $r)=>($u=$this->admin($r))?$this->admin->branches($u):[]);
        $rt->add('POST','/api/admin/branches',fn(Request $r)=>$this->admin->createBranch($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/admin/users',fn(Request $r)=>$this->admin->createUser($this->body($r),$this->admin($r,['ADMIN'],'staff','create')));
        $rt->add('GET','/api/admin/members/search',fn(Request $r)=>$this->admin->searchMembers($r->query,$this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'members','view')));
        $rt->add('GET','/api/admin/customers',fn(Request $r)=>$this->admin->customers($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'customers','view')));
        $rt->add('GET','/api/admin/customers/{customer_id}',fn(Request $r,$p)=>$this->admin->customerDetail((int)$p['customer_id'],$this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'customers','view')));
        $rt->add('POST','/api/admin/customers/{customer_id}/bank-info',fn(Request $r,$p)=>$this->admin->addCustomerBankInfo((int)$p['customer_id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'],'customers','create')));
        $rt->add('POST','/api/admin/customers',fn(Request $r)=>$this->accounts->createCustomer($this->body($r),$this->admin($r,['ADMIN','STAFF'],'customers','create')));
        $rt->add('POST','/api/admin/customers/{customer_id}/update',fn(Request $r,$p)=>$this->accounts->updateCustomer((int)$p['customer_id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'],'customers','edit')));
        $rt->add('POST','/api/admin/customers/{customer_id}/kyc/approve-manual',fn(Request $r,$p)=>$this->accounts->approveKyc((int)$p['customer_id'],(string)($this->body($r)['reason']??'Manual document review'),$this->admin($r,['ADMIN','STAFF'],'customers','approve')));
        $rt->add('POST','/api/admin/customers/{customer_id}/login',fn(Request $r,$p)=>$this->admin->createCustomerLogin((int)$p['customer_id'],$this->body($r),$this->admin($r,['ADMIN'],'customers','create')));
        $rt->add('POST','/api/admin/customers/{customer_id}/login/reset',fn(Request $r,$p)=>$this->admin->resetCustomerLogin((int)$p['customer_id'],$this->body($r),$this->admin($r,['ADMIN'],'customers','edit')));
        $rt->add('GET','/api/admin/accounts',fn(Request $r)=>$this->accounts->listAccounts($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'customers','view')));
        $rt->add('GET','/api/admin/accounts/plans',fn(Request $r)=>$this->accounts->depositPlans($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'accounts','view')));
        $rt->add('GET','/api/admin/accounts/members',fn(Request $r)=>$this->accounts->lookupOpeningMember((string)($r->query['q']??''),$this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'accounts','view')));
        $rt->add('GET','/api/admin/accounts/advisors',fn(Request $r)=>$this->accounts->lookupAdvisor((string)($r->query['q']??''),$this->admin($r,['ADMIN','STAFF'],'accounts','view')));
        $rt->add('GET','/api/admin/accounts/lookup',fn(Request $r)=>$this->accounts->lookupByAccountNo((string)($r->query['account_no']??''),$this->admin($r,['ADMIN','STAFF','CHECKER'],'cashier','view')));
        $rt->add('POST','/api/admin/accounts',fn(Request $r)=>$this->accounts->openAccount($this->body($r),$this->admin($r,['ADMIN','STAFF'],'accounts','create')));
        $rt->add('POST','/api/admin/cash/deposit',fn(Request $r)=>($x=$this->body($r))?$this->accounts->cash((string)$x['account_no'],Util::paise($x['amount']??0),true,$this->admin($r,['ADMIN','STAFF'],'cashier','create')):[]);
        $rt->add('POST','/api/admin/cash/withdraw',fn(Request $r)=>($x=$this->body($r))?$this->accounts->cash((string)$x['account_no'],Util::paise($x['amount']??0),false,$this->admin($r,['ADMIN','STAFF'],'cashier','create')):[]);
        $rt->add('POST','/api/admin/cash/withdrawal-documents',function(Request $r){$u=$this->admin($r,['ADMIN','STAFF'],'cashier','create');return $this->accounts->uploadWithdrawalDocument($_FILES['file']??null,trim((string)($_POST['account_no']??'')),strtoupper(trim((string)($_POST['document_type']??''))),$u,$this->root.'/storage/cashier-docs');});
        $rt->add('POST','/api/superadmin/loan-recovery-policy',fn(Request $r)=>(new \Jayalakshmi\Domain\LoanServicing($this->db))->policy($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/admin/loans/{id}/recovery-mandate',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\LoanServicing($this->db))->mandate((int)$p['id'],$this->body($r),$this->admin($r,['ADMIN'],'loans','edit')));
        $rt->add('POST','/api/admin/loans/{id}/waiver',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\LoanServicing($this->db))->requestWaiver((int)$p['id'],$this->body($r),$this->admin($r,['ADMIN'],'loans','edit')));
        $rt->add('GET','/api/superadmin/loan-waivers',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);return (new \Jayalakshmi\Domain\LoanServicing($this->db))->waivers();});
        $rt->add('POST','/api/superadmin/loan-waivers/{id}',fn(Request $r,$p)=>(new \Jayalakshmi\Domain\LoanServicing($this->db))->decideWaiver((int)$p['id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/admin/loans/{id}/interest-quote',fn(Request $r,$p)=>$this->loans->interestQuote((int)$p['id'],$this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'loans','view')));
        $rt->add('POST','/api/admin/loans/{id}/collect-interest',fn(Request $r,$p)=>$this->loans->collectInterest((int)$p['id'],Util::paise($this->body($r)['amount']??0),$this->admin($r,['ADMIN','STAFF'],'loans','edit')));
        $rt->add('GET','/api/admin/loan-products',fn(Request $r)=>($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'loans','view'))?$this->loans->products():[]);
        $rt->add('GET','/api/admin/loans',fn(Request $r)=>$this->loans->list($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'loans','view')));
        $rt->add('POST','/api/admin/loans/apply',fn(Request $r)=>$this->loans->apply($this->body($r),$this->admin($r,['ADMIN','STAFF'],'loans','create')));
        $rt->add('GET','/api/superadmin/loans',fn(Request $r)=>$this->loans->list($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/loans/{loan_id}/approve',fn(Request $r,$p)=>$this->loans->approve((int)$p['loan_id'],$this->auth->require($r,['SUPER_ADMIN']),$this->body($r)));
        $rt->add('POST','/api/superadmin/loan-products',fn(Request $r)=>$this->productSubaccounts->createLoanProduct($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/admin/loans/{loan_id}/cancel',fn(Request $r,$p)=>$this->loans->cancel((int)$p['loan_id'],$this->admin($r,['ADMIN','STAFF'],'loans','edit')));
        $rt->add('POST','/api/admin/loans/{loan_id}/disburse',fn(Request $r,$p)=>$this->loans->disburse((int)$p['loan_id'],$this->admin($r,['ADMIN','STAFF'],'loans','edit')));
        $rt->add('POST','/api/admin/loans/{loan_id}/repay-cash',fn(Request $r,$p)=>$this->loans->repay((int)$p['loan_id'],Util::paise($this->body($r)['amount']??0),'GL1000',$this->admin($r,['ADMIN','STAFF'],'loans','edit'),null,'BRANCH'));
        $rt->add('GET','/api/admin/collections/pending',fn(Request $r)=>$this->collection->pending($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'collections','view'),true));
        $rt->add('POST','/api/admin/collections/{collection_id}/settle',fn(Request $r,$p)=>$this->collection->settle((int)$p['collection_id'],$this->admin($r,['ADMIN','STAFF'],'collections','approve')));
        $rt->add('POST','/api/admin/charges/run-minimum-balance',function(Request $r){$c=$this->db->fetchOne('SELECT enabled FROM cms_accounting_config WHERE id=1');if((int)($c['enabled']??0)===1)throw new HttpException(409,'V8 fee engine enabled: legacy minimum-balance route disabled to prevent double charging');return $this->admin->minBalance((string)($r->query['period_key']??gmdate('Y-m')),$this->admin($r,['ADMIN']));});
        $rt->add('POST','/api/admin/teller/open',fn(Request $r)=>$this->admin->tellerOpen((float)($this->body($r)['opening_amount']??$r->query['opening_amount']??0),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('POST','/api/admin/teller/{till_id}/close',fn(Request $r,$p)=>$this->admin->tellerClose((int)$p['till_id'],(float)($this->body($r)['closing_amount']??0),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('GET','/api/admin/audit',fn(Request $r)=>$this->admin->auditLog($this->admin($r,['ADMIN','AUDITOR'])));
        $rt->add('GET','/api/admin/integrations',fn(Request $r)=>($this->admin($r))?$this->admin->integrations():[]);

        $rt->add('GET','/api/admin/customer-transfers',fn(Request $r)=>$this->transfers->listForAdmin($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'transfers','view'),isset($r->query['status'])?(string)$r->query['status']:null));
        $rt->add('POST','/api/admin/customer-transfers/{transfer_id}/approve',fn(Request $r,$p)=>$this->transfers->approve((int)$p['transfer_id'],(string)($this->body($r)['note']??''),$this->admin($r,['ADMIN','CHECKER'],'transfers','approve')));
        $rt->add('POST','/api/admin/customer-transfers/{transfer_id}/reject',fn(Request $r,$p)=>$this->transfers->reject((int)$p['transfer_id'],(string)($this->body($r)['note']??''),$this->admin($r,['ADMIN','CHECKER'],'transfers','approve')));
        $rt->add('POST','/api/admin/customer-transfers/{transfer_id}/provider-result',function(Request $r,$p){$u=$this->admin($r,['ADMIN','CHECKER']);$internal=$r->header('x-internal-provider-key','');if(!hash_equals(Env::get('INTERNAL_PROVIDER_KEY','')??'',(string)$internal) || $internal==='')throw new HttpException(403,'Verified provider adapter key required');$x=$this->body($r);return $this->transfers->providerResult((int)$p['transfer_id'],(string)($x['status']??''),(string)($x['provider_reference']??''),(string)($x['utr_rrn']??''),(string)($x['note']??''),$u);});
        $rt->add('GET','/api/admin/upi/orders',fn(Request $r)=>$this->payments->adminOrders($this->admin($r)));
        $rt->add('POST','/api/admin/upi/sandbox/{order_ref}/confirm',fn(Request $r,$p)=>($x=$this->body($r))?$this->payments->confirmSandbox($p['order_ref'],(string)($x['status']??''),(string)($x['external_reference']??''),$this->admin($r,['ADMIN','CHECKER'])):[]);

        $rt->add('GET','/api/admin/audit/branch/{branch_id}',fn(Request $r,$p)=>($u=$this->admin($r,['ADMIN','STAFF','AUDITOR','CHECKER']))?($this->auth->branch($u,(int)$p['branch_id'])??$this->auditEod->snapshot((int)$p['branch_id'],(string)($r->query['business_date']??Util::date()))):[]);
        $rt->add('POST','/api/admin/audit/branch/{branch_id}/close',fn(Request $r,$p)=>$this->auditEod->close((int)$p['branch_id'],(string)($this->body($r)['business_date']??Util::date()),$this->admin($r,['ADMIN','STAFF','CHECKER'])));
        $rt->add('GET','/api/admin/audit/branch/{branch_id}/report.pdf',function(Request $r,$p){$u=$this->admin($r,['ADMIN','STAFF','AUDITOR','CHECKER']);$this->auth->branch($u,(int)$p['branch_id']);$s=$this->auditEod->snapshot((int)$p['branch_id'],(string)($r->query['business_date']??Util::date()));return new RawResponse($this->auditEod->pdf($s,'JAYALAKSHMI CBS BRANCH AUDIT'),'application/pdf',200,['Content-Disposition'=>'inline; filename="branch-audit.pdf"']);});
        $rt->add('GET','/api/superadmin/audit/all',fn(Request $r)=>($this->auth->require($r,['SUPER_ADMIN']))?$this->auditEod->allBranches((string)($r->query['business_date']??Util::date())):[]);
        $rt->add('GET','/api/superadmin/audit/all/report.pdf',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);$s=$this->auditEod->allBranches((string)($r->query['business_date']??Util::date()));return new RawResponse($this->auditEod->pdf($s,'JAYALAKSHMI CBS ALL BRANCH AUDIT'),'application/pdf',200,['Content-Disposition'=>'inline; filename="all-branch-audit.pdf"']);});
        $rt->add('GET','/api/superadmin/connectors',fn(Request $r)=>($this->auth->require($r,['SUPER_ADMIN']))?$this->admin->integrations():[]);
        $rt->add('GET','/api/superadmin/system-summary',fn(Request $r)=>($this->auth->require($r,['SUPER_ADMIN']))?$this->admin->systemSummary():[]);
        $rt->add('GET','/api/superadmin/branch-admins',fn(Request $r)=>$this->admin->branchAdmins($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/branch-admins',fn(Request $r)=>$this->admin->createBranchAdmin($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/employee-roles',fn(Request $r)=>$this->employees->listRoles($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/employee-roles/{role_id}',fn(Request $r,$p)=>$this->employees->getRole((int)$p['role_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/employee-roles',fn(Request $r)=>$this->employees->saveRole($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/employee-roles/{role_id}',fn(Request $r,$p)=>$this->employees->saveRole($this->body($r),$this->auth->require($r,['SUPER_ADMIN']),(int)$p['role_id']));
        $rt->add('POST','/api/superadmin/employee-roles/{role_id}/disable',fn(Request $r,$p)=>$this->employees->disableRole((int)$p['role_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/employee-roles/{role_id}/status',fn(Request $r,$p)=>$this->employees->setRoleStatus((int)$p['role_id'],(string)($this->body($r)['status']??'DISABLED'),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/employee-role-modules',fn(Request $r)=>($this->auth->require($r,['SUPER_ADMIN']))?$this->employees->modules():[]);
        $rt->add('GET','/api/superadmin/employees',fn(Request $r)=>$this->employees->listEmployees($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/employees',fn(Request $r)=>$this->employees->createEmployee($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/employees/{user_id}/disable',fn(Request $r,$p)=>$this->employees->disableEmployee((int)$p['user_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/employee-audit',fn(Request $r)=>$this->employees->auditTrail($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/customers',fn(Request $r)=>$this->cam->customerQueue($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/super-admin/customer-approvals',fn(Request $r)=>$this->cam->customerQueue($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/customers/{customer_id}/decision',fn(Request $r,$p)=>($x=$this->body($r))?$this->cam->decideCustomer((int)$p['customer_id'],(string)($x['decision']??''),(string)($x['note']??$x['remarks']??''),$this->auth->require($r,['SUPER_ADMIN'])):[]);
        $rt->add('GET','/api/superadmin/cam/kyc',fn(Request $r)=>$this->cam->kycQueue($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/kyc/{customer_id}',fn(Request $r,$p)=>$this->cam->kycDetail((int)$p['customer_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/kyc/{customer_id}/decision',fn(Request $r,$p)=>($x=$this->body($r))?$this->cam->decideKyc((int)$p['customer_id'],(string)($x['decision']??''),(string)($x['note']??$x['remarks']??''),$this->auth->require($r,['SUPER_ADMIN']),$x):[]);
        $rt->add('POST','/api/super-admin/kyc/{customerId}/decision',fn(Request $r,$p)=>($x=$this->body($r))?$this->cam->decideKyc((int)$p['customerId'],(string)($x['decision']??''),(string)($x['note']??$x['remarks']??''),$this->auth->require($r,['SUPER_ADMIN']),$x):[]);
        $rt->add('GET','/api/superadmin/cam/accounts',fn(Request $r)=>$this->cam->accountQueue($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/accounts/{account_id}/decision',fn(Request $r,$p)=>($x=$this->body($r))?$this->cam->decideAccountRequest((int)$p['account_id'],(string)($x['decision']??''),(string)($x['note']??$x['remarks']??''),$this->auth->require($r,['SUPER_ADMIN']),$x):[]);
        $rt->add('POST','/api/super-admin/account-requests/{requestId}/decision',fn(Request $r,$p)=>($x=$this->body($r))?$this->cam->decideAccountRequest((int)$p['requestId'],(string)($x['decision']??''),(string)($x['note']??$x['remarks']??''),$this->auth->require($r,['SUPER_ADMIN']),$x):[]);
        $rt->add('POST','/api/superadmin/cam/accounts/{account_id}/number',fn(Request $r,$p)=>$this->cam->updateAccountNumber((int)$p['account_id'],(string)($this->body($r)['account_no']??''),$this->auth->require($r,['SUPER_ADMIN']),$this->body($r)));
        $rt->add('GET','/api/superadmin/cam/logins',fn(Request $r)=>$this->cam->logins($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/logins',fn(Request $r)=>$this->cam->createLogin((int)($this->body($r)['customer_id']??0),$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/logins/{user_id}/disable',fn(Request $r,$p)=>$this->cam->lockLogin((int)$p['user_id'],$this->auth->require($r,['SUPER_ADMIN']),(string)($this->body($r)['note']??'')));
        $rt->add('POST','/api/superadmin/cam/logins/{user_id}/lock',fn(Request $r,$p)=>$this->cam->lockLogin((int)$p['user_id'],$this->auth->require($r,['SUPER_ADMIN']),(string)($this->body($r)['note']??'')));
        $rt->add('POST','/api/superadmin/cam/logins/{user_id}/reset',fn(Request $r,$p)=>$this->cam->resetAccess((int)$p['user_id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/logins/{customer_id}/security',fn(Request $r,$p)=>$this->cam->securityLog((int)$p['customer_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        // Bank IEC onboarding: read-only CBS ERP register + independent operator-confirmed bank allocation.
        $rt->add('GET','/api/superadmin/iec/profile',fn(Request $r)=>$this->iec->profile($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/iec/profile',fn(Request $r)=>$this->iec->saveProfile($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/iec/virtual-accounts/{va_id}/bank-confirm',fn(Request $r,$a)=>$this->iec->confirmAllocation((int)$a['va_id'],$this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/iec/erp/virtual-accounts.csv',fn(Request $r)=>$this->iec->exportCsv($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/virtual-accounts',fn(Request $r)=>$this->cam->virtualAccounts($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/virtual-accounts',fn(Request $r)=>$this->cam->requestVirtual($this->body($r),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/virtual-accounts/{va_id}/approve',fn(Request $r,$p)=>$this->cam->approveVirtual((int)$p['va_id'],$this->auth->require($r,['SUPER_ADMIN']),$this->body($r)));
        $rt->add('POST','/api/super-admin/virtual-accounts/{requestId}/approve',fn(Request $r,$p)=>$this->cam->approveVirtual((int)$p['requestId'],$this->auth->require($r,['SUPER_ADMIN']),$this->body($r)));
        $rt->add('GET','/api/superadmin/cam/reconciliation',fn(Request $r)=>$this->cam->reconciliation($this->auth->require($r,['SUPER_ADMIN']),$r->query));
        $rt->add('POST','/api/superadmin/cam/reconciliation/{recon_id}/resolve',fn(Request $r,$p)=>$this->cam->resolveRecon((int)$p['recon_id'],(string)($this->body($r)['status']??'MATCHED'),(string)($this->body($r)['note']??''),$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('POST','/api/superadmin/cam/reconciliation/{recon_id}/retry',fn(Request $r,$p)=>$this->cam->retryRecon((int)$p['recon_id'],$this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/audit',fn(Request $r)=>$this->cam->auditTrail($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/lookup-customers',fn(Request $r)=>$this->cam->lookupCustomers($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/all-customers',fn(Request $r)=>$this->cam->allCustomers($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/superadmin/cam/all-accounts',fn(Request $r)=>$this->cam->allAccounts($this->auth->require($r,['SUPER_ADMIN'])));
        $rt->add('GET','/api/bank-transactions',fn(Request $r)=>$this->cam->reconciliation($this->auth->require($r,['SUPER_ADMIN']),$r->query));
        $rt->add('POST','/api/banks/{bank}/webhooks',fn(Request $r,$p)=>$this->bankCredits->ingest((string)$p['bank'],$r));
        $rt->add('GET','/api/admin/employee-roles',fn(Request $r)=>$this->employees->listRoles($this->admin($r,['ADMIN'],'staff','view'),true));
        $rt->add('GET','/api/admin/employees',fn(Request $r)=>$this->employees->listEmployees($this->admin($r,['ADMIN'],'staff','view')));
        $rt->add('POST','/api/admin/employees',fn(Request $r)=>$this->employees->createEmployee($this->body($r),$this->admin($r,['ADMIN'],'staff','create')));
        $rt->add('POST','/api/admin/employees/{user_id}/disable',fn(Request $r,$p)=>$this->employees->disableEmployee((int)$p['user_id'],$this->admin($r,['ADMIN'],'staff','edit')));

        $rt->add('GET','/api/customer/accounts',fn(Request $r)=>($u=$this->customer($r))?$this->accounts->customerAccounts((int)$u['customer_id']):[]);
        $rt->add('GET','/api/customer/loans',fn(Request $r)=>($u=$this->customer($r))?$this->loans->list($u,(int)$u['customer_id']):[]);
        $rt->add('POST','/api/customer/loans/{loan_id}/repay',function(Request $r,$p){$u=$this->customer($r);$x=$this->body($r);$l=$this->db->fetchOne("SELECT * FROM loans WHERE id=? AND customer_id=?",[(int)$p['loan_id'],$u['customer_id']]);$a=$this->db->fetchOne("SELECT * FROM accounts WHERE account_no=? AND customer_id=?",[(string)($x['from_account_no']??''),$u['customer_id']]);if(!$l||!$a)throw new HttpException(404,'Loan/account not found');return $this->loans->repay((int)$l['id'],Util::paise($x['amount']??0),'GL2000',$u,(int)$a['id'],'CUSTOMER_WEB');});
        $rt->add('GET','/api/customer/beneficiaries',fn(Request $r)=>($u=$this->customer($r))?$this->transfers->beneficiaries((int)$u['customer_id']):[]);
        $rt->add('POST','/api/customer/beneficiaries',fn(Request $r)=>($u=$this->customer($r))?$this->transfers->addBeneficiary($this->body($r),(int)$u['customer_id']):[]);
        $rt->add('POST','/api/customer/beneficiaries/{beneficiary_id}/verify',fn(Request $r,$p)=>($u=$this->customer($r))?$this->transfers->verifyBeneficiary((int)$p['beneficiary_id'],(int)$u['customer_id']):[]);
        $rt->add('DELETE','/api/customer/beneficiaries/{beneficiary_id}',fn(Request $r,$p)=>($u=$this->customer($r))?$this->transfers->disableBeneficiary((int)$p['beneficiary_id'],(int)$u['customer_id']):[]);
        $rt->add('GET','/api/customer/transfers',fn(Request $r)=>($u=$this->customer($r))?$this->transfers->listForCustomer((int)$u['customer_id']):[]);
        $rt->add('POST','/api/customer/transfers',fn(Request $r)=>($u=$this->customer($r))?$this->transfers->create($this->body($r),(int)$u['customer_id'],(string)($r->header('idempotency-key')??'')):[]);
        $rt->add('GET','/api/customer/upi/orders',fn(Request $r)=>($u=$this->customer($r))?$this->payments->customerOrders((int)$u['customer_id']):[]);
        $rt->add('POST','/api/customer/upi/sandbox/orders',fn(Request $r)=>($u=$this->customer($r))?$this->payments->createSandboxUpi($this->body($r),(int)$u['customer_id'],(string)($r->header('idempotency-key')??'')):[]);
        $rt->add('GET','/api/payments/orders/{order_ref}/status',function(Request $r,$p){$u=$this->auth->current($r);return $this->payments->status($p['order_ref'],$u['role']==='CUSTOMER'?(int)$u['customer_id']:null);});
        $rt->add('POST','/api/customer/mandates',function(Request $r){$u=$this->customer($r);$x=$this->body($r);$a=$this->db->fetchOne("SELECT id FROM accounts WHERE account_no=? AND customer_id=?",[$x['debit_account_no']??'',$u['customer_id']]);$l=$this->db->fetchOne("SELECT id FROM loans WHERE loan_account_no=? AND customer_id=?",[$x['loan_account_no']??'',$u['customer_id']]);if(!$a||!$l)throw new HttpException(404,'Account/loan not found');$id=$this->db->insert("INSERT INTO mandates(customer_id,debit_account_id,loan_id,amount_paise,frequency,authorized,status) VALUES(?,?,?,?,?,?,?)",[$u['customer_id'],$a['id'],$l['id'],Util::paise($x['amount']??0),strtoupper($x['frequency']??'MONTHLY'),(int)(bool)($x['authorized']??false),($x['authorized']??false)?'ACTIVE':'PENDING']);return ['mandate_id'=>$id,'status'=>($x['authorized']??false)?'ACTIVE':'PENDING'];});
        $rt->add('POST','/api/customer/profile-change',function(Request $r){$u=$this->customer($r);$x=$this->body($r);$field=(string)($x['field_name']??'');$allowed=['mobile','address','nominee'];if(!in_array($field,$allowed,true))throw new HttpException(400,'Unsupported profile field');$c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[$u['customer_id']]);$ref=Util::ref('CHG');$id=$this->db->insert("INSERT INTO customer_change_requests(change_ref,customer_id,field_name,old_value,new_value,status,requested_by,created_at) VALUES(?,?,?,?,?,'PENDING',?,NOW())",[$ref,$u['customer_id'],$field,$c[$field]??'',(string)($x['new_value']??''),$u['id']]);return ['id'=>$id,'change_ref'=>$ref,'status'=>'PENDING'];});
        $rt->add('GET','/api/customer/consolidated-statement.pdf',function(Request $r){$u=$this->customer($r);$lines=['Customer ID: '.$u['customer_id']];foreach($this->accounts->customerAccounts((int)$u['customer_id']) as $a)$lines[]='Account '.$a['account_no'].' '.$a['type'].' balance '.$a['balance'];foreach($this->loans->list($u,(int)$u['customer_id']) as $l)$lines[]='Loan '.$l['loan_account_no'].' status '.$l['status'].' outstanding '.$l['outstanding'];return new RawResponse(\Jayalakshmi\Core\SimplePdf::fromLines($lines,'JAYALAKSHMI CBS CONSOLIDATED STATEMENT'),'application/pdf',200,['Content-Disposition'=>'inline; filename="statement.pdf"']);});

        $rt->add('GET','/api/customer/profile',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->profile($u):[]);
        $rt->add('POST','/api/customer/security/limits',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->updateLimits($this->body($r),$u):[]);
        $rt->add('POST','/api/customer/security/tpin',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->setTpin($this->body($r),$u):[]);
        $rt->add('POST','/api/customer/security/tpin/verify',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->verifyTpin((string)($this->body($r)['tpin']??''),$u):[]);
        $rt->add('POST','/api/customer/security/otp/request',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->requestOtp($this->body($r),$u):[]);
        $rt->add('POST','/api/customer/security/otp/verify',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->verifyOtp($this->body($r),$u):[]);
        $rt->add('GET','/api/customer/notifications',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->notifications($u):[]);
        $rt->add('POST','/api/customer/notifications/{notification_id}/read',fn(Request $r,$p)=>($u=$this->customer($r))?$this->customerPortal->markNotification((int)$p['notification_id'],$u):[]);
        $rt->add('GET','/api/customer/complaints',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->tickets($u):[]);
        $rt->add('POST','/api/customer/complaints',fn(Request $r)=>($u=$this->customer($r))?$this->cms->createTicket($this->body($r),$u):[]);
        $rt->add('GET','/api/customer/cards',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->cards($u):[]);
        $rt->add('GET','/api/customer/cheques',fn(Request $r)=>($u=$this->customer($r))?$this->customerPortal->cheques($u):[]);

        $rt->add('GET','/api/collection/search-loan',fn(Request $r)=>$this->collection->search((string)($r->query['q']??''),$this->collector($r)));
        $rt->add('POST','/api/collection/collect',fn(Request $r)=>$this->collection->collect($this->body($r),$this->collector($r)));
        $rt->add('GET','/api/collection/pending',fn(Request $r)=>$this->collection->pending($this->collector($r),false));
        $rt->add('GET','/api/collection/visits',fn(Request $r)=>$this->collection->visits($this->collector($r)));
        $rt->add('POST','/api/collection/visits',fn(Request $r)=>$this->collection->recordVisit($this->body($r),$this->collector($r)));
        $rt->add('GET','/api/collection/overdue',fn(Request $r)=>$this->collection->overdue($this->collector($r)));
        $rt->add('GET','/api/collection/summary',fn(Request $r)=>$this->collection->summary($this->collector($r)));
        $rt->add('GET','/api/collection/devices',fn(Request $r)=>$this->collection->devices($this->collector($r)));
        $rt->add('POST','/api/collection/devices/{device_id}/bind',fn(Request $r,$p)=>$this->collection->bindDevice((int)$p['device_id'],$this->collector($r)));
        $rt->add('GET','/api/admin/collection-routes',fn(Request $r)=>$this->collection->adminRoutes($this->admin($r),isset($r->query['date'])?(string)$r->query['date']:null));
        $rt->add('POST','/api/admin/collection-routes',fn(Request $r)=>$this->collection->createRoute($this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('GET','/api/collection/routes',fn(Request $r)=>$this->collection->routes($this->collector($r),isset($r->query['date'])?(string)$r->query['date']:null));
        $rt->add('POST','/api/collection/collections/{collection_id}/acknowledge',fn(Request $r,$p)=>$this->collection->acknowledge((int)$p['collection_id'],$this->body($r),$this->collector($r)));
        $rt->add('POST','/api/collection/eod',fn(Request $r)=>$this->collection->eod($this->collector($r),(string)($this->body($r)['business_date']??Util::date())));

        $rt->add('GET','/api/receipts',fn(Request $r)=>$this->admin->receipts($this->auth->current($r)));
        $rt->add('GET','/api/receipts/{receipt_id}.pdf',function(Request $r,$p){$u=$this->auth->current($r);return new RawResponse($this->admin->receiptPdf((int)$p['receipt_id'],$u),'application/pdf',200,['Content-Disposition'=>'inline; filename="receipt.pdf"']);});

        $rt->add('GET','/api/cms/masters',fn(Request $r)=>$this->cms->masters(null,$this->admin($r)));
        $rt->add('GET','/api/cms/masters/{master_type}',fn(Request $r,$p)=>$this->cms->masters($p['master_type'],$this->admin($r)));
        $rt->add('POST','/api/cms/masters/{master_type}',fn(Request $r,$p)=>$this->cms->createMaster($p['master_type'],$this->body($r),$this->admin($r,['ADMIN'])));
        $rt->add('PATCH','/api/cms/masters/{master_type}/{item_id}',fn(Request $r,$p)=>$this->cms->updateMaster($p['master_type'],(int)$p['item_id'],$this->body($r),$this->admin($r,['ADMIN'])));
        $rt->add('GET','/api/cms/gl-master',fn(Request $r)=>$this->cms->glMaster(null,$this->admin($r)));
        $rt->add('POST','/api/cms/gl-master',fn(Request $r)=>$this->cms->glMaster($this->body($r),$this->admin($r,['ADMIN'])));
        foreach(['/api/cms/accounting/trial-balance','/api/admin/finance/trial-balance'] as $path)$rt->add('GET',$path,fn(Request $r)=>$this->cms->trialBalance($this->admin($r),isset($r->query['branch_id'])?(int)$r->query['branch_id']:null,isset($r->query['business_date'])?(string)$r->query['business_date']:null));
        $rt->add('GET','/api/cms/accounting/gl',fn(Request $r)=>$this->cms->trialBalance($this->admin($r),isset($r->query['branch_id'])?(int)$r->query['branch_id']:null,null));
        $rt->add('GET','/api/cms/vouchers',fn(Request $r)=>$this->cms->vouchers($this->admin($r),isset($r->query['status'])?(string)$r->query['status']:null));
        $rt->add('POST','/api/cms/vouchers',fn(Request $r)=>$this->cms->createVoucher($this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('POST','/api/cms/vouchers/{voucher_id}/approve',fn(Request $r,$p)=>$this->cms->approveVoucher((int)$p['voucher_id'],$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('POST','/api/cms/vouchers/{voucher_id}/cancel',fn(Request $r,$p)=>$this->cms->cancelVoucher((int)$p['voucher_id'],$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('POST','/api/cms/contra',fn(Request $r)=>$this->cms->contra($this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('GET','/api/cms/fund-transfers',fn(Request $r)=>$this->cms->fundTransfers($this->admin($r)));
        $rt->add('POST','/api/cms/fund-transfers',fn(Request $r)=>$this->cms->createFundTransfer($this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('POST','/api/cms/fund-transfers/{transfer_id}/approve',fn(Request $r,$p)=>$this->cms->approveFundTransfer((int)$p['transfer_id'],$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('GET','/api/cms/deposits',fn(Request $r)=>$this->cms->deposits($this->admin($r),isset($r->query['status'])?(string)$r->query['status']:null));
        $rt->add('POST','/api/cms/deposits',fn(Request $r)=>$this->cms->createDeposit($this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('POST','/api/cms/deposits/{deposit_id}/mature',fn(Request $r,$p)=>$this->cms->closeDeposit((int)$p['deposit_id'],'mature',$this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('POST','/api/cms/deposits/{deposit_id}/premature',fn(Request $r,$p)=>$this->cms->closeDeposit((int)$p['deposit_id'],'premature',$this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('GET','/api/cms/cheques',fn(Request $r)=>$this->cms->cheques($this->admin($r),isset($r->query['status'])?(string)$r->query['status']:null));
        $rt->add('POST','/api/cms/cheques',fn(Request $r)=>$this->cms->createCheque($this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        foreach(['approve','cancel','clear'] as $action)$rt->add('POST','/api/cms/cheques/{cheque_id}/'.$action,fn(Request $r,$p)=>$this->cms->decideCheque((int)$p['cheque_id'],$action,$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('GET','/api/cms/passbook/{account_no}',fn(Request $r,$p)=>$this->accounts->passbook($p['account_no'],$this->auth->current($r)));
        $rt->add('GET','/api/cms/tickets',fn(Request $r)=>$this->cms->tickets($this->auth->current($r)));
        $rt->add('POST','/api/cms/tickets',fn(Request $r)=>$this->cms->createTicket($this->body($r),$this->auth->current($r)));
        $rt->add('POST','/api/cms/tickets/{ticket_id}/update',fn(Request $r,$p)=>$this->cms->updateTicket((int)$p['ticket_id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('POST','/api/cms/change-password',fn(Request $r)=>($x=$this->body($r))?$this->admin->changePassword((string)($x['current_password']??''),(string)($x['new_password']??''),$this->auth->current($r)):[]);
        $rt->add('GET','/api/cms/print/voucher/{voucher_id}.pdf',fn(Request $r,$p)=>new RawResponse($this->cms->pdfFor('voucher',(int)$p['voucher_id'],$this->admin($r)),'application/pdf'));
        $rt->add('GET','/api/cms/print/share-certificate/{share_id}.pdf',fn(Request $r,$p)=>new RawResponse($this->cms->pdfFor('share',(int)$p['share_id'],$this->admin($r)),'application/pdf'));
        $rt->add('GET','/api/cms/print/scheme-certificate/{deposit_id}.pdf',fn(Request $r,$p)=>new RawResponse($this->cms->pdfFor('deposit',(int)$p['deposit_id'],$this->admin($r)),'application/pdf'));
        $rt->add('GET','/api/cms/close-day/precheck',fn(Request $r)=>$this->auditEod->snapshot((int)($r->query['branch_id']??$this->admin($r)['branch_id']),(string)($r->query['business_date']??Util::date())));
        $rt->add('POST','/api/cms/close-day',fn(Request $r)=>($u=$this->admin($r,['ADMIN','CHECKER']))?$this->auditEod->close((int)($this->body($r)['branch_id']??$u['branch_id']),(string)($this->body($r)['business_date']??Util::date()),$u):[]);

        $rt->add('GET','/api/cms/bulk-payments',fn(Request $r)=>$this->extended->bulkPayments($this->admin($r)));
        $rt->add('POST','/api/cms/bulk-payments',fn(Request $r)=>$this->extended->bulkPayments($this->admin($r,['ADMIN','STAFF']),$this->body($r)));
        $rt->add('POST','/api/cms/bulk-payments/{batch_id}/approve',fn(Request $r,$p)=>$this->extended->approveBulkPayment((int)$p['batch_id'],$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('GET','/api/cms/reports/collection',fn(Request $r)=>$this->extended->collectionReport($this->admin($r),$r->query));
        $rt->add('POST','/api/cms/pos/import/{device_id}',fn(Request $r,$p)=>$this->extended->posImport((int)$p['device_id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('GET','/api/cms/pos/export/{device_id}',fn(Request $r,$p)=>$this->extended->posExport((int)$p['device_id'],$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('GET','/api/admin/interest/rates',fn(Request $r)=>$this->extended->interestRates($this->admin($r)));
        $rt->add('POST','/api/admin/interest/rates',fn(Request $r)=>$this->extended->interestRates($this->admin($r,['ADMIN']),$this->body($r)));
        $rt->add('POST','/api/admin/interest/accrue-savings',fn(Request $r)=>$this->extended->accrueSavings($this->admin($r,['ADMIN']),$this->body($r)));
        $rt->add('POST','/api/admin/interest/post-savings',fn(Request $r)=>$this->extended->postSavings($this->admin($r,['ADMIN','CHECKER']),$this->body($r)));
        $rt->add('GET','/api/admin/recovery/cases',fn(Request $r)=>$this->extended->recoveryCases($this->admin($r)));
        $rt->add('POST','/api/admin/recovery/cases',fn(Request $r)=>$this->extended->recoveryCases($this->admin($r,['ADMIN','STAFF']),$this->body($r)));
        $rt->add('POST','/api/admin/recovery/cases/{case_id}/actions',fn(Request $r,$p)=>$this->extended->recoveryAction((int)$p['case_id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('GET','/api/admin/documents',fn(Request $r)=>$this->extended->documents($this->admin($r)));
        $rt->add('POST','/api/admin/documents',fn(Request $r)=>$this->extended->documents($this->admin($r,['ADMIN','STAFF']),$this->body($r)));
        $rt->add('GET','/api/admin/suspense',fn(Request $r)=>$this->extended->suspense($this->admin($r)));
        $rt->add('POST','/api/admin/suspense',fn(Request $r)=>$this->extended->suspense($this->admin($r,['ADMIN','STAFF']),$this->body($r)));
        $rt->add('POST','/api/admin/suspense/{suspense_id}/resolve',fn(Request $r,$p)=>$this->extended->resolveSuspense((int)$p['suspense_id'],$this->body($r),$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('GET','/api/admin/interbranch',fn(Request $r)=>$this->extended->interbranch($this->admin($r)));
        $rt->add('POST','/api/admin/interbranch',fn(Request $r)=>$this->extended->interbranch($this->admin($r,['ADMIN','STAFF']),$this->body($r)));
        $rt->add('POST','/api/admin/interbranch/{transfer_id}/approve',fn(Request $r,$p)=>$this->extended->approveInterbranch((int)$p['transfer_id'],$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('GET','/api/admin/finance/statements',fn(Request $r)=>$this->extended->financeStatements($this->admin($r,['ADMIN','AUDITOR','CHECKER']),$r->query));
        $rt->add('GET','/api/admin/liquidity',fn(Request $r)=>$this->extended->liquidity($this->admin($r,['ADMIN','AUDITOR','CHECKER']),$r->query));
        $rt->add('GET','/api/admin/data-export',fn(Request $r)=>$this->extended->dataExport($this->admin($r,['ADMIN','AUDITOR']),$r->query));

        $rt->add('GET','/api/admin/services/452/stats/coverage',fn(Request $r)=>($this->admin($r))?$this->svc452->stats():[]);
        $rt->add('GET','/api/admin/services/452',fn(Request $r)=>($this->admin($r))?$this->svc452->list(isset($r->query['q'])?(string)$r->query['q']:null):[]);
        $rt->add('GET','/api/admin/services/452/{service_id:path}/detail',fn(Request $r,$p)=>$this->svc452->detail($p['service_id'],$this->admin($r)));
        $rt->add('GET','/api/admin/services/452/{service_id:path}/report',fn(Request $r,$p)=>$this->svc452->report($p['service_id'],$r->query,$this->admin($r)));
        $rt->add('POST','/api/admin/services/452/{service_id:path}/run',fn(Request $r,$p)=>$this->svc452->run($p['service_id'],$this->body($r),$this->admin($r,['ADMIN','STAFF'])));
        $rt->add('POST','/api/admin/services/452/executions/{execution_id}/approve',fn(Request $r,$p)=>$this->svc452->approve((int)$p['execution_id'],(string)($this->body($r)['note']??''),$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('POST','/api/admin/services/452/executions/{execution_id}/reject',fn(Request $r,$p)=>$this->svc452->reject((int)$p['execution_id'],(string)($this->body($r)['note']??''),$this->admin($r,['ADMIN','CHECKER'])));
        $rt->add('GET','/api/admin/services/implementation-matrix',function(Request $r){$this->admin($r);return json_decode(file_get_contents($this->root.'/config/service_implementation_matrix.json'),true,512,JSON_THROW_ON_ERROR);});

        // ===== ZJMACS Virtual Account add-on (UAT, additive; not live-activated) =====
        // Favorite number is RESERVED locally only; a real bank CMS confirmation is required before ACTIVE.
        $rt->add('POST','/api/zjmacs/va/reserve',fn(Request $r)=>$this->zj(function() use($r){
            $u=$this->admin($r,['ADMIN','STAFF'],'accounts','create');$x=$this->body($r);
            $accountNo=trim((string)($x['account_no']??''));$favorite=trim((string)($x['favorite']??$x['favorite_number']??''));
            $acc=$this->zjGateway()->getAccount($accountNo);
            return $this->zjVa()->reserve((string)$acc['customer_id'],$accountNo,$favorite,$this->zjmacsActor($u),(bool)($x['allow_legacy_ids']??false));
        }));
        $rt->add('GET','/api/zjmacs/va/by-account',fn(Request $r)=>$this->zj(fn()=>($this->admin($r,['ADMIN','STAFF','CHECKER','AUDITOR'],'accounts','view'))?$this->zjVa()->findByAccount((string)($r->query['account_no']??'')):[]));
        $rt->add('POST','/api/zjmacs/va/{id}/request-bank',fn(Request $r,$p)=>$this->zj(function() use($r,$p){$u=$this->admin($r,['ADMIN'],'accounts','edit');$x=$this->body($r);$this->zjVa()->requestBankProvision((int)$p['id'],(string)($x['provider']??''),(string)($x['request_reference']??$x['reference']??''),$this->zjmacsActor($u));return ['status'=>'PENDING_BANK','va_id'=>(int)$p['id']];}));
        $rt->add('POST','/api/zjmacs/va/{id}/confirm-bank',fn(Request $r,$p)=>$this->zj(function() use($r,$p){$u=$this->admin($r,['CHECKER'],'accounts','approve');$x=$this->body($r);$this->zjVa()->confirmBankProvision((int)$p['id'],(string)($x['bank_reference']??$x['bank_confirmation_ref']??''),$this->zjmacsActor($u));return ['status'=>'ACTIVE','va_id'=>(int)$p['id']];}));
        // Cyber-complaint / police hold — account-scoped CBS ledger only (never the bank mother account).
        // COMPLIANCE is not a native CBS role, so these are restricted to SUPER_ADMIN for UAT.
        $rt->add('POST','/api/zjmacs/holds',fn(Request $r)=>$this->zj(function() use($r){$u=$this->auth->require($r,['SUPER_ADMIN']);$x=$this->body($r);$id=$this->zjHolds()->place((string)($x['account_no']??''),(string)($x['case_reference']??''),(string)($x['issuing_authority']??''),(string)($x['document_reference']??''),(string)($x['direction_date']??Util::date()),strtoupper((string)($x['kind']??'FULL_DEBIT')),isset($x['amount'])&&$x['amount']!==''?(string)$x['amount']:null,$this->zjmacsActor($u));return ['hold_id'=>$id,'status'=>'ACTIVE'];}));
        $rt->add('POST','/api/zjmacs/holds/{id}/request-release',fn(Request $r,$p)=>$this->zj(function() use($r,$p){$u=$this->auth->require($r,['SUPER_ADMIN']);$this->zjHolds()->requestRelease((int)$p['id'],(string)($this->body($r)['release_document']??''),$this->zjmacsActor($u));return ['hold_id'=>(int)$p['id'],'status'=>'RELEASE_PENDING'];}));
        $rt->add('POST','/api/zjmacs/holds/{id}/approve-release',fn(Request $r,$p)=>$this->zj(function() use($r,$p){$u=$this->auth->require($r,['SUPER_ADMIN']);$this->zjHolds()->approveRelease((int)$p['id'],$this->zjmacsActor($u));return ['hold_id'=>(int)$p['id'],'status'=>'RELEASED'];}));
        // Legal disclosure (police export): case-scoped draft -> different SUPER_ADMIN authorizes -> export.
        $rt->add('POST','/api/zjmacs/legal/disclosures',fn(Request $r)=>$this->zj(function() use($r){$u=$this->auth->require($r,['SUPER_ADMIN']);$x=$this->body($r);$id=$this->zjStatements()->draftLegalDisclosure((string)($x['account_no']??''),(string)($x['case_reference']??''),(string)($x['request_reference']??''),(string)($x['issuing_authority']??''),(string)($x['legal_basis']??''),(string)($x['from']??''),(string)($x['to']??''),$this->zjmacsActor($u));return ['disclosure_id'=>$id,'status'=>'DRAFT'];}));
        $rt->add('POST','/api/zjmacs/legal/disclosures/{id}/approve',fn(Request $r,$p)=>$this->zj(function() use($r,$p){$u=$this->auth->require($r,['SUPER_ADMIN']);$this->zjStatements()->approveLegalDisclosure((int)$p['id'],$this->zjmacsActor($u));return ['disclosure_id'=>(int)$p['id'],'status'=>'AUTHORIZED'];}));
        $rt->add('GET','/api/zjmacs/legal/disclosures/{id}/statement',fn(Request $r,$p)=>$this->zj(fn()=>$this->zjStatements()->authorizedCaseStatement((int)$p['id'],$this->zjmacsActor($this->auth->require($r,['SUPER_ADMIN'])))));
        // Audit trail (append-only). Optional ?account_no= filter; newest first.
        $rt->add('GET','/api/zjmacs/audit',fn(Request $r)=>$this->zj(function() use($r){$this->auth->require($r,['SUPER_ADMIN']);$acc=trim((string)($r->query['account_no']??''));$sql="SELECT id,event_type,account_ref,actor_id,actor_role,event_data_json,occurred_at FROM zjmacs_audit_events";$pr=[];if($acc!==''){$sql.=" WHERE account_ref=?";$pr[]=$acc;}$sql.=" ORDER BY id DESC LIMIT 200";$rows=$this->db->fetchAll($sql,$pr);foreach($rows as &$x)$x['event_data']=json_decode((string)$x['event_data_json'],true);return ['events'=>$rows];}));
        // SMS Alerts queue (Patch Works 2): list queued/sent alerts + requeue a failed one. Mobile is masked.
        $rt->add('GET','/api/superadmin/sms/alerts',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);
            $status=strtoupper(trim((string)($r->query['status']??'')));$pr=[];$where="WHERE channel='SMS'";if($status!==''){$where.=" AND status=?";$pr[]=$status;}
            $summary=$this->db->fetchAll("SELECT status,COUNT(*) n FROM notification_queue WHERE channel='SMS' GROUP BY status");
            $rows=$this->db->fetchAll("SELECT id,customer_id,template_code,target,message,status,attempt_count,last_error,provider_reference,created_at,updated_at FROM notification_queue $where ORDER BY id DESC LIMIT 200",$pr);
            foreach($rows as &$x){$t=(string)$x['target'];$x['target']=$t===''?'':('XXXXXX'.substr(preg_replace('/\D/','',$t)??'',-4));}
            $sendOn=\Jayalakshmi\Core\Env::bool('SMS_SEND_ENABLED',false);$enqOn=\Jayalakshmi\Core\Env::bool('SMS_ALERTS_ENABLED',false);
            return ['summary'=>$summary,'alerts'=>$rows,'enqueue_enabled'=>$enqOn,'send_enabled'=>$sendOn];});
        $rt->add('POST','/api/superadmin/sms/alerts/{id}/requeue',function(Request $r,$p){$this->auth->require($r,['SUPER_ADMIN']);
            $n=$this->db->execute("UPDATE notification_queue SET status='QUEUED',next_attempt_at=NULL,last_error=NULL,updated_at=NOW() WHERE id=? AND channel='SMS' AND status IN ('REVIEW','REJECTED','CONFIG_BLOCKED','EXPIRED','FAILED')",[(int)$p['id']]);
            if($n!==1)throw new HttpException(409,'Only a failed/review SMS alert can be requeued');return ['id'=>(int)$p['id'],'status'=>'QUEUED'];});
        // Send currently-queued SMS now (same logic as bin/sms_worker.php) so it can be tested from the dashboard.
        $rt->add('POST','/api/superadmin/sms/send-now',function(Request $r){$this->auth->require($r,['SUPER_ADMIN']);
            if(!Env::bool('SMS_SEND_ENABLED',false))throw new HttpException(409,'SMS sending is disabled (SMS_SEND_ENABLED=0)');
            if(!\Jayalakshmi\Domain\SmsGateway::configCheck()['valid'])throw new HttpException(409,'SMS gateway is not fully configured');
            $gateway=new \Jayalakshmi\Domain\SmsGateway();$ok=0;$review=0;$rejected=0;$blocked=0;
            $rows=$this->db->fetchAll("SELECT id FROM notification_queue WHERE channel='SMS' AND status='QUEUED' AND (next_attempt_at IS NULL OR next_attempt_at<=NOW()) ORDER BY id LIMIT 25");
            foreach($rows as $row){$id=(int)$row['id'];
                if($this->db->execute("UPDATE notification_queue SET status='SENDING',attempt_count=attempt_count+1,updated_at=NOW() WHERE id=? AND channel='SMS' AND status='QUEUED'",[$id])!==1)continue;
                $n=$this->db->fetchOne('SELECT template_code,event_key,target,message FROM notification_queue WHERE id=?',[$id]);
                $code=(string)($n['template_code']??'');$state='REVIEW';$ref='';$http=0;
                try{ if(!in_array($code,\Jayalakshmi\Domain\SmsAlertPolicy::CODES,true) || \Jayalakshmi\Domain\SmsGateway::templateId($code)===''){$state='CONFIG_BLOCKED';}
                    else{$res=$gateway->send((string)$n['target'],(string)$n['message'],$code,(string)($n['event_key']??('LEGACY-'.$id)));$state=$res['state'];$http=$res['http'];$ref=$res['reference']??'';} }
                catch(\Throwable){$state='REVIEW';}
                $this->db->execute("UPDATE notification_queue SET status=?,provider_reference=?,last_error=?,updated_at=NOW() WHERE id=? AND status='SENDING'",[$state,$ref?:null,$state==='ACCEPTED'?null:$state,$id]);
                $this->db->execute('INSERT INTO sms_delivery_attempts(notification_id,status,http_status) VALUES(?,?,?)',[$id,$state,$http]);
                if($state==='ACCEPTED')$ok++;elseif($state==='REVIEW')$review++;elseif($state==='REJECTED')$rejected++;else$blocked++;}
            return ['processed'=>count($rows),'accepted'=>$ok,'review'=>$review,'rejected'=>$rejected,'blocked'=>$blocked];});
        // Owner statement / passbook (staff branch-scoped OR the owning customer). JSON, printable HTML, or PDF.
        $rt->add('GET','/api/zjmacs/statement',fn(Request $r)=>$this->zj(fn()=>$this->zjStatements()->customerStatement((string)($r->query['account_no']??''),(string)($r->query['from']??''),(string)($r->query['to']??''),$this->zjmacsActor($this->auth->current($r)))));
        $rt->add('GET','/api/customer/zjmacs/statement',fn(Request $r)=>$this->zj(fn()=>$this->zjStatements()->customerStatement((string)($r->query['account_no']??''),(string)($r->query['from']??''),(string)($r->query['to']??''),$this->zjmacsActor($this->customer($r)))));
        foreach(['/api/zjmacs/passbook.html','/api/customer/zjmacs/passbook.html'] as $path)$rt->add('GET',$path,fn(Request $r)=>$this->zj(function() use($r,$path){$u=str_starts_with($path,'/api/customer')?$this->customer($r):$this->auth->current($r);$data=$this->zjStatements()->customerStatement((string)($r->query['account_no']??''),(string)($r->query['from']??''),(string)($r->query['to']??''),$this->zjmacsActor($u));return new RawResponse(\Jayalakshmi\Zjmacs\StatementRenderer::html($data,true),'text/html; charset=utf-8',200,['Cache-Control'=>'private, no-store']);}));
        foreach(['/api/zjmacs/statement.pdf','/api/customer/zjmacs/statement.pdf'] as $path)$rt->add('GET',$path,fn(Request $r)=>$this->zj(function() use($r,$path){$u=str_starts_with($path,'/api/customer')?$this->customer($r):$this->auth->current($r);$passbook=(string)($r->query['format']??'')==='passbook';$data=$this->zjStatements()->customerStatement((string)($r->query['account_no']??''),(string)($r->query['from']??''),(string)($r->query['to']??''),$this->zjmacsActor($u));if(!class_exists(\Mpdf\Mpdf::class))throw new HttpException(503,'PDF engine not installed on this host (composer require mpdf/mpdf). Use passbook.html for browser printing.');return new RawResponse(\Jayalakshmi\Zjmacs\PdfDocument::bytes($data,$passbook),'application/pdf',200,['Content-Disposition'=>'inline; filename="zjmacs-statement.pdf"','Cache-Control'=>'private, no-store']);}));

        // V5 compatibility workflow surfaces. Dedicated routes above always take precedence.
        foreach(['GET','POST','PATCH','DELETE'] as $m){$rt->add($m,'/api/admin/{tail:path}',fn(Request $r)=>$this->compat->handle($r->method,$r->path,$r->method==='GET'?$r->query:$this->body($r),$this->admin($r)));$rt->add($m,'/api/cms/{tail:path}',fn(Request $r)=>$this->compat->handle($r->method,$r->path,$r->method==='GET'?$r->query:$this->body($r),$this->admin($r)));}
    }
}
