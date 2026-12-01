<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\HttpException;
final class CompatibilityService {
    private array $allowed=[];
    public function __construct(private Database $db,string $inventoryPath){$rows=json_decode(file_get_contents($inventoryPath),true,512,JSON_THROW_ON_ERROR);foreach($rows as $r)foreach($r['methods'] as $m)$this->allowed[strtoupper($m).' '.$r['path']]=true;}
    private function canonical(string $path): string {return preg_replace('~/\d+(?=/|$)~','/{id}',$path);}
    public function handle(string $method,string $path,array $payload,array $u): array {
        // This compatibility surface is only reached after dedicated routes. It keeps V5 non-money workflow endpoints available without silently performing financial posting.
        $service='compat.'.strtolower(trim(str_replace(['/','{','}',':','.pdf'],['.','','','',''],$path),'.'));$branch=$u['role']==='SUPER_ADMIN'?($payload['branch_id']??$u['branch_id']??null):$u['branch_id'];if($branch)BranchPolicy::assertAccess($u,(int)$branch);
        if($method==='GET'){$rows=$this->db->fetchAll("SELECT id,service_id,work_ref,branch_id,entity_ref,payload,status,maker_user_id,checker_user_id,created_at,updated_at FROM service_work_items WHERE service_id=?".($u['role']==='SUPER_ADMIN'?'':' AND branch_id=?')." ORDER BY id DESC LIMIT 200",$u['role']==='SUPER_ADMIN'?[$service]:[$service,$u['branch_id']]);return ['compatibility_surface'=>true,'service_id'=>$service,'rows'=>$rows];}
        $ref=Util::ref('WF');$id=$this->db->insert("INSERT INTO service_work_items(service_id,work_ref,branch_id,entity_ref,payload,status,maker_user_id,created_at,updated_at) VALUES(?,?,?,?,?,'PENDING_APPROVAL',?,NOW(),NOW())",[$service,$ref,$branch,(string)($payload['entity_ref']??''),json_encode($payload,JSON_THROW_ON_ERROR),$u['id']]);return ['compatibility_surface'=>true,'id'=>$id,'work_ref'=>$ref,'service_id'=>$service,'status'=>'PENDING_APPROVAL','note'=>'Dedicated money movement is never executed by compatibility workflow'];
    }
}
