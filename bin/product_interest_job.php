<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env};
use Jayalakshmi\Domain\{ProductSubaccounts,Util};
if(!Env::bool('PRODUCT_INTEREST_CRON_ENABLED',false)){fwrite(STDERR,"PRODUCT_INTEREST_CRON_ENABLED is OFF\n");exit(2);}
$db=Database::fromEnv();$engine=new ProductSubaccounts($db);
// CLI-only scheduled system actor; never expose this job as a public API without normal authorization.
$result=$engine->accrueAll(Util::date(),['role'=>'SUPER_ADMIN','id'=>0]);
echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
exit(!empty($result['errors'])||$result['remaining_may_exist']?1:0);
