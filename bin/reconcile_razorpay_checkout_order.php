<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\HttpException;
use Jayalakshmi\Domain\RazorpayCheckoutService;
use Jayalakshmi\Core\Database;

$orderId='';
foreach($argv as $i=>$arg){
    if($i===0)continue;
    if($arg==='--help'||$arg==='-h'){echo "Usage: php bin/reconcile_razorpay_checkout_order.php order_XXXXX\n";exit(0);}
    $orderId=trim($arg);
}
if($orderId===''){fwrite(STDERR,"Pass a Razorpay order id (e.g. order_U0mqk9qi8NVPJS).\n");exit(1);}
try{
    $db=Database::fromEnv();
    $out=(new RazorpayCheckoutService($db))->reconcileOrderFromProvider($orderId);
    echo json_encode($out,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n";
    exit(0);
}catch(HttpException $e){
    fwrite(STDERR,'HTTP '.$e->status.': '.$e->getMessage()."\n");
    exit($e->status>=500?2:1);
}catch(Throwable $e){
    fwrite(STDERR,'Error: '.$e->getMessage()."\n");
    exit(2);
}