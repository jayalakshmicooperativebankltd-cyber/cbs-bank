<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/sql_runner.php';
$db=\Jayalakshmi\Core\Database::fromEnv();runSqlFile($db,dirname(__DIR__).'/database/qr_service_v7.sql');
foreach(['qr_service_config','qr_profiles','qr_credit_events','group_qr_ledger','group_qr_allocations'] as $t){$n=$db->fetchOne('SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$t]);if((int)($n['n']??0)!==1)throw new RuntimeException('QR migration failed: '.$t);}
echo "QR SERVICE V7: additive schema installed. Existing balances and old QR/VA records were not changed.\n";
