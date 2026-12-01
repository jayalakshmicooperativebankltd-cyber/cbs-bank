<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class CustomerLoginPolicy {
    public static function assertEligible(array $customer,array $actor,bool $existing): void {
        if(!CustomerAccountAdminService::kycFinal($customer)) throw new \InvalidArgumentException('KYC_REQUIRED');
        if(($actor['role']??'')!=='SUPER_ADMIN' && (int)($actor['branch_id']??0)!==(int)($customer['branch_id']??-1)) throw new \InvalidArgumentException('Customer branch does not match administrator branch');
        if($existing) throw new \InvalidArgumentException('A login already exists for this account');
    }
}
