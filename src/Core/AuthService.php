<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
use Jayalakshmi\Domain\BranchPolicy;
use Jayalakshmi\Domain\EmployeeRoleService;

final class AuthService {
    private TokenCodec $codec;
    public function __construct(private Database $db){$this->codec=new TokenCodec(Env::get('APP_SECRET','')??'');}
    public static function hashPassword(string $password): string {
        if(strlen($password)<12) throw new \InvalidArgumentException('Password must be at least 12 characters');
        $algo=defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_BCRYPT;
        return password_hash($password,$algo);
    }
    private function issueAccess(array $u): array {
        $claims=['sub'=>(int)$u['id'],'role'=>(string)$u['role'],'branch_id'=>$u['branch_id']===null?null:(int)$u['branch_id'],'customer_id'=>$u['customer_id']===null?null:(int)$u['customer_id'],'username'=>$u['username']];
        $token=$this->codec->issue($claims,Env::int('TOKEN_TTL_SECONDS',3600));$payload=$this->codec->verify($token);
        $this->db->execute("INSERT INTO api_tokens(jti,user_id,expires_at) VALUES(?,?,FROM_UNIXTIME(?))",[$payload['jti'],$u['id'],$payload['exp']]);
        return ['access_token'=>$token,'token_type'=>'bearer','expires_in'=>Env::int('TOKEN_TTL_SECONDS',3600),'user'=>$claims];
    }
    /** Login locks are stored with gmdate(), so compare them as UTC. */
    private function lockActive(mixed $until): bool {
        if($until===null || $until==='') return false;
        $ts=strtotime(((string)$until).' UTC');
        return $ts!==false && $ts>time();
    }
    private function findActiveUser(string $identifier): ?array {
        $identifier=trim($identifier); if($identifier==='') return null;
        $upper=strtoupper($identifier);
        $digits=preg_replace('/^JLCIF/i','',$upper);
        $candidates=array_values(array_unique(array_filter([
            $identifier,
            $upper,
            $digits,
            $digits!==''&&$digits!==$upper?'JLCIF'.$digits:null,
        ],static fn($v)=>$v!==null&&$v!=='')));
        foreach($candidates as $cand){
            $u=$this->db->fetchOne("SELECT * FROM users WHERE username=? AND active=1 LIMIT 1",[$cand]);
            if($u) return $u;
            $u=$this->db->fetchOne("SELECT * FROM users WHERE UPPER(username)=UPPER(?) AND active=1 LIMIT 1",[$cand]);
            if($u) return $u;
        }
        foreach($candidates as $cand){
            $c=$this->db->fetchOne("SELECT id FROM customers WHERE cif=? LIMIT 1",[$cand]);
            if(!$c)$c=$this->db->fetchOne("SELECT id FROM customers WHERE UPPER(cif)=UPPER(?) LIMIT 1",[$cand]);
            if(!$c && $digits!=='' && $digits!==$cand)$c=$this->db->fetchOne("SELECT id FROM customers WHERE cif=? OR cif=? OR UPPER(cif)=UPPER(?) LIMIT 1",['JLCIF'.$digits,$digits,$cand]);
            if(!$c) continue;
            $u=$this->db->fetchOne("SELECT * FROM users WHERE customer_id=? AND role='CUSTOMER' AND active=1 LIMIT 1",[(int)$c['id']]);
            if($u) return $u;
        }
        return null;
    }
    public function login(string $username,string $password,string $ip='unknown'): array {
        (new RateLimiter($this->db))->hit('login:'.hash('sha256',$ip.'|'.strtolower($username)),10,900);
        $u=$this->findActiveUser($username);
        if(!$u){
            // Surface locked/inactive CUSTOMER logins instead of a generic miss
            $upper=strtoupper(trim($username));
            $digits=preg_replace('/^JLCIF/i','',$upper);
            $cands=array_values(array_unique(array_filter([$username,$upper,$digits,$digits!==''?'JLCIF'.$digits:null])));
            foreach($cands as $cand){
                $inactive=$this->db->fetchOne("SELECT id,active,locked_until FROM users WHERE (username=? OR UPPER(username)=UPPER(?)) AND role='CUSTOMER' LIMIT 1",[$cand,$cand]);
                if(!$inactive){
                    $c=$this->db->fetchOne("SELECT id FROM customers WHERE cif=? OR UPPER(cif)=UPPER(?) LIMIT 1",[$cand,$cand]);
                    if($c)$inactive=$this->db->fetchOne("SELECT id,active,locked_until FROM users WHERE customer_id=? AND role='CUSTOMER' LIMIT 1",[(int)$c['id']]);
                }
                if($inactive){
                    if($this->lockActive($inactive['locked_until']??null)) throw new HttpException(423,'Account temporarily locked after repeated login failures. Use Super Admin → Customer Login Management → Reset Access, or wait and retry.');
                    if(!(bool)$inactive['active']) throw new HttpException(403,'Customer login is locked. Use Super Admin → Customer Login Management → Reset Access.');
                    break;
                }
            }
        }
        if($u && $this->lockActive($u['locked_until']??null)){
            $msg=($u['role']??'')==='CUSTOMER'
                ? 'Account temporarily locked after repeated login failures. Use Super Admin → Customer Login Management → Reset Access, or wait and retry.'
                : 'Account temporarily locked after repeated login failures. Wait 15 minutes and try again.';
            throw new HttpException(423,$msg);
        }
        if(!$u || !password_verify($password,(string)$u['password_hash'])){
            if($u){$n=(int)($u['failed_login_count']??0)+1;$lock=$n>=5?gmdate('Y-m-d H:i:s',time()+900):null;$this->db->execute("UPDATE users SET failed_login_count=?,locked_until=? WHERE id=?",[$n,$lock,$u['id']]);}
            usleep(random_int(50000,120000));
            $msg=($u && ($u['role']??'')==='CUSTOMER')
                ? 'Invalid credentials. Use full CIF (or digits only) and the password from Customer Login Management / Reset Access.'
                : 'Invalid credentials.';
            throw new HttpException(401,$msg);
        }
        $this->db->execute("UPDATE users SET failed_login_count=0,locked_until=NULL,last_login_at=NOW() WHERE id=?",[$u['id']]);
        if(self::mfaBlocks((string)($u['role']??''),(bool)($u['mfa_enabled']??false),Env::get('MFA_ENFORCE'),Env::get('APP_ENV','production')??'production'))throw new HttpException(403,'MFA enrollment required');
        if((bool)($u['mfa_enabled']??false)){
            $challenge=$this->codec->issue(['sub'=>(int)$u['id'],'stage'=>'mfa','username'=>$u['username']],300);
            return ['mfa_required'=>true,'challenge_token'=>$challenge,'expires_in'=>300,'user'=>['username'=>$u['username'],'role'=>$u['role']]];
        }
        $out=$this->issueAccess($u);
        $out['user']=EmployeeRoleService::hydrate($this->db,array_merge($u,$out['user']));
        return $out;
    }
    /** Privileged roles without MFA are refused. MFA_ENFORCE=0/1 overrides; default on in production only. Enroll with bin/mfa_enroll.php. */
    public static function mfaBlocks(string $role,bool $mfaEnabled,?string $enforce,string $appEnv): bool {
        $on=$enforce!==null&&$enforce!==''?filter_var($enforce,FILTER_VALIDATE_BOOLEAN):$appEnv==='production';
        return $on&&!$mfaEnabled&&in_array($role,['SUPER_ADMIN','ADMIN'],true);
    }
    public function verifyMfa(string $challenge,string $code): array {
        try{$p=$this->codec->verify($challenge);}catch(\Throwable $e){throw new HttpException(401,'Invalid or expired MFA challenge');}
        if(($p['stage']??'')!=='mfa')throw new HttpException(401,'Invalid MFA challenge stage');
        $u=$this->db->fetchOne("SELECT * FROM users WHERE id=? AND active=1",[(int)($p['sub']??0)]);if(!$u||!(bool)$u['mfa_enabled']||empty($u['mfa_secret_enc']))throw new HttpException(401,'MFA is not configured');
        try{$secret=MfaService::decryptSecret((string)$u['mfa_secret_enc'],Env::get('APP_SECRET','')??'');}catch(\Throwable){throw new HttpException(500,'MFA configuration unavailable');}
        if(!MfaService::verifyAt($secret,trim($code),time(),1))throw new HttpException(401,'Invalid authenticator code');
        $out=$this->issueAccess($u);
        $out['user']=EmployeeRoleService::hydrate($this->db,array_merge($u,$out['user']));
        return $out;
    }
    public function setupMfa(array $u): array {
        $secret=MfaService::generateSecret();$enc=MfaService::encryptSecret($secret,Env::get('APP_SECRET','')??'');$this->db->execute("UPDATE users SET mfa_secret_enc=?,mfa_enabled=0 WHERE id=?",[$enc,$u['id']]);
        return ['secret'=>$secret,'otpauth_uri'=>MfaService::otpauthUri('Jayalakshmi CBS',(string)$u['username'],$secret),'status'=>'PENDING_CONFIRMATION'];
    }
    public function enableMfa(array $u,string $code): array {
        $r=$this->db->fetchOne("SELECT mfa_secret_enc FROM users WHERE id=?",[$u['id']]);if(!$r||empty($r['mfa_secret_enc']))throw new HttpException(400,'Run MFA setup first');$secret=MfaService::decryptSecret((string)$r['mfa_secret_enc'],Env::get('APP_SECRET','')??'');if(!MfaService::verifyAt($secret,trim($code),time(),1))throw new HttpException(400,'Invalid authenticator code');$this->db->execute("UPDATE users SET mfa_enabled=1 WHERE id=?",[$u['id']]);$this->revokeOtherTokens((int)$u['id']);return ['mfa_enabled'=>true];
    }
    public function disableMfa(array $u,string $code): array {
        $r=$this->db->fetchOne("SELECT mfa_secret_enc,mfa_enabled FROM users WHERE id=?",[$u['id']]);if(!$r||(bool)$r['mfa_enabled']===false)throw new HttpException(400,'MFA is not enabled');$secret=MfaService::decryptSecret((string)$r['mfa_secret_enc'],Env::get('APP_SECRET','')??'');if(!MfaService::verifyAt($secret,trim($code),time(),1))throw new HttpException(400,'Invalid authenticator code');$this->db->execute("UPDATE users SET mfa_enabled=0,mfa_secret_enc=NULL WHERE id=?",[$u['id']]);$this->revokeOtherTokens((int)$u['id']);return ['mfa_enabled'=>false];
    }
    private function revokeOtherTokens(int $userId): void {$this->db->execute("UPDATE api_tokens SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL",[$userId]);}
    public function current(Request $r): array {
        $auth=$r->header('authorization','')??'';if(!preg_match('/^Bearer\s+(.+)$/i',$auth,$m))throw new HttpException(401,'Bearer token required');
        try{$p=$this->codec->verify(trim($m[1]));}catch(\Throwable $e){throw new HttpException(401,$e->getMessage());}
        if(isset($p['stage']))throw new HttpException(401,'MFA challenge token cannot access APIs');
        $tok=$this->db->fetchOne("SELECT revoked_at FROM api_tokens WHERE jti=? AND user_id=? AND expires_at>NOW()",[$p['jti']??'',(int)($p['sub']??0)]);if(!$tok||$tok['revoked_at']!==null)throw new HttpException(401,'Token revoked or unknown');
        try{$u=$this->db->fetchOne("SELECT id,username,role,branch_id,customer_id,display_name,active,mfa_enabled,employee_role_id FROM users WHERE id=?",[(int)$p['sub']]);}catch(\Throwable){$u=$this->db->fetchOne("SELECT id,username,role,branch_id,customer_id,display_name,active,mfa_enabled FROM users WHERE id=?",[(int)$p['sub']]);}if(!$u||!(bool)$u['active'])throw new HttpException(401,'User inactive');
        $u['id']=(int)$u['id'];$u['branch_id']=$u['branch_id']===null?null:(int)$u['branch_id'];$u['customer_id']=$u['customer_id']===null?null:(int)$u['customer_id'];$u['mfa_enabled']=(bool)($u['mfa_enabled']??false);try{$kind=$this->db->fetchOne("SELECT login_account_type FROM users WHERE id=?",[(int)$u['id']]);$u['login_account_type']=$kind['login_account_type']??null;}catch(\Throwable){$u['login_account_type']=null;}
        return EmployeeRoleService::hydrate($this->db,$u);
    }
    public function require(Request $r,array $roles): array {$u=$this->current($r);if($u['role']==='SUPER_ADMIN')return $u;if(!in_array($u['role'],$roles,true))throw new HttpException(403,'Role not permitted');return $u;}
    public function branch(array $u,?int $branch): void {try{BranchPolicy::assertAccess($u,$branch);}catch(\Throwable $e){throw new HttpException(403,$e->getMessage());}}
}
