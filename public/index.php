<?php
declare(strict_types=1);
$root=dirname(__DIR__);require $root.'/src/bootstrap.php';
use Jayalakshmi\Core\{Database,Env,HttpException,Request,Response,Router,SecurityHeaders};
use Jayalakshmi\Http\Api;
$request=new Request();
SecurityHeaders::apply();SecurityHeaders::cors($request);header('X-Request-ID: '.bin2hex(random_bytes(8)));
try{
    if(Env::bool('FORCE_HTTPS',false) && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off')) throw new HttpException(426,'HTTPS required');
    $db=Database::fromEnv();$router=new Router();(new Api($db,$root))->routes($router);$router->dispatch($request);
}catch(HttpException $e){Response::json(['error'=>$e->getMessage(),'status'=>$e->status],$e->status);}catch(Throwable $e){$id=bin2hex(random_bytes(6));error_log("CBS_ERROR[$id] ".$e);$msg=Env::get('APP_ENV','production')==='production'?'Internal server error':$e->getMessage();Response::json(['error'=>$msg,'error_id'=>$id],500);}
