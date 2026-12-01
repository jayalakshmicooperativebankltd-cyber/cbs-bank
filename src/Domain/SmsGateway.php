<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Env;
/**
 * smslogin.co v3 HTTP API adapter (GET).
 *   https://smslogin.co/v3/api.php?username=..&apikey=..&senderid=..&mobile=..&message=..&templateid=..
 * Provider must confirm these exact parameter names and the DLT template mapping.
 * The worker calls send(); it is NEVER called inside a CBS money transaction.
 */
final class SmsGateway {
    public static function configCheck(): array {
        $url=trim((string)Env::get('SMS_GATEWAY_URL',''));
        $user=trim((string)Env::get('SMS_USERNAME',''));
        $key=trim((string)Env::get('SMS_GATEWAY_API_KEY',''));
        $sender=trim((string)Env::get('SMS_DLT_SENDER_ID',''));
        $host=(string)(parse_url($url,PHP_URL_HOST)?:'');
        $ok=filter_var($url,FILTER_VALIDATE_URL)!==false && strtolower((string)parse_url($url,PHP_URL_SCHEME))==='https'
            && $host!=='' && !preg_match('/^(localhost|127\.|10\.|192\.168\.|172\.|169\.254\.|0\.)/i',$host)
            && $user!=='' && $key!=='' && preg_match('/^[A-Za-z0-9]{6}$/D',$sender)===1 && extension_loaded('curl');
        return ['valid'=>(bool)$ok,'url_host'=>$host,'sender_configured'=>$sender!=='','key_configured'=>$key!=='','username_configured'=>$user!==''];
    }
    public static function templateId(string $code): string {
        if(!in_array($code,SmsAlertPolicy::CODES,true))return '';
        return trim((string)Env::get('SMS_DLT_'.$code.'_ID',''));
    }
    public function send(string $mobile,string $message,string $code,string $eventKey): array {
        if(!self::configCheck()['valid'])return ['state'=>'CONFIG_ERROR','http'=>0];
        $id=self::templateId($code);
        if($id==='' || !preg_match('/^[A-Za-z0-9_-]{4,90}$/D',$id))return ['state'=>'CONFIG_ERROR','http'=>0];
        if(SmsAlertPolicy::mobile($mobile)!==$mobile)return ['state'=>'REJECTED','http'=>0];
        // smslogin.co expects a 10-digit Indian number; drop the 91 country prefix.
        $num=preg_replace('/\D/','',$mobile)??'';
        if(strlen($num)===12 && str_starts_with($num,'91'))$num=substr($num,2);
        $params=[
            'username'  =>(string)Env::get('SMS_USERNAME',''),
            'apikey'    =>(string)Env::get('SMS_GATEWAY_API_KEY',''),
            'senderid'  =>(string)Env::get('SMS_DLT_SENDER_ID',''),
            'mobile'    =>$num,
            'message'   =>$message,
            'templateid'=>$id,
        ];
        $url=rtrim((string)Env::get('SMS_GATEWAY_URL'),'?').'?'.http_build_query($params);
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HTTPHEADER=>['Accept: application/json, text/plain']]);
        $raw=curl_exec($ch);$errno=curl_errno($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        // Timeout / 5xx / rate-limit may still have delivered: mark for manual review, never auto-retry blindly.
        if($raw===false || $errno!==0 || $status===0 || $status>=500 || $status===429)return ['state'=>'REVIEW','http'=>$status];
        if($status<200 || $status>=300)return ['state'=>'REJECTED','http'=>$status,'reference'=>substr(trim((string)$raw),0,120)];
        $body=trim((string)$raw);
        // Explicit provider error strings -> REJECTED (unless a message id is also present).
        if(preg_match('/invalid|unauthori|insufficient|balance|blocked|reject|denied|not\s|missing|error|fail/i',$body)
            && !preg_match('/msgid|message\s*id|submitted|success/i',$body)){
            return ['state'=>'REJECTED','http'=>$status,'reference'=>substr($body,0,120)];
        }
        // Success: smslogin.co returns a campaign id ("campid") or a message id (JSON/plain text).
        $ref='';
        if(preg_match('/campid["\']?\s*:\s*["\']?([A-Za-z0-9_-]+)/i',$body,$m))$ref=$m[1];        // smslogin.co campid
        if($ref==='' ){$json=json_decode($body,true);if(is_array($json))$ref=(string)($json['campid']??$json['msgid']??$json['messageid']??$json['message_id']??($json[0]['msgid']??$json[0]['messageid']??''));}
        if($ref==='' && preg_match('/\b([0-9]{6,})\b/',$body,$m))$ref=$m[1];
        if($ref==='' && preg_match('/submit|success|sent|accept/i',$body))$ref=substr($body,0,120);
        if($ref==='')return ['state'=>'REVIEW','http'=>$status,'reference'=>substr($body,0,120)];
        return ['state'=>'ACCEPTED','http'=>$status,'reference'=>substr($ref,0,120)];
    }
}
