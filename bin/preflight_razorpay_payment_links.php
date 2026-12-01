<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') {http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\RazorpayWebhookConfig;
$fail=0;
function row(string $name,bool $pass): void {global $fail;echo ($pass?'PASS':'FAIL')." | ".$name."\n";if(!$pass)$fail++;}
row('PHP >= 8.1',PHP_VERSION_ID>=80100);
row('PDO MySQL extension',extension_loaded('pdo_mysql'));
row('Production HTTPS required',Env::bool('FORCE_HTTPS',false));
row('Razorpay Payment Links feature flag',\Jayalakshmi\Domain\RazorpaySettings::bool('RAZORPAY_PAYMENT_LINKS_ENABLED',false));
$key=\Jayalakshmi\Domain\RazorpaySettings::secret('RAZORPAY_KEY_ID');$secret=\Jayalakshmi\Domain\RazorpaySettings::secret('RAZORPAY_KEY_SECRET');
row('Razorpay API Key configured',$key!==''&&$secret!=='');
row('Razorpay Webhook Secret configured',RazorpayWebhookConfig::secretConfigured());
row('Razorpay Webhook URL (main)',RazorpayWebhookConfig::primaryUrl()!=='' && str_contains(RazorpayWebhookConfig::primaryUrl(),'/webhook/razorpay.php'));
row('Razorpay Webhook URL (alt)',RazorpayWebhookConfig::altUrl()!=='' && str_starts_with(RazorpayWebhookConfig::altUrl(),'https://'));
echo 'INFO | Register in Razorpay Dashboard: '.implode(' , ',RazorpayWebhookConfig::urls())."\n";
if(str_starts_with($key,'rzp_live_'))echo "INFO | Razorpay LIVE mode: real customer payments possible.\n";
elseif(str_starts_with($key,'rzp_test_'))echo "INFO | Razorpay TEST mode: do not expect real settlement.\n";
else echo "WARN | Provider key mode not identifiable.\n";
try {$db=Database::fromEnv();row('CBS MySQL connection',(bool)$db->fetchOne('SELECT 1 AS ok'));row('Payment Link mapping table',(bool)$db->fetchOne("SHOW TABLES LIKE 'razorpay_payment_links'"));}
catch(Throwable $e){row('CBS MySQL connection / migration',false);}
echo $fail===0?"PREFLIGHT PASS (still needs real webhook and ledger UAT)\n":"PREFLIGHT FAIL: $fail check(s)\n";
exit($fail===0?0:1);
