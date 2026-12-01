<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class Response {
    public static function json(mixed $data,int $status=200): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        $flags=JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE;
        if(defined('JSON_INVALID_UTF8_SUBSTITUTE')) $flags|=JSON_INVALID_UTF8_SUBSTITUTE;
        $json=json_encode($data,$flags);
        if($json===false){
            $json=json_encode(self::utf8ize($data),$flags);
        }
        echo $json!==false?$json:'{"ok":false,"error":"JSON_ENCODE_FAILED"}';
        exit;
    }
    public static function text(string $text,int $status=200,string $type='text/plain; charset=utf-8'): never {
        http_response_code($status);
        header("Content-Type: $type");
        echo $text;
        exit;
    }
    /** Recursively force strings to valid UTF-8 (handles latin1/binary leftovers from DB recovery). */
    private static function utf8ize(mixed $v): mixed {
        if(is_array($v)){
            $out=[];
            foreach($v as $k=>$x) $out[is_string($k)?self::fix($k):$k]=self::utf8ize($x);
            return $out;
        }
        if(is_string($v)) return self::fix($v);
        return $v;
    }
    private static function fix(string $s): string {
        if($s==='' || preg_match('//u',$s)) return $s;
        if(function_exists('mb_convert_encoding')){
            $try=@mb_convert_encoding($s,'UTF-8','UTF-8,ISO-8859-1,Windows-1252');
            if(is_string($try) && preg_match('//u',$try)) return $try;
        }
        if(function_exists('iconv')){
            $try=@iconv('UTF-8','UTF-8//IGNORE',$s);
            if(is_string($try) && preg_match('//u',$try)) return $try;
        }
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/','',$s) ?? '';
    }
}
