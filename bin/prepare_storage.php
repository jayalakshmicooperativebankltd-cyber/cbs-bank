<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
$base=dirname(__DIR__).'/storage';
foreach(['logs','cache','cashier-docs','account-party-kyc'] as $name){
 $path=$base.'/'.$name;
 if(!is_dir($path) && !mkdir($path,0700,true) && !is_dir($path)){fwrite(STDERR,"Cannot create storage/".$name."\n");exit(1);}
 if(!is_writable($path)){fwrite(STDERR,"Not writable: storage/".$name."\n");exit(1);}
 echo "READY: storage/".$name."\n";
}
