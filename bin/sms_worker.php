<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\{SmsAlertPolicy,SmsGateway};
$db=Database::fromEnv();
$dry=in_array('--dry-run',$argv,true);
$limit=25;
foreach($argv as $arg)if(str_starts_with($arg,'--limit='))$limit=max(1,min(100,(int)substr($arg,8)));
if($dry || !Env::bool('SMS_SEND_ENABLED',false)){
    $q=$db->fetchOne("SELECT COUNT(*) n FROM notification_queue WHERE channel='SMS' AND status='QUEUED'");
    echo 'DRY_RUN: queued_sms='.(int)($q['n']??0).". No SMS sent.\n";exit;
}
if(!SmsGateway::configCheck()['valid']){fwrite(STDERR,"Gateway not configured. No SMS sent.\n");exit(2);}
// Unknown provider acknowledgement is NOT retransmitted automatically.
$db->execute("UPDATE notification_queue SET status='REVIEW',last_error='Stale in-flight attempt; verify at gateway before resending',updated_at=NOW() WHERE channel='SMS' AND status='SENDING' AND updated_at<DATE_SUB(NOW(), INTERVAL 20 MINUTE)");
$gateway=new SmsGateway();$ok=0;$review=0;$rejected=0;$blocked=0;
$rows=$db->fetchAll("SELECT id FROM notification_queue WHERE channel='SMS' AND status='QUEUED' AND (next_attempt_at IS NULL OR next_attempt_at<=NOW()) ORDER BY id LIMIT {$limit}");
foreach($rows as $r){
    $id=(int)$r['id'];
    $claimed=$db->execute("UPDATE notification_queue SET status='SENDING',attempt_count=attempt_count+1,updated_at=NOW() WHERE id=? AND channel='SMS' AND status='QUEUED'",[$id]);
    if($claimed!==1)continue;
    $n=$db->fetchOne('SELECT id,customer_id,template_code,event_key,target,message FROM notification_queue WHERE id=?',[$id]);
    if(!$n)continue;
    $code=(string)($n['template_code']??'');
    $state='REVIEW';$http=0;$ref='';
    try{
        if(!in_array($code,SmsAlertPolicy::CODES,true) || SmsGateway::templateId($code)===''){
            $state='CONFIG_BLOCKED';
        }elseif($code==='OTP' && str_starts_with((string)$n['event_key'],'OTP:STAFF')){
            // c13: Shop Alerts staff OTP. Send only while the staff row is PENDING and its OTP is unexpired.
            $sid=(int)preg_replace('/\D.*$/','',substr((string)$n['event_key'],9));
            $st=$sid?$db->fetchOne("SELECT status,otp_expires_at FROM merchant_alert_staff WHERE id=?",[$sid]):null;
            if(!$st || $st['status']!=='PENDING' || !$st['otp_expires_at'] || strtotime((string)$st['otp_expires_at'].' UTC')<time())$state='EXPIRED';
            else{$result=$gateway->send((string)$n['target'],(string)$n['message'],$code,(string)$n['event_key']);$state=$result['state'];$http=$result['http'];$ref=$result['reference']??'';}
        }elseif($code==='OTP' && !empty($n['event_key'])){
            $otpRef=substr((string)$n['event_key'],4);
            $otp=$db->fetchOne('SELECT status,expires_at FROM customer_otp_challenges WHERE challenge_ref=?',[$otpRef]);
            if(!$otp || $otp['status']!=='PENDING' || strtotime((string)$otp['expires_at'].' UTC')<time())$state='EXPIRED';
            else{$result=$gateway->send((string)$n['target'],(string)$n['message'],$code,(string)$n['event_key']);$state=$result['state'];$http=$result['http'];$ref=$result['reference']??'';}
        }else{
            $result=$gateway->send((string)$n['target'],(string)$n['message'],$code,(string)($n['event_key']??('LEGACY-'.$id)));
            $state=$result['state'];$http=$result['http'];$ref=$result['reference']??'';
        }
    }catch(\Throwable){$state='REVIEW';}
    $db->execute('UPDATE notification_queue SET status=?,provider_reference=?,last_error=?,updated_at=NOW() WHERE id=? AND status=\'SENDING\'',[$state,$ref?:null,$state==='ACCEPTED'?null:$state,$id]);
    $db->execute('INSERT INTO sms_delivery_attempts(notification_id,status,http_status) VALUES(?,?,?)',[$id,$state,$http]);
    if($state==='ACCEPTED')$ok++;elseif($state==='REVIEW')$review++;elseif($state==='REJECTED')$rejected++;else$blocked++;
}
echo "RESULT accepted={$ok} review={$review} rejected={$rejected} blocked_or_expired={$blocked}\n";
