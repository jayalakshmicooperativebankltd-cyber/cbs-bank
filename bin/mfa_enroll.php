<?php
declare(strict_types=1);
$root=dirname(__DIR__);require $root.'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env,MfaService};
if(PHP_SAPI!=='cli'){fwrite(STDERR,"Run from CLI only.\n");exit(2);} 
$username=trim((string)($argv[1]??''));if($username===''){fwrite(STDERR,"Usage: php bin/mfa_enroll.php USERNAME\n");exit(2);} 
$db=Database::fromEnv();$u=$db->fetchOne("SELECT id,username,role FROM users WHERE username=? AND active=1",[$username]);if(!$u){fwrite(STDERR,"User not found.\n");exit(2);} 
$secret=MfaService::generateSecret();$enc=MfaService::encryptSecret($secret,Env::get('APP_SECRET','')??'');$db->execute("UPDATE users SET mfa_secret_enc=?,mfa_enabled=0 WHERE id=?",[$enc,$u['id']]);
$uri=MfaService::otpauthUri('Jayalakshmi Society',(string)$u['username'],$secret);
echo "MFA enrollment for {$u['username']} ({$u['role']})\n";echo "Secret: $secret\n";echo "Authenticator URI: $uri\n";echo "Add this account to your authenticator, then enter the current 6-digit code: ";
$code=trim((string)fgets(STDIN));if(!MfaService::verifyAt($secret,$code,time(),1)){fwrite(STDERR,"Invalid code. MFA remains disabled. Run again.\n");exit(1);} 
$db->execute("UPDATE users SET mfa_enabled=1 WHERE id=?",[$u['id']]);$db->execute("UPDATE api_tokens SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL",[$u['id']]);echo "MFA enabled successfully.\n";
