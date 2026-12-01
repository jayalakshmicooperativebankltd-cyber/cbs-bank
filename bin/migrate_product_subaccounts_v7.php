<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
require __DIR__.'/sql_runner.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
runSqlFile($db,dirname(__DIR__).'/database/product_subaccounts_v7.sql');
foreach(['product_subaccounts','product_subaccount_events','product_deposit_plans','product_deposits'] as $t){
  $n=$db->fetchOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$t]);
  if((int)($n['n']??0)!==1)throw new RuntimeException('Migration failed: '.$t);
}
echo "PRODUCT SUBACCOUNTS: schema installed. Existing loan balances not altered.\n";
