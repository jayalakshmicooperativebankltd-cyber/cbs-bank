<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\{SmsGateway,SmsAlertPolicy};
$db=Database::fromEnv();
foreach(['notification_queue','sms_delivery_attempts'] as $t){$a=$db->fetchOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$t]);echo ((int)$a['n']===1?'PASS':'FAIL')." table {$t}\n";}
$c=$db->fetchOne("SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notification_queue' AND column_name='event_key'");echo ((int)$c['n']===1?'PASS':'FAIL')." event_key column\n";
echo 'INFO outbox_enabled='.(Env::bool('SMS_ALERTS_ENABLED',false)?'yes':'no').' sending_enabled='.(Env::bool('SMS_SEND_ENABLED',false)?'yes':'no')."\n";
echo (SmsGateway::configCheck()['valid']?'PASS':'INFO')." generic gateway configured\n";
foreach(SmsAlertPolicy::CODES as $code)echo (SmsGateway::templateId($code)!==''?'READY':'MISSING')." DLT template: {$code}\n";
echo "SMS gateway acceptance is not SMS handset delivery; verify DLR in gateway portal.\n";
