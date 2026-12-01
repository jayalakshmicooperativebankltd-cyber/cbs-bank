<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
/** Fixed-deposit interest. Amounts stay in paise. Rates are annual basis points (800 = 8%). */
final class FdInterest {
    public static function tenureMonths(string $code,int $tenureDays): int {
        $code=strtoupper($code);
        if(preg_match('/(\d+)_MONTHS/',$code,$m)) return max(1,min(360,(int)$m[1]));
        if(preg_match('/(\d+)_YEAR/',$code,$m)) return max(1,min(360,(int)$m[1]*12));
        $months=(int)round(max(1,$tenureDays)*12/365);
        return max(1,min(360,$months));
    }

    /** @return array{monthly_interest_paise:int,yearly_interest_paise:int,total_interest_paise:int,maturity_paise:int,simple_maturity_paise:int,payout_type:string,tenure_months:int,schedule:list<array{month:int,interest_paise:int,principal_balance_paise:int}>} */
    public static function calculate(int $principalPaise,int $annualRateBps,int $tenureMonths,string $payoutType='simple'): array {
        if($principalPaise<=0||$annualRateBps<0||$annualRateBps>10000||$tenureMonths<=0||$tenureMonths>360){
            throw new \InvalidArgumentException('Invalid FD amount, interest rate or tenure.');
        }
        if(!in_array($payoutType,['monthly','cumulative','simple'],true)){
            throw new \InvalidArgumentException('Invalid payout type.');
        }
        $monthlyInterestPaise=(int)round($principalPaise*$annualRateBps/120000);
        $yearlyInterestPaise=(int)round($principalPaise*$annualRateBps/10000);
        $simpleTotalPaise=(int)round($principalPaise*$annualRateBps*$tenureMonths/120000);
        $schedule=[];
        if($payoutType==='cumulative'){
            $balancePaise=$principalPaise;
            for($month=1;$month<=$tenureMonths;$month++){
                $interestPaise=(int)round($balancePaise*$annualRateBps/120000);
                $balancePaise+=$interestPaise;
                $schedule[]=['month'=>$month,'interest_paise'=>$interestPaise,'principal_balance_paise'=>$balancePaise];
            }
            $maturityPaise=$balancePaise;
            $totalInterestPaise=$maturityPaise-$principalPaise;
        }else{
            $paid=0;
            for($month=1;$month<=$tenureMonths;$month++){
                $interestPaise=$month===$tenureMonths?$simpleTotalPaise-$paid:$monthlyInterestPaise;
                $paid+=$interestPaise;
                $schedule[]=['month'=>$month,'interest_paise'=>$interestPaise,'principal_balance_paise'=>$principalPaise];
            }
            $totalInterestPaise=$simpleTotalPaise;
            // Monthly payout returns only principal. Simple FD keeps interest until maturity.
            $maturityPaise=$payoutType==='monthly'?$principalPaise:$principalPaise+$simpleTotalPaise;
        }
        return [
            'monthly_interest_paise'=>$monthlyInterestPaise,
            'yearly_interest_paise'=>$yearlyInterestPaise,
            'total_interest_paise'=>$totalInterestPaise,
            'maturity_paise'=>$maturityPaise,
            'simple_maturity_paise'=>$principalPaise+$simpleTotalPaise,
            'payout_type'=>$payoutType,
            'tenure_months'=>$tenureMonths,
            'schedule'=>$schedule,
        ];
    }
}
