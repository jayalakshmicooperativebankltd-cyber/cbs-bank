<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;

use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\Env;

/**
 * Online platform charge = verified provider charge + 10% (markup_bps), once per successful provider payment.
 * Ordinary online services stay at INR 0: a rule must be enabled per service AND the provider must report a fee > 0.
 * Modes (env ONLINE_PLATFORM_FEE_MODE): off (default, no effect) | shadow (records the computed charge only) | live (debits the account).
 * Failed / pending / uncaptured payments are never charged; a refunded payment reverses its charge.
 * The charge is a SEPARATE ledger entry after the normal credit, so the existing collection posting is untouched.
 */
final class OnlinePlatformFee {
    public static function mode(): string {
        $m=strtolower((string)(Env::get('ONLINE_PLATFORM_FEE_MODE')??'off'));
        return in_array($m,['shadow','live'],true)?$m:'off';
    }

    /** Pure decision from the provider's own payment record. */
    public static function plan(array $payment,int $expectedAmountPaise,int $markupBps): array {
        $fee=$payment['fee']??null;
        if(($payment['status']??'')!=='captured')return ['outcome'=>'SKIP_NOT_CAPTURED','provider_fee_paise'=>0,'charge_paise'=>0];
        if(!isset($payment['amount'])||(int)$payment['amount']!==$expectedAmountPaise)return ['outcome'=>'SKIP_AMOUNT_MISMATCH','provider_fee_paise'=>0,'charge_paise'=>0];
        if(!is_int($fee)||$fee<0)return ['outcome'=>'SKIP_FEE_UNVERIFIED','provider_fee_paise'=>0,'charge_paise'=>0];
        if($fee===0)return ['outcome'=>'SKIP_ZERO_FEE','provider_fee_paise'=>0,'charge_paise'=>0];
        return ['outcome'=>'CHARGE','provider_fee_paise'=>$fee,'charge_paise'=>CbsChargeCalculator::onlinePlatformCharge($fee,$markupBps)];
    }

    /** Called after a verified payment has been posted. Never throws: the collection posting must not be affected. */
    public static function afterVerifiedPayment(Database $db,string $service,string $paymentId,string $targetType,int $targetId,int $amountPaise,?RazorpayLinkApi $api=null): void {
        try{
            if(self::mode()==='off'||$paymentId===''||!in_array($targetType,['SAVINGS','CURRENT'],true))return;
            $rule=$db->fetchOne('SELECT * FROM cbs_online_platform_rules WHERE service_code=? AND enabled=1',[$service]);
            if(!$rule)return;
            $a=$db->fetchOne('SELECT id,customer_id,branch_id FROM accounts WHERE id=?',[$targetId]);
            if(!$a)return;
            $db->execute("INSERT IGNORE INTO cbs_online_platform_fees(service_code,provider_payment_id,account_id,customer_id,branch_id,payment_paise,status,attempts,created_at,updated_at) VALUES(?,?,?,?,?,?,'PENDING',0,NOW(),NOW())",[$service,$paymentId,$targetId,$a['customer_id'],$a['branch_id'],$amountPaise]);
            self::settle($db,$paymentId,$api);
        }catch(\Throwable $e){error_log('ONLINE_PLATFORM_FEE: '.get_class($e).' '.$e->getMessage());}
    }

    /** Settles one PENDING row: verify with the provider, then (live) post once. Safe to call repeatedly. */
    public static function settle(Database $db,string $paymentId,?RazorpayLinkApi $api=null): string {
        $mode=self::mode();if($mode==='off')return 'OFF';
        $row=$db->fetchOne("SELECT * FROM cbs_online_platform_fees WHERE provider_payment_id=? AND status='PENDING'",[$paymentId]);
        if(!$row)return 'NOTHING_PENDING';
        $rule=$db->fetchOne('SELECT * FROM cbs_online_platform_rules WHERE service_code=? AND enabled=1',[$row['service_code']]);
        if(!$rule)return 'RULE_DISABLED';
        $db->execute('UPDATE cbs_online_platform_fees SET attempts=attempts+1,updated_at=NOW() WHERE id=?',[$row['id']]); // outside any lock; network call follows
        $payment=($api??new RazorpayLinkApi())->fetchPayment($paymentId);
        $plan=self::plan($payment,(int)$row['payment_paise'],(int)$rule['markup_bps']);
        if($plan['outcome']!=='CHARGE'){
            $status=$plan['outcome']==='SKIP_NOT_CAPTURED'||$plan['outcome']==='SKIP_FEE_UNVERIFIED'?'PENDING':'SKIPPED';
            $db->execute('UPDATE cbs_online_platform_fees SET status=?,reason=?,provider_fee_paise=?,updated_at=NOW() WHERE id=? AND status=\'PENDING\'',[$status,$plan['outcome'],$plan['provider_fee_paise'],$row['id']]);
            return $plan['outcome'];
        }
        if($mode==='shadow'){
            $db->execute("UPDATE cbs_online_platform_fees SET reason='SHADOW_WOULD_CHARGE',provider_fee_paise=?,charge_paise=?,updated_at=NOW() WHERE id=?",[$plan['provider_fee_paise'],$plan['charge_paise'],$row['id']]);
            return 'SHADOW';
        }
        return $db->transaction(function()use($db,$row,$plan){
            $f=$db->fetchOne('SELECT * FROM cbs_online_platform_fees WHERE id=? FOR UPDATE',[$row['id']]);
            if(!$f||$f['status']!=='PENDING')return 'ALREADY_SETTLED';
            $a=$db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$f['account_id']]);
            $charge=(int)$plan['charge_paise'];
            if(!$a||$a['status']!=='ACTIVE'||(int)$a['balance_paise']<$charge)return 'RETRY_LATER';
            try{CmsAccounting::assertDebit($db,$a,$charge);}catch(\Throwable){return 'RETRY_LATER';} // holds respected; never overdraw
            $ledger=new LedgerService($db);$ledger->ensureGl('GL4157','Online Platform Charge Income','INCOME');
            $ref=Util::ref('OPF');
            $db->execute('UPDATE accounts SET balance_paise=balance_paise-? WHERE id=?',[$charge,$a['id']]);
            $ledger->post('Online platform charge (provider charge + markup)',[['gl_code'=>'GL2000','side'=>'DR','amount_paise'=>$charge,'account_id'=>(int)$a['id']],['gl_code'=>'GL4157','side'=>'CR','amount_paise'=>$charge]],$ref,(int)$a['branch_id'],'ONLINE_PLATFORM_FEE','OPF:'.$f['provider_payment_id']);
            $db->execute("UPDATE cbs_online_platform_fees SET status='POSTED',reason=NULL,provider_fee_paise=?,charge_paise=?,ledger_reference=?,updated_at=NOW() WHERE id=?",[$plan['provider_fee_paise'],$charge,$ref,$f['id']]);
            (new SmsAlertService($db))->queue((int)$a['customer_id'],'PLATFORM_FEE:'.$f['provider_payment_id'],'PLATFORM_FEE_DEBIT',['amount_paise'=>$charge,'account'=>$a['account_no'],'ref'=>$f['provider_payment_id']]);
            return 'POSTED';
        });
    }

    /** Provider refund/reversal: give the charge back once. */
    public static function reverse(Database $db,string $paymentId,string $reason): string {
        if(self::mode()!=='live')return 'NOT_LIVE';
        return $db->transaction(function()use($db,$paymentId,$reason){
            $f=$db->fetchOne('SELECT * FROM cbs_online_platform_fees WHERE provider_payment_id=? FOR UPDATE',[$paymentId]);
            if(!$f)return 'UNKNOWN_PAYMENT';
            if($f['status']==='PENDING'){$db->execute("UPDATE cbs_online_platform_fees SET status='SKIPPED',reason='PAYMENT_REVERSED',updated_at=NOW() WHERE id=?",[$f['id']]);return 'CANCELLED_PENDING';}
            if($f['status']!=='POSTED')return 'NOT_POSTED';
            $a=$db->fetchOne('SELECT * FROM accounts WHERE id=? FOR UPDATE',[$f['account_id']]);
            if(!$a)return 'ACCOUNT_MISSING';
            $charge=(int)$f['charge_paise'];$ref=Util::ref('OPFREV');
            $db->execute('UPDATE accounts SET balance_paise=balance_paise+? WHERE id=?',[$charge,$a['id']]);
            (new LedgerService($db))->post('Online platform charge reversed: '.substr($reason,0,60),[['gl_code'=>'GL4157','side'=>'DR','amount_paise'=>$charge],['gl_code'=>'GL2000','side'=>'CR','amount_paise'=>$charge,'account_id'=>(int)$a['id']]],$ref,(int)$a['branch_id'],'ONLINE_PLATFORM_FEE','OPFREV:'.$paymentId);
            $db->execute("UPDATE cbs_online_platform_fees SET status='REVERSED',reason=?,reversal_reference=?,updated_at=NOW() WHERE id=?",[substr($reason,0,40),$ref,$f['id']]);
            return 'REVERSED';
        });
    }
}
