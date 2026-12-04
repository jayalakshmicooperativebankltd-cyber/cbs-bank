<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
if (PHP_SAPI!=='cli') { http_response_code(403); exit("CLI only\n"); }
$db=Database::fromEnv();
$body=(string)file_get_contents(dirname(__DIR__).'/database/smart_collect_vpa_v1.sql');
foreach(explode(';',$body) as $sql){
    $sql=trim(preg_replace('/^\s*--[^\r\n]*$/m','',$sql)??'');
    if($sql==='')continue;
    preg_match('/ALTER TABLE (\w+) ADD COLUMN (\w+)/',$sql,$m);
    if($db->fetchOne("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?",[$m[1],$m[2]])){echo "skip {$m[1]}.{$m[2]} (exists)\n";continue;}
    $db->pdo()->exec($sql);echo "added {$m[1]}.{$m[2]}\n";
}
echo "Smart Collect VPA additive migration applied.\n";
