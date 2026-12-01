<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\HttpException;
final class QrPolicy {
    public static function target(string $v): string {
        $v=strtoupper(trim($v));
        $map=['SAVING'=>'SAVINGS','SAVINGS_ACCOUNT'=>'SAVINGS','ACCOUNT'=>'SAVINGS','GOLD_LOAN'=>'LOAN','RD'=>'PRODUCT_DEPOSIT','FD'=>'PRODUCT_DEPOSIT','GROUP_LOAN'=>'GROUP','CURRENT_ACCOUNT'=>'CURRENT','CD'=>'CURRENT'];
        $v=$map[$v]??$v;
        if(!in_array($v,['SAVINGS','CURRENT','LOAN','PRODUCT_DEPOSIT','GROUP'],true))throw new HttpException(400,'Unsupported QR target');
        return $v;
    }
    public static function successfulCreditStatus(string $v): bool {
        return in_array(strtoupper(trim($v)),['CREDIT','CREDITED','SUCCESS','CONFIRMED','SETTLED','POSTED','VERIFIED'],true);
    }
    public static function qrRef(int $branchId,string $target,int $targetId): string {
        $prefix=['SAVINGS'=>'SAV','CURRENT'=>'CUR','LOAN'=>'LON','PRODUCT_DEPOSIT'=>'DEP','GROUP'=>'GRP'][self::target($target)];
        return sprintf('JLQR-%03d-%s-%010d',$branchId,$prefix,$targetId);
    }
}
