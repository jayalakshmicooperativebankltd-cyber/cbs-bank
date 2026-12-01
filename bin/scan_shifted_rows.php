<?php
declare(strict_types=1);
/**
 * Finds rows left unreadable by the tablespace re-attach.
 *
 * A row whose columns are shifted decodes binary payload (datetimes, integers, the sign-flipped
 * bytes InnoDB writes for signed ints) into text columns, so any byte outside printable ASCII in
 * a char/text column is the signature. Legitimate non-ASCII text would be valid UTF-8, so that is
 * allowed through.
 *
 * Usage: php bin/scan_shifted_rows.php
 */
$root=dirname(__DIR__);
require $root.'/src/bootstrap.php';

use Jayalakshmi\Core\Database;

$db=Database::fromEnv();
$schema=$db->fetchOne('SELECT DATABASE() d')['d'];

$textCols=$db->fetchAll(
    "SELECT table_name t,column_name c FROM information_schema.columns
      WHERE table_schema=? AND data_type IN ('char','varchar','text','tinytext','mediumtext','longtext')
      ORDER BY table_name,ordinal_position",
    [$schema]
);
$byTable=[];
foreach($textCols as $r) $byTable[$r['t']][]=$r['c'];

function looksBinary(string $v): bool {
    if($v==='') return false;
    if(!preg_match('//u',$v)) return true;              // not valid UTF-8 at all
    return (bool)preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$v);
}

$total=0;
foreach($byTable as $table=>$cols){
    $rows=$db->fetchAll('SELECT * FROM `'.$table.'`');
    $bad=[];
    foreach($rows as $row){
        $hits=[];
        foreach($cols as $c){ if(looksBinary((string)($row[$c]??''))) $hits[]=$c; }
        if($hits) $bad[]=['pk'=>$row['id']??'?','cols'=>$hits];
    }
    if(!$bad) continue;
    $total+=count($bad);
    echo str_pad($table,34).count($bad).' of '.count($rows)." rows\n";
    foreach($bad as $b) echo '    id='.$b['pk'].'  '.implode(', ',$b['cols'])."\n";
}
echo $total?"\n$total affected rows.\n":"No byte-level corruption found in any text column.\n";
