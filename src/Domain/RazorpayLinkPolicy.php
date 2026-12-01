<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\HttpException;

/** Pure validation shared by Payment Link creation, webhook and tests. */
final class RazorpayLinkPolicy {
    public static function amountPaise(mixed $rupees): int {
        if (!is_string($rupees) && !is_int($rupees) && !is_float($rupees)) throw new HttpException(400,'Amount is required');
        $raw=trim((string)$rupees);
        if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,2})?$/D',$raw)) throw new HttpException(400,'Enter a positive INR amount with at most two decimals');
        [$whole,$fraction]=array_pad(explode('.',$raw,2),2,'');
        $paise=(int)$whole*100+(int)str_pad($fraction,2,'0');
        if($paise<100) throw new HttpException(400,'Minimum collection amount is INR 1');
        return $paise;
    }
    public static function validSignature(string $raw,string $provided,string $secret): bool {
        if($secret===''||!preg_match('/^[a-f0-9]{64}$/iD',$provided)) return false;
        return hash_equals(hash_hmac('sha256',$raw,$secret),strtolower($provided));
    }
    public static function createPayload(int $amount,string $ref,string $contact,string $name,string $purpose): array {
        if($amount<100||!preg_match('/^[A-Za-z0-9_-]{8,40}$/D',$ref)) throw new HttpException(400,'Invalid payment link request');
        if(!preg_match('/^91[6-9]\d{9}$/D',$contact)) throw new HttpException(409,'Valid Indian mobile number required');
        return [
            'amount'=>$amount,'currency'=>'INR','accept_partial'=>false,
            'reference_id'=>$ref,'description'=>'Jayalakshmi Society - '.$purpose,
            'customer'=>['name'=>(function_exists('mb_substr')?mb_substr($name,0,50):substr($name,0,50)),'contact'=>'+'.$contact],
            'notify'=>['sms'=>true,'email'=>false], 'reminder_enable'=>false,
            'notes'=>['cbs_reference'=>$ref,'customer_name'=>(function_exists('mb_substr')?mb_substr($name,0,100):substr($name,0,100)),'purpose'=>substr($purpose,0,120)],
        ];
    }
    public static function paidEvent(array $body): ?array {
        if(strtolower(trim((string)($body['event']??'')))!=='payment_link.paid') return null;
        $link=$body['payload']['payment_link']['entity']??null;
        if(!is_array($link)) throw new HttpException(422,'Missing payment_link entity');
        $payment=$body['payload']['payment']['entity']??null;
        $id=trim((string)($link['id']??''));$ref=trim((string)($link['reference_id']??''));
        $amount=(int)($link['amount']??0);$paid=(int)($link['amount_paid']??0);
        if($id===''||$ref===''||$amount<100) throw new HttpException(422,'Invalid link identity or amount');
        if(strtolower((string)($link['status']??''))!=='paid' || strtoupper((string)($link['currency']??''))!=='INR'||$paid!==$amount)
            throw new HttpException(422,'Payment link not fully paid in INR');
        $paymentId='';
        if(is_array($payment)) {
            if(strtolower((string)($payment['status']??''))!=='captured' || (int)($payment['amount']??-1)!==$paid)
                throw new HttpException(422,'Payment not captured or amount mismatch');
            $paymentId=trim((string)($payment['id']??''));
            if($paymentId==='')throw new HttpException(422,'Payment ID missing');
        }
        return ['link_id'=>$id,'reference_id'=>$ref,'amount_paise'=>$paid,'payment_id'=>$paymentId,'payment'=>is_array($payment)?$payment:null];
    }
    public static function sameLink(array $event,array $row): bool {
        return hash_equals((string)($row['provider_link_id']??''),(string)($event['link_id']??''))
            && hash_equals((string)($row['reference_id']??''),(string)($event['reference_id']??''))
            && (int)($row['amount_paise']??0)===(int)($event['amount_paise']??-1);
    }
    public static function contact(mixed $phone): string {
        $p=preg_replace('/[\s+\-()]/','',(string)$phone);
        if(preg_match('/^[6-9]\d{9}$/D',$p))$p='91'.$p;
        if(!preg_match('/^91[6-9]\d{9}$/D',$p))throw new HttpException(409,'Customer mobile number missing or invalid');
        return $p;
    }

    /** Razorpay Standard Checkout return signature: HMAC-SHA256(order_id|payment_id, key secret). */
    public static function checkoutSignatureValid(string $orderId,string $paymentId,string $signature,string $keySecret): bool {
        if($keySecret===''||$orderId===''||$paymentId===''||$signature==='')return false;
        if(!preg_match('/^order_[A-Za-z0-9]{8,70}$/D',$orderId)||!preg_match('/^pay_[A-Za-z0-9]{8,70}$/D',$paymentId))return false;
        $expected=hash_hmac('sha256',$orderId.'|'.$paymentId,$keySecret);
        return hash_equals($expected,$signature);
    }
}
