<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\HttpException;

/** No settlement to members from untrusted SMS/QR alone. */
final class BranchSavingsQrPolicy {
    public static function savings(string $type): bool {
        return in_array(strtoupper(trim($type)),['SAVING','SAVINGS'],true);
    }
    public static function validVpa(string $v): bool {
        return (bool)preg_match('/^[a-zA-Z0-9._-]{2,80}@[a-zA-Z0-9._-]{2,55}$/D',$v);
    }
    public static function amountPaise(mixed $amount): int {
        if(!is_string($amount)&&!is_int($amount)&&!is_float($amount))throw new HttpException(400,'Amount must be INR rupees');
        $s=trim((string)$amount);
        if(!preg_match('/^(?:0|[1-9][0-9]{0,10})(?:\.([0-9]{1,2}))?$/D',$s))throw new HttpException(400,'Invalid INR amount');
        [$major,$minor]=array_pad(explode('.',$s,2),2,'');
        $paise=((int)$major)*100+(int)str_pad($minor,2,'0');
        if($paise<=0)throw new HttpException(400,'Positive amount required');
        return $paise;
    }
    public static function vpaFromOfficialPayload(string $payload): string {
        $payload=trim($payload);
        if(strlen($payload)>1800||!preg_match('/^upi:\/\/pay\?/i',$payload))throw new HttpException(400,'Use decoded bank-issued upi://pay QR payload');
        $parts=parse_url($payload);
        if(!$parts||strtolower($parts['scheme']??'')!=='upi'||strtolower($parts['host']??'')!=='pay')throw new HttpException(400,'Invalid UPI payload');
        parse_str((string)($parts['query']??''),$q);
        $vpa=trim((string)($q['pa']??''));
        if(!self::validVpa($vpa))throw new HttpException(400,'Bank UPI payee VPA invalid');
        return strtolower($vpa);
    }
    /** Static customer note/reference is NOT guaranteed to survive PSP/bank rails. */
    public static function customerPayload(string $official,string $reference): string {
        $vpa=self::vpaFromOfficialPayload($official);
        $parts=parse_url($official);parse_str((string)($parts['query']??''),$q);
        // Preserve bank-required merchant identifier fields (mc), but NEVER reuse a fixed
        // tr/transaction_id, fixed amount, signed url, or merchant-specific dynamic QR.
        if(isset($q['tr'])||isset($q['am'])||isset($q['sign'])||isset($q['mode']))throw new HttpException(409,'Bank QR needs bank-approved reusable customer reference format');
        $name=substr(trim((string)($q['pn']??'JAYALAKSHMI SOCIETY')),0,80);
        $next=['pa'=>$vpa,'pn'=>$name];
        if(isset($q['mc'])&&preg_match('/^[0-9]{4}$/D',(string)$q['mc']))$next['mc']=$q['mc'];
        $next['tn']=$reference;
        return 'upi://pay?'.http_build_query($next,'','&',PHP_QUERY_RFC3986);
    }
    public static function verifiedStatus(string $s): bool {
        return in_array(strtoupper(trim($s)),['CREDIT','CREDITED','SUCCESS','CONFIRMED','SETTLED','POSTED','VERIFIED'],true);
    }
    public static function senderMatches(string $received,string $configured): bool {
        $r=strtoupper(trim($received));$c=strtoupper(trim($configured));
        if($c===''||!preg_match('/^[A-Z0-9-]{3,48}$/D',$r))return false;
        // Indian A2P message headers can have a network prefix such as VM-.
        return hash_equals($c,$r)|| (bool)preg_match('/^[A-Z]{2}-'.preg_quote($c,'/').'$/D',$r);
    }
    /** Only safe, narrow hints; never infer a member from payer name or amount. */
    public static function parseSms(string $body): array {
        $amount=null;$utr=null;$reference=null;
        if(preg_match('/(?:INR|Rs\.?|₹)\s*([0-9]+(?:,[0-9]{2,3})*(?:\.[0-9]{1,2})?)/iu',$body,$m)){
            try{$amount=self::amountPaise(str_replace(',','',$m[1]));}catch(HttpException){}
        }
        if(preg_match('/\b(?:UTR|RRN|UPI\s*REF|UPI\s*TXN|REF(?:ERENCE)?\s*(?:NO|ID)?)\s*[:#.-]?\s*([A-Za-z0-9]{10,35})\b/i',$body,$m))$utr=strtoupper($m[1]);
        if(preg_match('/\b(JLKS[0-9A-F]{16})\b/i',$body,$m))$reference=strtoupper($m[1]);
        return ['amount_paise'=>$amount,'utr'=>$utr,'customer_reference'=>$reference];
    }
}
