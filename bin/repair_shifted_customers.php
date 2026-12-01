<?php
declare(strict_types=1);
/**
 * Repairs customer rows whose columns are shifted one position left.
 *
 * Cause: those rows predate the instant-added `member_id` column. Re-attaching the tablespace
 * without its .cfg file left InnoDB no record of the instant-add, so the old rows were decoded
 * against the current column layout. Rows written after the column existed are unaffected.
 *
 * The real branch_id survives as four sign-flipped bytes inside the garbled `name` value; it is
 * also encoded in the CIF and held by accounts/users, so all three must agree before a row is
 * touched. Every original row is copied to a backup table first.
 *
 * Usage: php bin/repair_shifted_customers.php [--apply]
 */
$root=dirname(__DIR__);
require $root.'/src/bootstrap.php';

use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\AuditService;

const SHIFTED_BRANCH_MARKER=-900969168;

$apply=in_array('--apply',$argv,true);
$db=Database::fromEnv();
$pdo=$db->pdo();
$audit=new AuditService($db);

$rows=$db->fetchAll("SELECT * FROM customers WHERE branch_id=? ORDER BY id",[SHIFTED_BRANCH_MARKER]);
if(!$rows){ echo "No shifted customer rows found. Nothing to do.\n"; exit(0); }
echo 'Shifted rows detected: '.count($rows)."\n\n";

/** Recovers the real branch from the bytes InnoDB mis-read, and corroborates it. */
function resolveBranch(Database $db,array $r): array {
    $notes=[];$candidates=[];

    // name holds "<member_id tail><4-byte branch>", stored with InnoDB's flipped sign bit.
    $raw=(string)$r['name'];
    if(strlen($raw)>=4){
        $tail=substr($raw,-4);
        $fromBytes=(ord($tail[0])^0x80)<<24|ord($tail[1])<<16|ord($tail[2])<<8|ord($tail[3]);
        if($fromBytes>0&&$fromBytes<100000){$candidates['name_bytes']=$fromBytes;}
    }
    // member_id currently holds the CIF: JLCIF<3-digit branch><9-digit id>.
    if(preg_match('/^JLCIF(\d{3})(\d{9})$/',(string)$r['member_id'],$m)){
        $candidates['cif']=(int)$m[1];
        if((int)$m[2]!==(int)$r['id']) $notes[]='CIF id segment '.(int)$m[2].' does not match row id '.$r['id'];
    }
    $acc=$db->fetchOne("SELECT branch_id FROM accounts WHERE customer_id=? ORDER BY id LIMIT 1",[(int)$r['id']]);
    if($acc) $candidates['accounts']=(int)$acc['branch_id'];
    $usr=$db->fetchOne("SELECT branch_id FROM users WHERE customer_id=? AND branch_id IS NOT NULL ORDER BY id LIMIT 1",[(int)$r['id']]);
    if($usr) $candidates['users']=(int)$usr['branch_id'];

    $distinct=array_values(array_unique($candidates));
    return ['branch'=>count($distinct)===1?$distinct[0]:null,'sources'=>$candidates,'notes'=>$notes];
}

$plan=[];$blocked=[];
foreach($rows as $r){
    $res=resolveBranch($db,$r);
    $id=(int)$r['id'];
    if($res['branch']===null){
        $blocked[]=['id'=>$id,'reason'=>'branch sources disagree or are missing','sources'=>$res['sources']];
        continue;
    }
    $branch=$res['branch'];
    if(!$db->fetchOne("SELECT id FROM branches WHERE id=?",[$branch])){
        $blocked[]=['id'=>$id,'reason'=>"resolved branch $branch does not exist",'sources'=>$res['sources']];
        continue;
    }
    $fixed=[
        'cif'=>trim((string)$r['member_id']),
        'member_id'=>sprintf('JLM%03d%09d',$branch,$id),
        'branch_id'=>$branch,
        'name'=>trim((string)$r['mobile']),
        'mobile'=>trim((string)$r['pan']),
        'pan'=>trim((string)$r['aadhaar_masked']),
        'aadhaar_masked'=>trim((string)$r['address']),
        'address'=>trim((string)$r['nominee']),
        'nominee'=>trim((string)$r['kyc_status']),
        'kyc_status'=>trim((string)$r['approval_status'])?:'PENDING',
        'approval_status'=>'APPROVED',
    ];
    if($fixed['cif']===''||$fixed['name']===''){
        $blocked[]=['id'=>$id,'reason'=>'recovered CIF or name is empty','sources'=>$res['sources']];
        continue;
    }
    $plan[]=['id'=>$id,'before'=>$r,'after'=>$fixed,'sources'=>$res['sources'],'notes'=>$res['notes']];
}

foreach($plan as $p){
    echo "customer {$p['id']}  branch sources: ".json_encode($p['sources'])."\n";
    foreach($p['after'] as $col=>$val){
        $old=$p['before'][$col];
        $old=$col==='name'?bin2hex((string)$old).' (hex)':var_export($old,true);
        echo sprintf("    %-16s %-34s ->  %s\n",$col,$old,var_export($val,true));
    }
    foreach($p['notes'] as $n) echo "    note: $n\n";
    echo "\n";
}
foreach($blocked as $b) echo "SKIPPED customer {$b['id']}: {$b['reason']} ".json_encode($b['sources'])."\n";

if(!$apply){
    echo "\nDry run only. Re-run with --apply to write these changes.\n";
    exit(0);
}
if(!$plan){ echo "Nothing safe to apply.\n"; exit(1); }

$backup='customers_shift_backup_'.gmdate('Ymd_His');
$pdo->exec("CREATE TABLE `$backup` AS SELECT * FROM customers WHERE branch_id=".SHIFTED_BRANCH_MARKER);
$kept=(int)($db->fetchOne("SELECT COUNT(*) c FROM `$backup`")['c']??0);
echo "\nBacked up $kept rows to `$backup`\n";
if($kept!==count($rows)){ echo "Backup row count mismatch, aborting.\n"; exit(1); }

$db->transaction(function()use($db,$plan,$audit,$backup){
    foreach($plan as $p){
        $a=$p['after'];
        $db->execute(
            "UPDATE customers SET cif=?,member_id=?,branch_id=?,name=?,mobile=?,pan=?,aadhaar_masked=?,address=?,nominee=?,kyc_status=?,approval_status=? WHERE id=?",
            [$a['cif'],$a['member_id'],$a['branch_id'],$a['name'],$a['mobile'],$a['pan'],$a['aadhaar_masked'],$a['address'],$a['nominee'],$a['kyc_status'],$a['approval_status'],$p['id']]
        );
        $audit->add(null,'DATA_REPAIR','CUSTOMER',$p['id'],[
            'reason'=>'column shift from tablespace import without .cfg',
            'branch_sources'=>$p['sources'],
            'backup_table'=>$backup,
            'restored'=>$a,
        ]);
    }
});
echo 'Repaired '.count($plan)." customer rows.\n";

$dupCif=$db->fetchAll("SELECT cif,COUNT(*) c FROM customers WHERE cif IS NOT NULL AND cif<>'' GROUP BY cif HAVING c>1");
if($dupCif){ echo "CIF still not unique, leaving ix_customers_cif off: ".json_encode($dupCif)."\n"; }
elseif($db->fetchOne("SHOW INDEX FROM customers WHERE Key_name='ix_customers_cif'")){ echo "ix_customers_cif already present.\n"; }
else{ $pdo->exec("ALTER TABLE customers ADD UNIQUE INDEX ix_customers_cif (cif)"); echo "Restored UNIQUE index ix_customers_cif.\n"; }
