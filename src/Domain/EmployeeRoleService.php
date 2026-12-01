<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\AuthService;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\HttpException;
final class EmployeeRoleService {
    private AuditService $audit;
    public function __construct(private Database $db){$this->audit=new AuditService($db);}

    public function ensureSchema(): void {
        $pdo=$this->db->pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_roles (
            id INTEGER NOT NULL AUTO_INCREMENT,
            role_code VARCHAR(32) NOT NULL,
            role_name VARCHAR(96) NOT NULL,
            department VARCHAR(96) NOT NULL,
            designation VARCHAR(96) NOT NULL,
            branch_scope VARCHAR(24) NOT NULL DEFAULT 'OWN_BRANCH',
            status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE',
            created_by INTEGER,
            updated_by INTEGER,
            created_at DATETIME,
            updated_at DATETIME,
            PRIMARY KEY (id),
            UNIQUE KEY uk_employee_roles_code (role_code)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_role_permissions (
            id INTEGER NOT NULL AUTO_INCREMENT,
            role_id INTEGER NOT NULL,
            module_code VARCHAR(32) NOT NULL,
            can_view TINYINT(1) NOT NULL DEFAULT 0,
            can_create TINYINT(1) NOT NULL DEFAULT 0,
            can_edit TINYINT(1) NOT NULL DEFAULT 0,
            can_approve TINYINT(1) NOT NULL DEFAULT 0,
            can_delete TINYINT(1) NOT NULL DEFAULT 0,
            can_print TINYINT(1) NOT NULL DEFAULT 0,
            can_export TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uk_employee_role_module (role_id, module_code)
        )");
        $col=$this->db->fetchOne("SHOW COLUMNS FROM users LIKE 'employee_role_id'");
        if(!$col) $pdo->exec("ALTER TABLE users ADD COLUMN employee_role_id INTEGER NULL");
        foreach([
            'can_view'=>"ALTER TABLE employee_role_permissions ADD COLUMN can_view TINYINT(1) NOT NULL DEFAULT 0",
            'can_create'=>"ALTER TABLE employee_role_permissions ADD COLUMN can_create TINYINT(1) NOT NULL DEFAULT 0",
            'can_edit'=>"ALTER TABLE employee_role_permissions ADD COLUMN can_edit TINYINT(1) NOT NULL DEFAULT 0",
            'can_approve'=>"ALTER TABLE employee_role_permissions ADD COLUMN can_approve TINYINT(1) NOT NULL DEFAULT 0",
            'can_delete'=>"ALTER TABLE employee_role_permissions ADD COLUMN can_delete TINYINT(1) NOT NULL DEFAULT 0",
            'can_print'=>"ALTER TABLE employee_role_permissions ADD COLUMN can_print TINYINT(1) NOT NULL DEFAULT 0",
            'can_export'=>"ALTER TABLE employee_role_permissions ADD COLUMN can_export TINYINT(1) NOT NULL DEFAULT 0",
        ] as $colName=>$ddl){
            if(!$this->db->fetchOne("SHOW COLUMNS FROM employee_role_permissions LIKE ".$pdo->quote($colName))) $pdo->exec($ddl);
        }
        foreach([
            'department'=>"ALTER TABLE employee_roles ADD COLUMN department VARCHAR(96) NOT NULL DEFAULT ''",
            'designation'=>"ALTER TABLE employee_roles ADD COLUMN designation VARCHAR(96) NOT NULL DEFAULT ''",
            'branch_scope'=>"ALTER TABLE employee_roles ADD COLUMN branch_scope VARCHAR(24) NOT NULL DEFAULT 'OWN_BRANCH'",
            'status'=>"ALTER TABLE employee_roles ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT 'ACTIVE'",
            'updated_by'=>"ALTER TABLE employee_roles ADD COLUMN updated_by INTEGER NULL",
            'updated_at'=>"ALTER TABLE employee_roles ADD COLUMN updated_at DATETIME NULL",
        ] as $colName=>$ddl){
            if(!$this->db->fetchOne("SHOW COLUMNS FROM employee_roles LIKE ".$pdo->quote($colName))) $pdo->exec($ddl);
        }
        if($this->db->fetchOne("SHOW COLUMNS FROM employee_roles LIKE 'active'")){
            $pdo->exec("UPDATE employee_roles SET status=CASE WHEN COALESCE(active,1)=0 THEN 'DISABLED' ELSE 'ACTIVE' END WHERE status IS NULL OR status=''");
        }
        $pdo->exec("UPDATE employee_roles SET department=CASE WHEN department='' THEN 'Operations' ELSE department END, designation=CASE WHEN designation='' THEN role_name ELSE designation END");
        $this->seedExampleRoles();
        // Member search is read-only over the same records as Customers, so roles that
        // could already view customers keep working. INSERT IGNORE keeps later Super Admin edits.
        $pdo->exec("INSERT IGNORE INTO employee_role_permissions(role_id,module_code,can_view,can_print,can_export) SELECT role_id,'members',can_view,can_print,can_export FROM employee_role_permissions WHERE module_code='customers'");
        // Opening accounts used to live on Customers & Accounts; copy the full grant so existing roles keep the new Accounts menu.
        $pdo->exec("INSERT IGNORE INTO employee_role_permissions(role_id,module_code,can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export) SELECT role_id,'accounts',can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export FROM employee_role_permissions WHERE module_code='customers'");
        $pdo->exec("INSERT IGNORE INTO employee_role_permissions(role_id,module_code,can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export) SELECT role_id,'product-ledgers',can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export FROM employee_role_permissions WHERE module_code='accounts'");
        $pdo->exec("INSERT IGNORE INTO employee_role_permissions(role_id,module_code,can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export) SELECT role_id,'ledger-lists',can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export FROM employee_role_permissions WHERE module_code='product-ledgers'");
        $pdo->exec("INSERT IGNORE INTO employee_role_permissions(role_id,module_code,can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export) SELECT role_id,'qr-service',can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export FROM employee_role_permissions WHERE module_code='product-ledgers'");
    }

    public function auditTrail(array $u): array {
        $this->assertSuperAdmin($u);
        return $this->db->fetchAll("SELECT id,actor_user_id,action,entity_type,entity_id,details,created_at FROM audit_events WHERE entity_type IN ('EMPLOYEE_ROLE','EMPLOYEE') ORDER BY id DESC LIMIT 200");
    }

    public function setRoleStatus(int $id,string $status,array $u): array {
        $this->assertSuperAdmin($u);
        $status=strtoupper(trim($status));
        if(!in_array($status,['ACTIVE','DISABLED'],true)) throw new HttpException(400,'Status must be ACTIVE or DISABLED');
        $r=$this->db->fetchOne("SELECT * FROM employee_roles WHERE id=?",[$id]);
        if(!$r) throw new HttpException(404,'Employee role not found');
        $this->db->execute("UPDATE employee_roles SET status=?,updated_by=?,updated_at=NOW() WHERE id=?",[$status,$u['id'],$id]);
        $this->audit->add($u['id'],$status==='DISABLED'?'DISABLE':'ENABLE','EMPLOYEE_ROLE',$id,['role_code'=>$r['role_code'],'status'=>$status]);
        return ['id'=>$id,'status'=>$status];
    }

    public function modules(): array {
        $out=[];
        foreach(PermissionPolicy::MODULES as $code=>$name) $out[]=['code'=>$code,'name'=>$name];
        return $out;
    }

    public function listRoles(array $u,bool $activeOnly=false): array {
        $this->assertCanReadRoles($u);
        $sql="SELECT * FROM employee_roles";
        $p=[];
        if($activeOnly || ($u['role']??'')!=='SUPER_ADMIN'){$sql.=" WHERE status='ACTIVE'";}
        $rows=$this->db->fetchAll($sql.' ORDER BY role_name',$p);
        foreach($rows as &$r) $r['permissions']=$this->permissionsFor((int)$r['id']);
        return $rows;
    }

    public function getRole(int $id,array $u): array {
        $this->assertCanReadRoles($u);
        $r=$this->db->fetchOne("SELECT * FROM employee_roles WHERE id=?",[$id]);
        if(!$r) throw new HttpException(404,'Employee role not found');
        if(($u['role']??'')!=='SUPER_ADMIN' && $r['status']!=='ACTIVE') throw new HttpException(403,'Access Denied');
        $r['permissions']=$this->permissionsFor($id);
        return $r;
    }

    public function saveRole(array $x,array $u,?int $id=null): array {
        $this->assertSuperAdmin($u);
        try{Util::requireKeys($x,['role_code','role_name','department','designation','branch_scope']);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}
        $code=strtoupper(preg_replace('/[^A-Z0-9_]/','',str_replace(' ','',trim((string)$x['role_code']))));
        if($code===''||strlen($code)>32) throw new HttpException(400,'Valid role code required');
        $name=trim((string)$x['role_name']);
        $dept=trim((string)$x['department']);
        $desig=trim((string)$x['designation']);
        $scope=strtoupper(trim((string)$x['branch_scope']));
        if(!in_array($scope,['ALL','OWN_BRANCH','ASSIGNED_BRANCH'],true)) throw new HttpException(400,'Branch scope must be ALL, OWN_BRANCH or ASSIGNED_BRANCH');
        if($name===''||$dept===''||$desig==='') throw new HttpException(400,'Role name, department and designation are required');
        $dup=$this->db->fetchOne("SELECT id FROM employee_roles WHERE role_code=? AND id<>?",[$code,(int)($id??0)]);
        if($dup) throw new HttpException(409,'Role code already exists');
        if($id){
            $cur=$this->db->fetchOne("SELECT * FROM employee_roles WHERE id=?",[$id]);
            if(!$cur) throw new HttpException(404,'Employee role not found');
            $this->db->execute("UPDATE employee_roles SET role_code=?,role_name=?,department=?,designation=?,branch_scope=?,updated_by=?,updated_at=NOW() WHERE id=?",[$code,$name,$dept,$desig,$scope,$u['id'],$id]);
            $this->replacePermissions($id,(array)($x['permissions']??[]));
            $this->audit->add($u['id'],'UPDATE','EMPLOYEE_ROLE',$id,['role_code'=>$code,'permissions'=>$x['permissions']??[]]);
            return $this->getRole($id,$u);
        }
        $newId=$this->db->insert("INSERT INTO employee_roles(role_code,role_name,department,designation,branch_scope,status,created_by,updated_by,created_at,updated_at) VALUES(?,?,?,?,?,'ACTIVE',?,?,NOW(),NOW())",[$code,$name,$dept,$desig,$scope,$u['id'],$u['id']]);
        $this->replacePermissions($newId,(array)($x['permissions']??[]));
        $this->audit->add($u['id'],'CREATE','EMPLOYEE_ROLE',$newId,['role_code'=>$code,'permissions'=>$x['permissions']??[]]);
        return $this->getRole($newId,$u);
    }

    public function disableRole(int $id,array $u): array {
        $this->assertSuperAdmin($u);
        $r=$this->db->fetchOne("SELECT * FROM employee_roles WHERE id=?",[$id]);
        if(!$r) throw new HttpException(404,'Employee role not found');
        $this->db->execute("UPDATE employee_roles SET status='DISABLED',updated_by=?,updated_at=NOW() WHERE id=?",[$u['id'],$id]);
        $this->audit->add($u['id'],'DISABLE','EMPLOYEE_ROLE',$id,['role_code'=>$r['role_code']]);
        return ['id'=>$id,'status'=>'DISABLED'];
    }

    public function listEmployees(array $u): array {
        $sql="SELECT u.id,u.username,u.display_name,u.role,u.branch_id,u.employee_role_id,u.active,u.last_login_at,u.created_at,b.code branch_code,b.name branch_name,er.role_code,er.role_name,er.department,er.designation
              FROM users u
              LEFT JOIN branches b ON b.id=u.branch_id
              LEFT JOIN employee_roles er ON er.id=u.employee_role_id
              WHERE u.role NOT IN ('SUPER_ADMIN','CUSTOMER')";
        $p=[];
        if(($u['role']??'')!=='SUPER_ADMIN'){
            $this->assertBranch($u,(int)($u['branch_id']??0));
            $sql.=" AND u.branch_id=? AND u.role<>'ADMIN' AND (u.employee_role_id IS NOT NULL OR u.role IN ('STAFF','CHECKER','AUDITOR','COLLECTION'))";
            $p[]=(int)$u['branch_id'];
        }
        return $this->db->fetchAll($sql.' ORDER BY b.code,u.username',$p);
    }

    public function createEmployee(array $x,array $u): array {
        try{Util::requireKeys($x,['username','password','employee_role_id']);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}
        $this->assertStaffPermission($u,'create');
        $roleId=(int)$x['employee_role_id'];
        $er=$this->db->fetchOne("SELECT * FROM employee_roles WHERE id=?",[$roleId]);
        if(!$er) throw new HttpException(404,'Employee role not found');
        if($er['status']!=='ACTIVE') throw new HttpException(400,'Employee role is disabled');
        if(($u['role']??'')!=='SUPER_ADMIN'){
            $branch=(int)$u['branch_id'];
            $this->assertBranch($u,$branch);
        } else {
            $branch=(int)($x['branch_id']??0);
            if($branch<=0) throw new HttpException(400,'Branch required');
            if(!$this->db->fetchOne("SELECT id FROM branches WHERE id=? AND active=1",[$branch])) throw new HttpException(404,'Branch not found');
        }
        $username=trim((string)$x['username']);
        if($username==='') throw new HttpException(400,'Username required');
        if($this->db->fetchOne("SELECT id FROM users WHERE username=?",[$username])) throw new HttpException(409,'Username already exists');
        try{$hash=AuthService::hashPassword((string)$x['password']);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}
        $systemRole=$this->legacyRole((string)$er['role_code']);
        $display=trim((string)($x['display_name']??$er['role_name']));
        $id=$this->db->insert("INSERT INTO users(username,password_hash,role,branch_id,customer_id,display_name,active,employee_role_id,created_at) VALUES(?,?,?,?,NULL,?,1,?,NOW())",[$username,$hash,$systemRole,$branch,$display,$roleId]);
        $this->audit->add($u['id'],'CREATE','EMPLOYEE',$id,['username'=>$username,'employee_role_id'=>$roleId,'role_code'=>$er['role_code'],'branch_id'=>$branch,'system_role'=>$systemRole]);
        return ['id'=>$id,'username'=>$username,'role'=>$systemRole,'employee_role_id'=>$roleId,'role_code'=>$er['role_code'],'role_name'=>$er['role_name'],'branch_id'=>$branch,'status'=>'ACTIVE'];
    }

    public function updateEmployee(int $id,array $x,array $u): array {
        $this->assertStaffPermission($u,'edit');
        $row=$this->db->fetchOne("SELECT * FROM users WHERE id=?",[$id]);
        if(!$row) throw new HttpException(404,'Employee not found');
        if(in_array($row['role'],['SUPER_ADMIN','CUSTOMER'],true)) throw new HttpException(403,'Access Denied');
        $branch=(int)($x['branch_id']??$row['branch_id']);
        if($branch<=0||!$this->db->fetchOne("SELECT id FROM branches WHERE id=? AND active=1",[$branch])) throw new HttpException(400,'Branch required');
        $display=trim((string)($x['display_name']??$row['display_name']));
        $roleId=$row['employee_role_id']!==null?(int)$row['employee_role_id']:null;
        $systemRole=(string)$row['role'];
        if($systemRole!=='ADMIN'){
            $roleId=(int)($x['employee_role_id']??0);
            $er=$this->db->fetchOne("SELECT * FROM employee_roles WHERE id=?",[$roleId]);
            if(!$er||$er['status']!=='ACTIVE') throw new HttpException(400,'Active employee role required');
            $systemRole=$this->legacyRole((string)$er['role_code']);
        }
        $pass=trim((string)($x['password']??''));
        if($pass!==''){
            try{$hash=AuthService::hashPassword($pass);}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}
            $this->db->execute("UPDATE users SET display_name=?,branch_id=?,employee_role_id=?,role=?,password_hash=? WHERE id=?",[$display,$branch,$roleId,$systemRole,$hash,$id]);
        }else{
            $this->db->execute("UPDATE users SET display_name=?,branch_id=?,employee_role_id=?,role=? WHERE id=?",[$display,$branch,$roleId,$systemRole,$id]);
        }
        $this->audit->add($u['id'],'UPDATE','EMPLOYEE',$id,['username'=>$row['username'],'branch_id'=>$branch,'employee_role_id'=>$roleId,'role'=>$systemRole]);
        return ['id'=>$id,'username'=>$row['username'],'status'=>'UPDATED'];
    }

    public function disableEmployee(int $id,array $u): array {
        $this->assertStaffPermission($u,'edit');
        $row=$this->db->fetchOne("SELECT * FROM users WHERE id=?",[$id]);
        if(!$row) throw new HttpException(404,'Employee not found');
        if(in_array($row['role'],['SUPER_ADMIN','ADMIN'],true)) throw new HttpException(403,'Access Denied');
        if(($u['role']??'')!=='SUPER_ADMIN') $this->assertBranch($u,(int)$row['branch_id']);
        $this->db->execute("UPDATE users SET active=0 WHERE id=?",[$id]);
        $this->db->execute("UPDATE api_tokens SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL",[$id]);
        $this->audit->add($u['id'],'DISABLE','EMPLOYEE',$id,['username'=>$row['username'],'branch_id'=>$row['branch_id']]);
        return ['id'=>$id,'status'=>'DISABLED'];
    }

    public static function hydrate(Database $db,array $u): array {
        $bid=isset($u['branch_id'])&&$u['branch_id']!==null?(int)$u['branch_id']:0;
        if($bid>0 && empty($u['branch_code'])){
            $b=$db->fetchOne('SELECT code,name FROM branches WHERE id=?',[$bid]);
            if($b){$u['branch_code']=$b['code'];$u['branch_name']=$b['name'];}
        }
        $roleId=isset($u['employee_role_id'])&&$u['employee_role_id']!==null?(int)$u['employee_role_id']:0;
        $u['employee_role_id']=$roleId>0?$roleId:null;
        $u['permissions']=[];
        $u['employee_role_code']=null;
        $u['employee_role_name']=null;
        $u['employee_role_status']=null;
        $u['department']=null;
        $u['designation']=null;
        $u['branch_scope']=null;
        if($roleId<=0) return $u;
        $r=$db->fetchOne("SELECT * FROM employee_roles WHERE id=?",[$roleId]);
        if(!$r) return $u;
        $u['employee_role_code']=$r['role_code'];
        $u['employee_role_name']=$r['role_name'];
        $u['employee_role_status']=$r['status'];
        $u['department']=$r['department'];
        $u['designation']=$r['designation'];
        $u['branch_scope']=$r['branch_scope'];
        $rows=$db->fetchAll("SELECT * FROM employee_role_permissions WHERE role_id=?",[$roleId]);
        $perms=[];
        foreach($rows as $row){
            $perms[strtolower((string)$row['module_code'])]=[
                'view'=>(bool)$row['can_view'],
                'create'=>(bool)$row['can_create'],
                'edit'=>(bool)$row['can_edit'],
                'approve'=>(bool)$row['can_approve'],
                'delete'=>(bool)$row['can_delete'],
                'print'=>(bool)$row['can_print'],
                'export'=>(bool)$row['can_export'],
            ];
        }
        $u['permissions']=$perms;
        return $u;
    }

    private function permissionsFor(int $roleId): array {
        $rows=$this->db->fetchAll("SELECT * FROM employee_role_permissions WHERE role_id=?",[$roleId]);
        $map=[];
        foreach($rows as $row){
            $map[strtolower((string)$row['module_code'])]=[
                'view'=>(int)$row['can_view'],
                'create'=>(int)$row['can_create'],
                'edit'=>(int)$row['can_edit'],
                'approve'=>(int)$row['can_approve'],
                'delete'=>(int)$row['can_delete'],
                'print'=>(int)$row['can_print'],
                'export'=>(int)$row['can_export'],
            ];
        }
        $out=[];
        foreach(PermissionPolicy::MODULES as $code=>$_){
            $out[$code]=$map[$code]??['view'=>0,'create'=>0,'edit'=>0,'approve'=>0,'delete'=>0,'print'=>0,'export'=>0];
        }
        return $out;
    }

    private function replacePermissions(int $roleId,array $permissions): void {
        $this->db->execute("DELETE FROM employee_role_permissions WHERE role_id=?",[$roleId]);
        foreach(PermissionPolicy::MODULES as $code=>$_){
            $p=$permissions[$code]??[];
            $this->db->insert("INSERT INTO employee_role_permissions(role_id,module_code,can_view,can_create,can_edit,can_approve,can_delete,can_print,can_export) VALUES(?,?,?,?,?,?,?,?,?)",[
                $roleId,$code,
                $this->flag($p,'view'),$this->flag($p,'create'),$this->flag($p,'edit'),
                $this->flag($p,'approve'),$this->flag($p,'delete'),$this->flag($p,'print'),$this->flag($p,'export'),
            ]);
        }
    }

    private function flag(array $p,string $key): int {
        $v=$p[$key]??$p['can_'.$key]??0;
        return (!empty($v)&&$v!=='0'&&$v!=='false')?1:0;
    }

    private function legacyRole(string $roleCode): string {
        $map=[
            'CHECKER'=>'CHECKER','AUDITOR'=>'AUDITOR',
            'COLLECTION_OFFICER'=>'STAFF','RECOVERY_OFFICER'=>'STAFF',
        ];
        return $map[strtoupper($roleCode)]??'STAFF';
    }

    private function assertSuperAdmin(array $u): void {
        if(($u['role']??'')!=='SUPER_ADMIN') throw new HttpException(403,'Access Denied');
    }

    private function assertCanReadRoles(array $u): void {
        $this->assertStaffPermission($u,'view');
    }

    private function assertStaffPermission(array $u,string $action): void {
        if(in_array(($u['role']??''),['SUPER_ADMIN','ADMIN'],true)) return;
        if(empty($u['employee_role_id']) || ($u['employee_role_status']??'ACTIVE')==='DISABLED') throw new HttpException(403,'Access Denied');
        PermissionPolicy::assert($u,'staff',$action);
    }

    private function assertBranch(array $u,?int $branchId): void {
        try{BranchPolicy::assertAccess($u,$branchId);}catch(\Throwable $e){throw new HttpException(403,$e->getMessage());}
    }

    private function seedExampleRoles(): void {
        $seeds=[
            ['BRANCH_MANAGER','Branch Manager','Branch Operations','Branch Manager','OWN_BRANCH',[
                'dashboard'=>['view'=>1,'export'=>1],'cashier'=>['view'=>1,'create'=>1,'edit'=>1,'approve'=>1,'print'=>1],
                'customers'=>['view'=>1,'create'=>1,'edit'=>1,'approve'=>1,'print'=>1,'export'=>1],
                'loans'=>['view'=>1,'create'=>1,'edit'=>1,'approve'=>1,'print'=>1],'collections'=>['view'=>1,'create'=>1,'edit'=>1,'approve'=>1],
                'transfers'=>['view'=>1,'approve'=>1],'staff'=>['view'=>1,'create'=>1],'audit'=>['view'=>1,'print'=>1,'export'=>1],'services'=>['view'=>1,'create'=>1],
            ]],
            ['ACCOUNTANT','Accountant','Accounts','Accountant','OWN_BRANCH',[
                'dashboard'=>['view'=>1,'export'=>1],'cashier'=>['view'=>1,'create'=>1,'print'=>1,'export'=>1],
                'customers'=>['view'=>1],'transfers'=>['view'=>1],'audit'=>['view'=>1,'print'=>1,'export'=>1],'services'=>['view'=>1],
            ]],
            ['CASHIER','Cashier','Cash Operations','Cashier','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'cashier'=>['view'=>1,'create'=>1,'print'=>1],'customers'=>['view'=>1],'transfers'=>['view'=>1],
            ]],
            ['LOAN_OFFICER','Loan Officer','Credit','Loan Officer','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'customers'=>['view'=>1,'create'=>1,'edit'=>1],'loans'=>['view'=>1,'create'=>1,'edit'=>1,'print'=>1],
            ]],
            ['COLLECTION_OFFICER','Collection Officer','Collections','Collection Officer','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'customers'=>['view'=>1],'collections'=>['view'=>1,'create'=>1,'edit'=>1,'print'=>1],'loans'=>['view'=>1],
            ]],
            ['CREDIT_OFFICER','Credit Officer','Credit','Credit Officer','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'customers'=>['view'=>1],'loans'=>['view'=>1,'create'=>1,'edit'=>1,'approve'=>1,'print'=>1],
            ]],
            ['MAKER','Maker','Operations','Maker','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'cashier'=>['view'=>1,'create'=>1],'customers'=>['view'=>1,'create'=>1,'edit'=>1],'loans'=>['view'=>1,'create'=>1],'transfers'=>['view'=>1,'create'=>1],'services'=>['view'=>1,'create'=>1],
            ]],
            ['CHECKER','Checker','Operations','Checker','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'transfers'=>['view'=>1,'approve'=>1],'loans'=>['view'=>1,'approve'=>1],'audit'=>['view'=>1],'services'=>['view'=>1,'approve'=>1],'cashier'=>['view'=>1],
            ]],
            ['AUDITOR','Auditor','Audit','Auditor','ASSIGNED_BRANCH',[
                'dashboard'=>['view'=>1,'export'=>1],'customers'=>['view'=>1,'print'=>1,'export'=>1],'loans'=>['view'=>1,'print'=>1,'export'=>1],
                'collections'=>['view'=>1,'export'=>1],'transfers'=>['view'=>1],'audit'=>['view'=>1,'print'=>1,'export'=>1],'cashier'=>['view'=>1],
            ]],
            ['CUSTOMER_SERVICE','Customer Service','Customer Care','Customer Service Officer','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'customers'=>['view'=>1,'create'=>1,'edit'=>1,'print'=>1],'services'=>['view'=>1],
            ]],
            ['RECOVERY_OFFICER','Recovery Officer','Recovery','Recovery Officer','OWN_BRANCH',[
                'dashboard'=>['view'=>1],'customers'=>['view'=>1],'loans'=>['view'=>1],'collections'=>['view'=>1,'create'=>1,'edit'=>1,'print'=>1],
            ]],
        ];
        foreach($seeds as [$code,$name,$dept,$desig,$scope,$perms]){
            $row=$this->db->fetchOne("SELECT id FROM employee_roles WHERE role_code=? LIMIT 1",[$code]);
            if($row){
                $id=(int)$row['id'];
                if(!$this->db->fetchOne("SELECT id FROM employee_role_permissions WHERE role_id=? LIMIT 1",[$id])) $this->replacePermissions($id,$perms);
                continue;
            }
            $id=$this->db->insert("INSERT INTO employee_roles(role_code,role_name,department,designation,branch_scope,status,created_at,updated_at) VALUES(?,?,?,?,?,'ACTIVE',NOW(),NOW())",[$code,$name,$dept,$desig,$scope]);
            $this->replacePermissions($id,$perms);
        }
    }
}
