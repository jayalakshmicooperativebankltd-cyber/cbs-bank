<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
$c=$db->fetchOne("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='cbs_loan_fee_snapshots' AND column_name='tenure_days'");
if((int)$c['n']===0)$db->execute('ALTER TABLE cbs_loan_fee_snapshots ADD COLUMN tenure_days INT NULL');
echo "Loan tenure column ready. NULL keeps the product's default tenure for existing loans.\n";
