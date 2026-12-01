<?php
declare(strict_types=1);
spl_autoload_register(function(string $class): void {
    $prefix='Jayalakshmi\\';
    if(!str_starts_with($class,$prefix)) return;
    $path=__DIR__.'/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
    if(is_file($path)) require $path;
});
\Jayalakshmi\Core\Env::load(dirname(__DIR__).'/.env');
