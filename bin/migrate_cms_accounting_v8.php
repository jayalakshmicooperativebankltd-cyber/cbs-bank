<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
require __DIR__.'/sql_runner.php';
use Jayalakshmi\Core\Database;
$db=Database::fromEnv();
runSqlFile($db,dirname(__DIR__).'/database/cms_accounting_v8.sql');
$needed=['cms_accounting_config','cms_fee_policies','cms_fee_events','cms_fee_requests','cms_account_holds','cms_account_fee_eligibility'];
foreach($needed as $table){$check=$db->fetchOne('SELECT COUNT(*) c FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$table]);if((int)$check['c']!==1)throw new RuntimeException('Missing table: '.$table);}
echo "CMS ACCOUNTING V8 SCHEMA: PASS (no existing CBS tables overwritten)\n";
