<?php
declare(strict_types=1);
/** Smoke test for the member search the Branch Admin panel calls. Usage: php bin/check_member_search.php */
$root=dirname(__DIR__);
require $root.'/src/bootstrap.php';

use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\AdminService;
use Jayalakshmi\Domain\AuditService;
use Jayalakshmi\Domain\EmployeeRoleService;

$db=Database::fromEnv();
new EmployeeRoleService($db,new AuditService($db));                    // applies the members-module grant
$granted=$db->fetchAll("SELECT role_id FROM employee_role_permissions WHERE module_code='members' AND can_view=1");
echo 'members module visible to '.count($granted)." roles\n";

$svc=new AdminService($db,new AuditService($db));
$branch=(int)$db->fetchOne('SELECT branch_id FROM customers ORDER BY id LIMIT 1')['branch_id'];
$user=['id'=>0,'role'=>'ADMIN','branch_id'=>$branch];

foreach([[],['q'=>'JLM'],['from_date'=>'2026-09-19'],['q'=>'9']] as $q){
    $rows=$svc->searchMembers($q,$user);
    echo str_pad(json_encode($q),34).count($rows)." rows\n";
    foreach(array_slice($rows,0,3) as $r){
        echo sprintf("    #%-3s %-18s %-20s %-12s %-14s %s\n",$r['customer_id'],$r['member_id'],$r['name'],$r['status'],$r['approval_status'],$r['created_at']??'-');
    }
}
