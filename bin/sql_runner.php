<?php
declare(strict_types=1);
use Jayalakshmi\Core\Database;
function runSqlFile(Database $db,string $path): void {
    $sql=file_get_contents($path); if($sql===false) throw new RuntimeException("Cannot read $path");
    $parts=preg_split('/;\s*(?:\r?\n|$)/',$sql) ?: [];
    foreach($parts as $stmt){
        $stmt=trim($stmt);
        while($stmt!=='' && str_starts_with($stmt,'--')){
            $nl=strpos($stmt,"\n");
            $stmt=$nl===false?'':trim(substr($stmt,$nl+1));
        }
        if($stmt===''||str_starts_with($stmt,'--'))continue;
        try{$db->pdo()->exec($stmt);}catch(PDOException $e){$code=(int)($e->errorInfo[1]??0);if(in_array($code,[1050,1061,1062],true))continue;throw $e;}
    }
}
