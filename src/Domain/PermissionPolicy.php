<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\HttpException;
final class PermissionPolicy {
    public const ACTIONS=['view','create','edit','approve','delete','print','export'];
    public const MODULES=[
        'dashboard'=>'Dashboard',
        'cashier'=>'Cashier',
        'members'=>'Search Member / Customer Details',
        'customers'=>'Customers',
        'accounts'=>'Accounts',
        'product-ledgers'=>'RD / FD / Product Ledgers',
        'ledger-lists'=>'Ledger Lists',
        'loans'=>'Loans',
        'collections'=>'Collections',
        'transfers'=>'Transfer Approvals',
        'staff'=>'Staff & Employees',
        'audit'=>'EOD / Audit',
        'services'=>'452 Services',
        'qr-service'=>'QR Service',
    ];
    public static function assert(array $u,string $module,string $action): void {
        $role=strtoupper((string)($u['role']??''));
        $module=strtolower(trim($module));
        $action=strtolower(trim($action));
        if($role==='SUPER_ADMIN') return;
        if($module==='roles') throw new HttpException(403,'Access Denied');
        if($role==='ADMIN') return;
        if(empty($u['employee_role_id'])) return;
        if(($u['employee_role_status']??'ACTIVE')==='DISABLED') throw new HttpException(403,'Employee role is disabled');
        $perms=$u['permissions']??[];
        $granted=!empty($perms[$module][$action]);
        if(!$granted) throw new HttpException(403,'Access Denied');
    }
}
