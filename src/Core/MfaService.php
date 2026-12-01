<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;

final class MfaService {
    private const ALPHABET='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public static function base32Encode(string $raw): string {
        $bits=''; foreach(str_split($raw) as $c)$bits.=str_pad(decbin(ord($c)),8,'0',STR_PAD_LEFT);
        $out=''; for($i=0;$i<strlen($bits);$i+=5){$chunk=substr($bits,$i,5);if(strlen($chunk)<5)$chunk=str_pad($chunk,5,'0');$out.=self::ALPHABET[bindec($chunk)];}
        return $out;
    }
    public static function base32Decode(string $encoded): string {
        $encoded=strtoupper(preg_replace('/[^A-Z2-7]/','',$encoded)??''); $bits='';
        for($i=0;$i<strlen($encoded);$i++){ $p=strpos(self::ALPHABET,$encoded[$i]); if($p===false) throw new \InvalidArgumentException('Invalid Base32 secret'); $bits.=str_pad(decbin($p),5,'0',STR_PAD_LEFT); }
        $out=''; for($i=0;$i+8<=strlen($bits);$i+=8)$out.=chr(bindec(substr($bits,$i,8))); return $out;
    }
    public static function generateSecret(int $bytes=20): string { return self::base32Encode(random_bytes(max(16,$bytes))); }
    public static function totpAt(string $secret,int $unixTime,int $digits=6,int $period=30): string {
        $counter=intdiv($unixTime,$period); $bin=pack('N2',($counter>>32)&0xffffffff,$counter&0xffffffff); $hash=hash_hmac('sha1',$bin,self::base32Decode($secret),true); $offset=ord($hash[19])&0x0f; $num=((ord($hash[$offset])&0x7f)<<24)|(ord($hash[$offset+1])<<16)|(ord($hash[$offset+2])<<8)|ord($hash[$offset+3]); $mod=10**$digits; return str_pad((string)($num%$mod),$digits,'0',STR_PAD_LEFT);
    }
    public static function verifyAt(string $secret,string $code,int $unixTime, int $window=1): bool {
        if(!preg_match('/^\d{6}$/',$code))return false; for($w=-$window;$w<=$window;$w++)if(hash_equals(self::totpAt($secret,$unixTime+$w*30,6),$code))return true; return false;
    }
    public static function encryptSecret(string $secret,string $appSecret): string {
        if(strlen($appSecret)<32)throw new \RuntimeException('APP_SECRET is too weak for MFA secret encryption'); $key=hash('sha256',$appSecret,true);$iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($secret,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'JAYALAKSHMI-CBS-MFA');if($cipher===false)throw new \RuntimeException('MFA secret encryption failed');return base64_encode($iv.$tag.$cipher);
    }
    public static function decryptSecret(string $encoded,string $appSecret): string {
        $raw=base64_decode($encoded,true);if($raw===false||strlen($raw)<29)throw new \RuntimeException('Invalid encrypted MFA secret');$iv=substr($raw,0,12);$tag=substr($raw,12,16);$cipher=substr($raw,28);$key=hash('sha256',$appSecret,true);$plain=openssl_decrypt($cipher,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'JAYALAKSHMI-CBS-MFA');if($plain===false)throw new \RuntimeException('MFA secret decryption failed');return $plain;
    }
    public static function otpauthUri(string $issuer,string $username,string $secret): string { return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($username).'?secret='.rawurlencode($secret).'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits=6&period=30'; }
}
