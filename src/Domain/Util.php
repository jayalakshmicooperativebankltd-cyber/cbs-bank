<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
final class Util {
    public static function ref(string $prefix): string { return $prefix.'-'.strtoupper(substr(bin2hex(random_bytes(10)),0,14)); }
    public static function paise(int|float|string $rupees): int { return (int)round((float)$rupees*100); }
    public static function rupees(int|string|null $paise): float { return round(((int)($paise??0))/100,2); }
    public static function date(): string { return gmdate('Y-m-d'); }
    public static function now(): string { return gmdate('Y-m-d H:i:s'); }
    public static function requireKeys(array $data,array $keys): void { foreach($keys as $k){ if(!array_key_exists($k,$data) || $data[$k]==='') throw new \InvalidArgumentException("Missing field: $k"); } }

    /** CBS / particular account on statements & bank info: digits only (no ZJMACS / JMACC / JMACCS). */
    public static function cbsAccountDisplay(string $raw): string {
        $s=strtoupper(preg_replace('/\s+/','',trim($raw))??'');
        if($s===''||str_starts_with($s,'TMP-'))return '';
        if(preg_match('/^ZJMACS([0-9]{10})$/D',$s,$m))return $m[1];
        if(preg_match('/^(?:JMACCS|JMACC)([0-9]+)$/D',$s,$m))return $m[1];
        if(preg_match('/^[0-9]{4,24}$/D',$s))return $s;
        return preg_replace('/\D+/','',$s)??'';
    }

    /** Member-facing VA: always ZJMACS + 10 digits (never JMACC / JMACCS in UI). */
    public static function virtualAccountDisplay(string $raw): string {
        $s=strtoupper(preg_replace('/\s+/','',trim($raw))??'');
        if($s===''||in_array($s,['NOTALLOCATED','NOT_ALLOCATED','ALLOCATIONPENDING'],true))return '';
        if(preg_match('/^ZJMACS([0-9]{10})$/D',$s))return $s;
        $digits='';
        if(preg_match('/^(?:JMACCS|JMACC)([0-9]+)$/D',$s,$m))$digits=$m[1];
        elseif(preg_match('/^[0-9]{10,24}$/D',$s))$digits=$s;
        else{$digits=preg_replace('/\D+/','',$s)??'';}
        if($digits==='')return '';
        $suffix=substr(str_pad($digits,10,'0',STR_PAD_LEFT),-10);
        return 'ZJMACS'.$suffix;
    }
}
