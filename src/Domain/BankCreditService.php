<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException,Request};
final class BankCreditService {
    public function __construct(private Database $db){}

    public function ingest(string $bankCode,Request $r): array {
        $raw=$r->raw();
        $sig=(string)($r->header('x-bank-signature')??$r->header('x-signature')??'');
        $internal=(string)($r->header('x-internal-provider-key')??'');
        $adapter=BankAdapterRegistry::active();
        $ok=$adapter->verifyWebhook($raw,$sig,$r->headers);
        $key=(string)(Env::get('INTERNAL_PROVIDER_KEY','')??'');
        if(!$ok && !($key!=='' && $internal!=='' && hash_equals($key,$internal))){
            throw new HttpException(401,'BANK_WEBHOOK_UNAUTHENTICATED');
        }
        $x=$r->json();
        $eventId=trim((string)($x['bank_transaction_id']??$x['event_id']??$x['utr']??$x['rrn']??''));
        $utr=trim((string)($x['utr']??$x['rrn']??$eventId));
        $va=trim((string)($x['virtual_account']??$x['va_number']??$x['virtual_account_number']??''));
        $amount=Util::paise($x['amount']??0);
        $creditStatus=strtoupper((string)($x['credit_status']??$x['status']??''));
        if($eventId==='') throw new HttpException(400,'Bank transaction identity required');
        $provider=strtoupper($bankCode!==''?$bankCode:$adapter->code());

        $existing=$this->db->fetchOne("SELECT * FROM webhook_receipts WHERE provider=? AND event_id=?",[$provider,$eventId]);
        if($existing) return ['status'=>$existing['status'],'event_id'=>$eventId,'idempotent_replay'=>true];

        try{
            $this->db->insert("INSERT INTO webhook_receipts(provider,event_id,signature_hash,payload_hash,status,created_at) VALUES(?,?,?,?, 'RECEIVED',NOW())",[$provider,$eventId,hash('sha256',$sig.$raw),hash('sha256',$raw)]);
        }catch(\Throwable){
            $again=$this->db->fetchOne("SELECT * FROM webhook_receipts WHERE provider=? AND event_id=?",[$provider,$eventId]);
            if($again) return ['status'=>$again['status'],'event_id'=>$eventId,'idempotent_replay'=>true];
            throw new HttpException(409,'Duplicate bank event');
        }

        if($amount<=0 || $va===''){
            $this->recon(null,$eventId,$utr,$amount,$va,'EXCEPTION','INVALID_PAYLOAD',$x);
            $this->mark($provider,$eventId,'EXCEPTION');
            return ['status'=>'EXCEPTION','reason'=>'INVALID_PAYLOAD','event_id'=>$eventId];
        }
        if(!in_array($creditStatus,['CREDIT','CREDITED','SUCCESS','CONFIRMED','SETTLED','POSTED','VERIFIED'],true)){
            $this->recon(null,$eventId,$utr,$amount,$va,'PENDING','PENDING_VERIFICATION',$x);
            $this->mark($provider,$eventId,'PENDING_VERIFICATION');
            return ['status'=>'PENDING_VERIFICATION','event_id'=>$eventId];
        }

        $result=$this->db->transaction(function()use($provider,$eventId,$utr,$va,$amount,$x){
            $dupKey='VACR:'.$provider.':'.$eventId;
            $posted=$this->db->fetchOne("SELECT reference FROM journal_entries WHERE idempotency_key=? LIMIT 1",[$dupKey]);
            if($posted){
                $this->mark($provider,$eventId,'POSTED');
                return ['status'=>'POSTED','event_id'=>$eventId,'idempotent_replay'=>true,'reference'=>$posted['reference']];
            }
            $map=$this->db->fetchOne("SELECT * FROM virtual_account_mappings WHERE virtual_account_number=? AND status='ACTIVE' FOR UPDATE",[$va]);
            // IEC bank brochure supplies no signed webhook contract; do not auto-post IEC
            // ledger credits through the generic JSON receiver or an internal test key.
            if($map && $map['bank_code']==='INDUSIND_IEC'){
                $this->recon((int)$map['branch_id'],$eventId,$utr,$amount,$va,'EXCEPTION','IEC_BANK_VERIFICATION_NOT_CONFIGURED',$x,(int)$map['account_id']);
                $this->mark($provider,$eventId,'EXCEPTION');
                return ['status'=>'EXCEPTION','reason'=>'IEC_BANK_VERIFICATION_NOT_CONFIGURED','event_id'=>$eventId];
            }
            if(!$map){
                $this->recon(null,$eventId,$utr,$amount,$va,'EXCEPTION','UNKNOWN_VA',$x);
                $this->mark($provider,$eventId,'EXCEPTION');
                return ['status'=>'EXCEPTION','reason'=>'UNKNOWN_VA','event_id'=>$eventId];
            }
            $a=$this->db->fetchOne("SELECT * FROM accounts WHERE id=? FOR UPDATE",[(int)$map['account_id']]);
            if(!$a || $a['status']!=='ACTIVE'){
                $this->recon((int)$map['branch_id'],$eventId,$utr,$amount,$va,'EXCEPTION','ACCOUNT_INACTIVE',$x);
                $this->mark($provider,$eventId,'EXCEPTION');
                return ['status'=>'EXCEPTION','reason'=>'ACCOUNT_INACTIVE','event_id'=>$eventId];
            }
            try{CmsAccounting::assertIncoming($this->db,$a);}catch(HttpException $blocked){
                if($blocked->getMessage()!=='ACCOUNT_FULL_HOLD_INCOMING_REVIEW')throw $blocked;
                $this->recon((int)$a['branch_id'],$eventId,$utr,$amount,$va,'EXCEPTION','ACCOUNT_FULL_HOLD_MANUAL_BANK_REVIEW',$x,(int)$a['id']);
                $this->mark($provider,$eventId,'EXCEPTION');
                return ['status'=>'EXCEPTION','reason'=>'ACCOUNT_FULL_HOLD_MANUAL_BANK_REVIEW','event_id'=>$eventId];
            }
            $this->db->execute("UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?",[$amount,(int)$a['id']]);
            $ref=Util::ref('VACR');
            $ledger=new LedgerService($this->db);
            $ledger->ensureGl('GL1300','Bank Clearing','ASSET');
            $ledger->post('Verified bank VA credit',[['gl_code'=>'GL1300','side'=>'DR','amount_paise'=>$amount],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$amount,'account_id'=>(int)$a['id']]],$ref,(int)$a['branch_id'],'BANK_VA',$dupKey);
            $receipt=(new ReceiptService($this->db))->create((int)$a['customer_id'],'BANK_VA_CREDIT',$amount,$ref,'BANK');
            $this->recon((int)$a['branch_id'],$eventId,$utr,$amount,$va,'POSTED','POSTED',$x,(int)$a['id']);
            $this->mark($provider,$eventId,'POSTED');
            (new AuditService($this->db))->add(null,'BANK_CREDIT_VERIFIED','VIRTUAL_ACCOUNT',(int)$map['id'],['event_id'=>$eventId,'utr'=>$utr,'amount_paise'=>$amount,'account_id'=>(int)$a['id'],'customer_id'=>(int)$a['customer_id'],'new_status'=>'POSTED']);
            (new AuditService($this->db))->add(null,'LEDGER_POSTED','ACCOUNT',(int)$a['id'],['reference'=>$ref,'event_id'=>$eventId]);
            return ['status'=>'POSTED','event_id'=>$eventId,'reference'=>$ref,'receipt'=>$receipt,'account_no'=>$a['account_no']];
        });
        if(($result['status']??'')==='POSTED' && empty($result['idempotent_replay'])){
            $a=$this->db->fetchOne('SELECT id FROM accounts WHERE account_no=?',[$result['account_no']]);
            if($a){try{(new CmsAccounting($this->db))->recover((int)$a['id']);}catch(\Throwable $e){try{(new AuditService($this->db))->add(null,'RECOVERY_REVIEW','ACCOUNT',(int)$a['id'],['error'=>$e->getMessage()]);}catch(\Throwable $ignore){error_log('Bank credit recovery review audit unavailable');}}}
        }
        return $result;
    }

    private function mark(string $provider,string $eventId,string $status): void {
        $this->db->execute("UPDATE webhook_receipts SET status=? WHERE provider=? AND event_id=?",[$status,$provider,$eventId]);
    }

    private function recon(?int $branchId,string $eventId,string $utr,int $amount,string $va,string $status,string $note,array $x,?int $accountId=null): void {
        $ref=Util::ref('RECON');
        $notes=substr($note.' | VA '.$va.' | '.json_encode(['account_id'=>$accountId,'payer'=>$x['payer']??null],JSON_UNESCAPED_UNICODE),0,500);
        $this->db->execute("INSERT INTO reconciliation_items(recon_ref,branch_id,source,source_reference,amount_paise,external_status,ledger_status,status,notes,created_at) VALUES(?,?,'BANK_VA',?,?,?,?,?,?,NOW())",[$ref,$branchId,$utr!==''?$utr:$eventId,$amount,$status,$status==='POSTED'?'POSTED':'NOT_POSTED',$status,$notes]);
    }
}
