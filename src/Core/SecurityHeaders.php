<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class SecurityHeaders {
    public static function apply(): void {
        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
        header('X-Frame-Options: DENY');
        if((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') || Env::bool('FORCE_HTTPS',false)) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        header('Cache-Control: no-store');
    }
    public static function cors(Request $r): void {
        $origin=$r->header('origin'); if(!$origin) return;
        $allowed=array_filter(array_map('trim',explode(',',Env::get('CORS_ALLOWED_ORIGINS','')??'')));
        if(in_array($origin,$allowed,true)){
            header("Access-Control-Allow-Origin: $origin"); header('Vary: Origin');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key, X-Webhook-Signature, X-Event-Id');
            header('Access-Control-Allow-Methods: GET,POST,PATCH,DELETE,OPTIONS'); header('Access-Control-Max-Age: 600');
        }
    }
}
