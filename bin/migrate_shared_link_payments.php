<?php
declare(strict_types=1);
// CLI only. Additive: creates shared_link_payments (and razorpay_orders only if it is missing).
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
$root=dirname(__DIR__);
require $root.'/src/bootstrap.php';
require __DIR__.'/sql_runner.php';
use Jayalakshmi\Core\Database;
$db=Database::fromEnv();
runSqlFile($db,$root.'/database/shared_link_payments_v1.sql');
foreach(['razorpay_orders','shared_link_payments'] as $t){
    if(!$db->fetchOne('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$t])){fwrite(STDERR,"FAILED: table $t missing after migration\n");exit(1);}
}
echo "SHARED LINK PAYMENT STATEMENT: schema ready (safe to rerun). Existing balances unchanged.\n";
