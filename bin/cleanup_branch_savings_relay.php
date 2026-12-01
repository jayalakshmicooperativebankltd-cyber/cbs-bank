<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
$db=Database::fromEnv();
$n=$db->execute('DELETE FROM branch_savings_relay_nonces WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)');
$m=$db->execute('DELETE FROM branch_savings_relay_sms WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 180 DAY)');
echo "Old nonces purged: $n; old SMS hints purged: $m. Bank/ledger events retained.\n";
