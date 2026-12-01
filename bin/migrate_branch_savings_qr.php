<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
if (PHP_SAPI!=='cli') { http_response_code(403); exit("CLI only\n"); }
$db=Database::fromEnv();
$file=dirname(__DIR__).'/database/branch_savings_qr_v1.sql';
$body=(string)file_get_contents($file);
// SQL file contains CREATE TABLE only, without stored procedures or semicolons in literals.
foreach(explode(';',$body) as $sql){
    $sql=trim(preg_replace('/^\s*--[^\r\n]*$/m','',$sql)??'');
    if($sql==='')continue;
    $db->pdo()->exec($sql);
}
echo "Branch Savings QR additive migration applied.\n";
