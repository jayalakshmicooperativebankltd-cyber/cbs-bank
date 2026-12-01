<?php
declare(strict_types=1);
// CLI only, on CBS server after a verified MySQL backup.
if(PHP_SAPI!=='cli') {http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
try {
 $db=Database::fromEnv();
 $sql=file_get_contents(dirname(__DIR__).'/database/razorpay_virtual_accounts_v1.sql');
 if($sql===false)throw new RuntimeException('Migration file missing');
 // Exactly one CREATE TABLE DDL in this migration.
 $sql=preg_replace('/^--.*$/m','',$sql);
 $db->pdo()->exec(trim($sql));
 $r=$db->fetchOne("SHOW TABLES LIKE 'razorpay_virtual_accounts'");
 if(!$r)throw new RuntimeException('Table not present after migration');
 echo "RZPVA migration: OK (virtual account mapping table ready)\n";
} catch(Throwable $e) {
 fwrite(STDERR,"RZPVA migration FAILED: check DB credentials, privileges and MySQL version.\n");
 exit(1);
}
