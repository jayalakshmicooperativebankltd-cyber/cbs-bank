<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;

final class TokenCodec {
    public function __construct(private readonly string $secret) {
        if (strlen($secret) < 32) throw new \InvalidArgumentException('JWT/HMAC secret must be at least 32 characters');
    }
    private static function b64e(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function b64d(string $s): string {
        $pad = strlen($s) % 4; if ($pad) $s .= str_repeat('=', 4-$pad);
        $v = base64_decode(strtr($s, '-_', '+/'), true);
        if ($v === false) throw new \RuntimeException('Invalid token encoding');
        return $v;
    }
    public function issue(array $claims, int $ttlSeconds=3600): string {
        $now=time();
        $payload=array_merge($claims,['iat'=>$now,'exp'=>$now+$ttlSeconds,'jti'=>bin2hex(random_bytes(16))]);
        $header=['alg'=>'HS256','typ'=>'JWT'];
        $h=self::b64e(json_encode($header,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $p=self::b64e(json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $sig=self::b64e(hash_hmac('sha256',"$h.$p",$this->secret,true));
        return "$h.$p.$sig";
    }
    public function verify(string $token): array {
        $parts=explode('.',$token);
        if(count($parts)!==3) throw new \RuntimeException('Invalid token format');
        [$h,$p,$s]=$parts;
        $expected=self::b64e(hash_hmac('sha256',"$h.$p",$this->secret,true));
        if(!hash_equals($expected,$s)) throw new \RuntimeException('Invalid token signature');
        $payload=json_decode(self::b64d($p),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($payload)) throw new \RuntimeException('Invalid token payload');
        if(($payload['exp']??0)<time()) throw new \RuntimeException('Token expired');
        return $payload;
    }
}
