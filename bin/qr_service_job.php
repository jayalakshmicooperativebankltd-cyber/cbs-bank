<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();$qr=new \Jayalakshmi\Domain\QrService($db);
$system=$db->fetchOne("SELECT id,branch_id,role FROM users WHERE role='SUPER_ADMIN' AND active=1 ORDER BY id LIMIT 1");
if(!$system)throw new RuntimeException('An active SUPER_ADMIN user is required for QR sync audit ownership');
$r=$qr->sync($system);echo json_encode($r,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
