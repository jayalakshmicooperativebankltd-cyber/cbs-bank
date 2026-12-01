<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\CmsAccounting;
if(!Env::bool('CMS_ACCOUNTING_CRON_ENABLED',false)){fwrite(STDERR,"CMS cron is OFF in .env\n");exit(2);}
$db=Database::fromEnv();$settings=$db->fetchOne('SELECT enabled,auto_recovery FROM cms_accounting_config WHERE id=1');
if(!$settings||(int)$settings['enabled']!==1){fwrite(STDERR,"CMS engine OFF\n");exit(2);}
$service=new CmsAccounting($db);$action=$argv[1]??'';
if($action==='recover'){
 if(!(int)$settings['auto_recovery']){fwrite(STDERR,"Auto recovery OFF\n");exit(2);}
 $r=$service->recoverBatch();echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
 exit(!empty($r['errors'])?1:0);
}
fwrite(STDERR,"Usage: php bin/cms_accounting_job.php recover\n");exit(2);
