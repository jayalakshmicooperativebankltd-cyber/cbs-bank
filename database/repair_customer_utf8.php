<?php
/** Repair invalid UTF-8 in customer text columns (common after IBD recovery). */
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
use Jayalakshmi\Core\Database;

$db = Database::fromEnv();
$pdo = $db->pdo();
$cols = ['name','father_name','address','email','nominee','pan','mobile','cif','member_id','aadhaar_masked'];
$rows = $db->fetchAll('SELECT id,'.implode(',',$cols).' FROM customers');
$fixed = 0;
foreach ($rows as $r) {
    $sets = [];
    $params = [];
    foreach ($cols as $c) {
        $v = $r[$c];
        if (!is_string($v) || $v === '') continue;
        if (preg_match('//u', $v)) continue;
        $n = @mb_convert_encoding($v, 'UTF-8', 'UTF-8,ISO-8859-1,Windows-1252');
        if (!is_string($n) || !preg_match('//u', $n)) {
            $n = @iconv('UTF-8', 'UTF-8//IGNORE', $v) ?: '';
        }
        if ($n === $v) continue;
        $sets[] = "`$c`=?";
        $params[] = $n;
    }
    if (!$sets) continue;
    $params[] = (int)$r['id'];
    $db->execute('UPDATE customers SET '.implode(',',$sets).' WHERE id=?', $params);
    $fixed++;
    echo "fixed customer id={$r['id']}\n";
}
echo "Done. repaired=$fixed / total=".count($rows)."\n";
