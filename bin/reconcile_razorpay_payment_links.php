<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') {http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\RazorpayPaymentLinkService;
$limit=30;
foreach($argv as $arg){if(preg_match('/^--limit=(\d+)$/',$arg,$m))$limit=max(1,min(100,(int)$m[1]));}
try {
    $db=Database::fromEnv();$s=new RazorpayPaymentLinkService($db);
    $rows=$db->fetchAll("SELECT id,reference_id FROM razorpay_payment_links WHERE status='CREATED' AND provider_link_id IS NOT NULL ORDER BY id LIMIT $limit");
    $ok=0;$paid=0;$fail=0;
    foreach($rows as $r){
        try{$out=$s->reconcileLink((int)$r['id']);$ok++;if(in_array($out['status']??'',['POSTED','SUSPENSE'],true))$paid++;}
        catch(Throwable $e){$fail++;error_log('RZPL reconcile link #'.$r['id'].' failed: '.$e->getMessage());}
    }
    echo "RZPL reconcile: checked=$ok, posted-or-suspense=$paid, failures=$fail\n";
    exit($fail?1:0);
}catch(Throwable $e){fwrite(STDERR,"RZPL reconcile unavailable; check DB and API credentials.\n");exit(1);}
