<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class MakerCheckerPolicy {
    public static function assertDifferent(int $makerUserId,int $checkerUserId): void {
        if($makerUserId===$checkerUserId) throw new \RuntimeException('Maker and checker must be different users');
    }
}
