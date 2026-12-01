<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class UserRolePolicy {
    public static function assertCreatable(string $role,array $actor): string {
        $role=strtoupper(trim($role));
        $allowed=['SUPER_ADMIN','ADMIN','STAFF','CHECKER','AUDITOR','COLLECTION'];
        if($role==='CUSTOMER') throw new \InvalidArgumentException('Use the dedicated customer login endpoint');
        if(!in_array($role,$allowed,true)) throw new \InvalidArgumentException('Invalid role');
        if(in_array($role,['SUPER_ADMIN','ADMIN'],true) && ($actor['role']??'')!=='SUPER_ADMIN') throw new \InvalidArgumentException('Only a Super Admin can create Super Admin or Branch Admin users');
        return $role;
    }
}
