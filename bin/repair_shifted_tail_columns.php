<?php
declare(strict_types=1);
/**
 * Repairs the trailing columns of rows left mis-decoded by the tablespace re-attach.
 *
 * `customers` and `accounts` were physically written with their columns in a different order than
 * schema.sql declares. Re-attaching the .ibd without its .cfg gave InnoDB no record of that layout,
 * so from `approval_status` onwards each row is read at the wrong offset: the 5 raw bytes of the
 * `created_at` DATETIME land in `approval_status`, and the real text values spill across the
 * columns after it. Concatenating those columns back together reproduces the original byte run.
 *
 * The rebuild that followed (dump, drop, reload) replaced every byte the connection charset could
 * not represent with '?', so three of the five DATETIME bytes and the packed DATE bytes are gone.
 * Those positions are treated as wildcards: they must be consistent with the recovered value but
 * never determine it. `created_at` comes from the matching audit event and is only accepted when
 * the bytes that did survive agree with it, so every repaired row has two independent sources.
 *
 * Usage: php bin/repair_shifted_tail_columns.php [--apply]
 */
$root=dirname(__DIR__);
require $root.'/src/bootstrap.php';

use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\AuditService;

$apply=in_array('--apply',$argv,true);
$db=Database::fromEnv();
$pdo=$db->pdo();
$audit=new AuditService($db);

/** Byte the reload substituted for anything the charset could not represent. */
const LOST='?';

/**
 * InnoDB writes MySQL's packed temporal values big-endian with the high bit flipped. DATETIME
 * occupies 5 bytes and DATE 3.
 */
function packBytes(int $v,int $len,int $flip): string {
    $v^=$flip; $out='';
    for($i=$len-1;$i>=0;$i--) $out.=chr(($v>>($i*8))&0xFF);
    return $out;
}
function encodeDatetime(string $ts): ?string {
    if(!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/',$ts,$m)) return null;
    [, $y,$mo,$d,$h,$mi,$s]=array_map('intval',$m);
    return packBytes(((((($y*13+$mo)*32+$d)*32+$h)*64+$mi)*64)+$s,5,0x8000000000);
}

/** Compares two byte runs, accepting any value where the reload left a substitution marker. */
function agrees(string $stored,string $expected): bool {
    if(strlen($stored)>strlen($expected)) return false;
    for($i=0,$n=strlen($stored);$i<$n;$i++){
        if($stored[$i]!==LOST&&$stored[$i]!==$expected[$i]) return false;
    }
    return true;
}

/** True when the surviving bytes of the row still spell the timestamp the audit trail recorded. */
function confirms(?string $auditTs,string $head): bool {
    if($auditTs===null) return false;
    $full=encodeDatetime($auditTs);
    return $full!==null&&agrees(substr($head,0,5),$full);
}

/** Consumes one whole value from the head of the stream, longest candidate first. */
function takeToken(string &$s,array $vocabulary): ?string {
    usort($vocabulary,fn($a,$b)=>strlen($b)<=>strlen($a));
    foreach($vocabulary as $t){
        if(agrees(substr($s,0,strlen($t)),$t)&&strlen($s)>=strlen($t)){ $s=substr($s,strlen($t)); return $t; }
    }
    return null;
}

/** Consumes the final value, which must account for every remaining byte. */
function takeFinalToken(string &$s,array $vocabulary): ?string {
    foreach($vocabulary as $t){
        if(strlen($s)===strlen($t)&&agrees($s,$t)){ $s=''; return $t; }
    }
    return null;
}

const APPROVAL=['PENDING','APPROVED','REJECTED'];
const CUST_STATUS=['PENDING_KYC','PENDING_APPROVAL','ACTIVE','INACTIVE','DORMANT','FROZEN','CLOSED','REJECTED'];
const CUST_TYPE=['INDIVIDUAL','CORPORATE','JOINT','MINOR','NRI'];

$plan=[];$blocked=[];$notes=[];

// ---------------------------------------------------------------- customers
foreach($db->fetchAll('SELECT * FROM customers ORDER BY id') as $r){
    $id=(int)$r['id'];
    $head=(string)$r['approval_status'];
    if(in_array($head,APPROVAL,true)) continue;                       // row reads correctly

    $stamped=$db->fetchOne("SELECT created_at,details FROM audit_events WHERE entity_type='CUSTOMER' AND action='CREATE' AND entity_id=? ORDER BY id LIMIT 1",[(string)$id]);
    $createdAt=$stamped['created_at']??$r['created_at']??null;
    if(!confirms($createdAt,$head)){
        $blocked[]="customer $id: created_at ".var_export($createdAt,true).' does not match the row bytes '.bin2hex(substr($head,0,5));
        continue;
    }

    // A zero dob is a DATE column that swallowed three bytes of neighbouring text; the reload
    // destroyed them, so they stand in the stream as wildcards.
    $dobBytes=$r['dob']===null?'':($r['dob']==='0000-00-00'?str_repeat(LOST,3):'');
    if($r['dob']!==null&&$r['dob']!=='0000-00-00'){
        $blocked[]="customer $id: dob ".var_export($r['dob'],true).' is a real date, the stream cannot be rebuilt';
        continue;
    }

    // The last text column also absorbed the packed ints and datetimes that follow it in the
    // physical row; the text run ends at the first byte that is not printable ASCII.
    $stream=substr($head,5).(string)$r['approval_note'].(string)$r['status'].(string)$r['email'].$dobBytes.(string)$r['customer_type'];
    $stream=preg_replace('/[^\x20-\x7E].*$/s','',$stream);

    $approval=takeToken($stream,APPROVAL);
    $status=takeToken($stream,CUST_STATUS);
    $email=preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,24}/',$stream,$m)?$m[0]:null;
    if($email) $stream=substr($stream,strlen($email));
    // Three bytes that cannot start the customer type are the customer's own dob, now unreadable.
    $dobLost=false;$probe=$stream;
    if(!takeFinalToken($probe,CUST_TYPE)&&strlen($stream)>3){ $stream=substr($stream,3); $dobLost=true; }
    $type=takeFinalToken($stream,CUST_TYPE);

    if(!$approval||!$status||!$type){
        $blocked[]="customer $id: byte stream did not yield approval_status/status/customer_type";
        continue;
    }
    $auditStatus=json_decode((string)($stamped['details']??''),true)['status']??null;
    if($auditStatus&&$auditStatus!==$status){
        $blocked[]="customer $id: recovered status ".var_export($status,true).' disagrees with audit '.var_export($auditStatus,true);
        continue;
    }
    if($dobLost) $notes[]="customer $id: the dob bytes were destroyed by the reload, dob stays NULL";
    $plan[]=['table'=>'customers','id'=>$id,'entity'=>'CUSTOMER','set'=>[
        'approval_status'=>$approval,
        'approval_note'=>null,
        'approved_at'=>null,
        'status'=>$status,
        'created_at'=>$createdAt,
        'email'=>$email,
        'dob'=>null,
        'customer_type'=>$type,
    ]];
}

// ----------------------------------------------------------------- accounts
// Nothing followed created_at in the stored row, so the three approval columns hold only the
// overflow of the timestamp. AccountService::open writes APPROVED for every account it creates.
foreach($db->fetchAll('SELECT * FROM accounts ORDER BY id') as $r){
    $id=(int)$r['id'];
    $head=(string)$r['approval_status'];
    if(in_array($head,APPROVAL,true)) continue;

    $stamped=$db->fetchOne("SELECT created_at FROM audit_events WHERE entity_type='ACCOUNT' AND action='OPEN' AND entity_id=? ORDER BY id LIMIT 1",[(string)$id]);
    $createdAt=$stamped['created_at']??$r['created_at']??null;
    if(!confirms($createdAt,$head)){
        $blocked[]="account $id: created_at ".var_export($createdAt,true).' does not match the row bytes '.bin2hex(substr($head,0,5));
        continue;
    }
    $plan[]=['table'=>'accounts','id'=>$id,'entity'=>'ACCOUNT','set'=>[
        'approval_status'=>'APPROVED',
        'approval_note'=>null,
        'approved_at'=>null,
        'created_at'=>$createdAt,
    ]];
}

// ------------------------------------------- created_at on rows that read fine
$backfill=[];
foreach([['customers','CUSTOMER','CREATE'],['accounts','ACCOUNT','OPEN']] as [$table,$entity,$action]){
    foreach($db->fetchAll("SELECT id FROM `$table` WHERE created_at IS NULL ORDER BY id") as $r){
        $id=(int)$r['id'];
        if(array_filter($plan,fn($p)=>$p['table']===$table&&$p['id']===$id)) continue;
        $a=$db->fetchOne('SELECT created_at FROM audit_events WHERE entity_type=? AND action=? AND entity_id=? ORDER BY id LIMIT 1',[$entity,$action,(string)$id]);
        if($a) $backfill[]=['table'=>$table,'entity'=>$entity,'id'=>$id,'created_at'=>$a['created_at']];
        else $notes[]="$table $id: no audit event, created_at stays NULL";
    }
}

foreach($plan as $p){
    echo "{$p['table']} {$p['id']}\n";
    foreach($p['set'] as $c=>$v) echo sprintf("    %-16s -> %s\n",$c,var_export($v,true));
}
foreach($backfill as $b) echo "{$b['table']} {$b['id']}  created_at -> {$b['created_at']}\n";
foreach($notes as $n) echo "note: $n\n";
foreach($blocked as $b) echo "SKIPPED $b\n";

if(!$apply){ echo "\nDry run only. Re-run with --apply to write these changes.\n"; exit(0); }
if(!$plan&&!$backfill){ echo "Nothing to apply.\n"; exit(0); }

$suffix=gmdate('Ymd_His');
foreach(array_unique(array_column($plan,'table')) as $t){
    $pdo->exec("CREATE TABLE `{$t}_tail_backup_$suffix` AS SELECT * FROM `$t`");
    echo "Backed up `$t` to `{$t}_tail_backup_$suffix`\n";
}

$db->transaction(function()use($db,$plan,$backfill,$audit,$suffix){
    foreach($plan as $p){
        $cols=array_keys($p['set']);
        $sql='UPDATE `'.$p['table'].'` SET '.implode(',',array_map(fn($c)=>"`$c`=?",$cols)).' WHERE id=?';
        $db->execute($sql,[...array_values($p['set']),$p['id']]);
        $audit->add(null,'DATA_REPAIR',$p['entity'],$p['id'],[
            'reason'=>'trailing columns mis-decoded by tablespace import without .cfg',
            'confirmed_by'=>'audit event timestamp matches the DATETIME bytes that survived the reload',
            'backup_table'=>$p['table'].'_tail_backup_'.$suffix,
            'restored'=>$p['set'],
        ]);
    }
    foreach($backfill as $b){
        $db->execute('UPDATE `'.$b['table'].'` SET created_at=? WHERE id=?',[$b['created_at'],$b['id']]);
        $audit->add(null,'DATA_REPAIR',$b['entity'],$b['id'],[
            'reason'=>'created_at lost in tablespace import',
            'restored'=>['created_at'=>$b['created_at']],
        ]);
    }
});
echo 'Repaired '.count($plan).' rows and backfilled '.count($backfill)." timestamps.\n";

$dup=$db->fetchAll("SELECT cif,COUNT(*) c FROM customers WHERE cif IS NOT NULL AND cif<>'' GROUP BY cif HAVING c>1");
if($dup) echo 'CIF still not unique, leaving ix_customers_cif off: '.json_encode($dup)."\n";
elseif($db->fetchOne("SHOW INDEX FROM customers WHERE Key_name='ix_customers_cif'")) echo "ix_customers_cif already present.\n";
else {
    $pdo->exec('ALTER TABLE customers ADD UNIQUE INDEX ix_customers_cif (cif)');
    echo "Restored unique index ix_customers_cif.\n";
}
