<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class LedgerPolicy {
    public static function assertBalanced(array $lines): void {
        if(count($lines)<2) throw new \RuntimeException('Journal requires at least two lines');
        $dr=0; $cr=0;
        foreach($lines as $line){
            $side=strtoupper((string)($line['side']??''));
            $amt=(int)($line['amount_paise']??0);
            if($amt<=0) throw new \RuntimeException('Journal amount must be positive');
            if($side==='DR') $dr+=$amt; elseif($side==='CR') $cr+=$amt; else throw new \RuntimeException('Journal side must be DR or CR');
        }
        if($dr!==$cr) throw new \RuntimeException("Journal does not balance: DR=$dr CR=$cr");
    }
}
