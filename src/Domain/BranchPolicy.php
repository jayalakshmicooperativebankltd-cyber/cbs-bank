<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\HttpException;
final class BranchPolicy {
    public static function assertAccess(array $user, ?int $branchId): void {
        if(($user['role']??'')==='SUPER_ADMIN') return;
        $assigned=(int)($user['branch_id']??0);
        if($assigned<=0) throw new HttpException(403,'CROSS_BRANCH_ACCESS_DENIED');
        if($branchId!==null && $assigned!==$branchId) throw new HttpException(403,'CROSS_BRANCH_ACCESS_DENIED');
    }
}
