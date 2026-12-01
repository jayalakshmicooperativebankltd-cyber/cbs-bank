<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class Env {
    private static array $values=[];
    public static function load(string $path): void {
        if(!is_file($path)) return;
        foreach(file($path, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) ?: [] as $line){
            $line=trim($line); if($line==='' || str_starts_with($line,'#') || !str_contains($line,'=')) continue;
            [$k,$v]=array_map('trim',explode('=',$line,2));
            if(($v[0]??'')==='"' && str_ends_with($v,'"')) $v=stripcslashes(substr($v,1,-1));
            elseif(($v[0]??'')==="'" && str_ends_with($v,"'")) $v=substr($v,1,-1);
            self::$values[$k]=$v;
            putenv("$k=$v");
        }
    }
    public static function get(string $key, ?string $default=null): ?string {
        if(array_key_exists($key,self::$values)) return self::$values[$key];
        $v=getenv($key); if($v!==false) return $v;
        return $default;
    }
    public static function bool(string $key,bool $default=false): bool {
        $v=self::get($key); if($v===null) return $default;
        return in_array(strtolower($v),['1','true','yes','on'],true);
    }
    public static function int(string $key,int $default=0): int { return (int)(self::get($key,(string)$default)); }
}
