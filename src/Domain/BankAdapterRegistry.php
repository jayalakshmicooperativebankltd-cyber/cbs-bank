<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Env;
final class BankAdapterRegistry {
    public static function active(): BankAdapterInterface {
        if(Env::bool('ENABLE_REAL_BANK_RAILS',false)){
            $file=Env::get('BANK_ADAPTER_FILE',''); $class=Env::get('BANK_ADAPTER_CLASS','');
            if($file && !str_starts_with($file,'/')) $file=dirname(__DIR__,2).'/'.$file;
            if($file && is_file($file)) require_once $file;
            if($class && class_exists($class)){
                $obj=new $class();
                if(!$obj instanceof BankAdapterInterface) throw new \RuntimeException('Configured bank adapter must implement BankAdapterInterface');
                return $obj;
            }
            return new NullBankAdapter();
        }
        if(Env::bool('ENABLE_BANK_SANDBOX',false)) return new SandboxBankAdapter();
        return new NullBankAdapter();
    }
}
