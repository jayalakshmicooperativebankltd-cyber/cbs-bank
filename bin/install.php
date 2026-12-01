<?php
declare(strict_types=1);
$root=dirname(__DIR__);require $root.'/src/bootstrap.php';require __DIR__.'/sql_runner.php';
use Jayalakshmi\Core\{AuthService,Database,Env};
if(PHP_SAPI!=='cli'){fwrite(STDERR,"Run from CLI only.\n");exit(2);} 
foreach(['pdo_mysql','openssl','json'] as $ext) if(!extension_loaded($ext)){fwrite(STDERR,"Missing PHP extension: $ext\n");exit(2);} 
$db=Database::fromEnv();runSqlFile($db,$root.'/database/schema.sql');runSqlFile($db,$root.'/database/seed.sql');runSqlFile($db,$root.'/database/cms_accounting_v8.sql');runSqlFile($db,$root.'/database/product_subaccounts_v7.sql');
$branch=$db->fetchOne("SELECT id FROM branches WHERE code='HO001'");if(!$branch)throw new RuntimeException('Head Office seed missing');
$users=[
 [Env::get('SUPERADMIN_USER','SUPERADMIN001'),Env::get('SUPERADMIN_PASSWORD',''),'SUPER_ADMIN','Super Administrator'],
 [Env::get('BRANCH_ADMIN_USER','ADMIN001'),Env::get('BRANCH_ADMIN_PASSWORD',''),'ADMIN','Branch Administrator'],
 [Env::get('CHECKER_USER','CHECKER001'),Env::get('CHECKER_PASSWORD',''),'CHECKER','Checker'],
 [Env::get('COLLECTION_USER','FIELD001'),Env::get('COLLECTION_PASSWORD',''),'COLLECTION','Collection Agent'],
 [Env::get('AUDITOR_USER','AUDITOR001'),Env::get('AUDITOR_PASSWORD',''),'AUDITOR','Auditor'],
];
foreach($users as [$username,$password,$role,$display]){if(!$password)continue;if(strlen($password)<12)throw new RuntimeException("Password for $username must be at least 12 characters");$e=$db->fetchOne("SELECT id FROM users WHERE username=?",[$username]);if(!$e)$db->execute("INSERT INTO users(username,password_hash,role,branch_id,display_name,active,created_at) VALUES(?,?,?,?,?,1,NOW())",[$username,AuthService::hashPassword($password),$role,$branch['id'],$display]);}
echo "JAYALAKSHMI CBS PHP installation completed.\n";echo "Run: php bin/preflight.php\n";echo "Do not keep installer accessible from the web document root.\n";
