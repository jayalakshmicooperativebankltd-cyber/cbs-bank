<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\OnlinePlatformFee;
// Retries PENDING platform-fee rows (provider fee not yet available, account on hold, etc.). Safe to re-run: one charge per payment.
if(OnlinePlatformFee::mode()==='off'){echo "ONLINE_PLATFORM_FEE_MODE is off; nothing to do.\n";exit(0);}
$db=Database::fromEnv();$counts=[];$failed=0;
foreach($db->fetchAll("SELECT provider_payment_id FROM cbs_online_platform_fees WHERE status='PENDING' AND attempts<20 AND created_at>NOW()-INTERVAL 7 DAY ORDER BY id LIMIT 500") as $r){
    try{$o=OnlinePlatformFee::settle($db,$r['provider_payment_id']);$counts[$o]=($counts[$o]??0)+1;}
    catch(Throwable $e){$failed++;fwrite(STDERR,"Platform fee settle failed (".get_class($e).")\n");}
}
echo json_encode($counts+['failed'=>$failed]),"\n";
exit($failed?1:0);
