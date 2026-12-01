<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
use Jayalakshmi\Core\HttpException;
final class CollectionService {
    private LoanService $loans; private LedgerService $ledger; private AuditService $audit;
    public function __construct(private Database $db){$this->loans=new LoanService($db);$this->ledger=new LedgerService($db);$this->audit=new AuditService($db);}
    public function search(string $loanNo,array $u): array {$l=$this->db->fetchOne("SELECT l.*,c.name customer_name,c.mobile FROM loans l JOIN customers c ON c.id=l.customer_id WHERE l.loan_account_no=?",[$loanNo]);if(!$l)throw new HttpException(404,'Loan not found');BranchPolicy::assertAccess($u,(int)$l['branch_id']);return ['loan_id'=>(int)$l['id'],'loan_account_no'=>$l['loan_account_no'],'customer'=>$l['customer_name'],'mobile'=>$l['mobile'],'outstanding'=>Util::rupees($l['outstanding_paise']),'status'=>$l['status']];}
    public function collect(array $x,array $u): array {Util::requireKeys($x,['loan_account_no','amount']);try{$key=IdempotencyPolicy::requireKey((string)($x['client_request_id']??''));}catch(\InvalidArgumentException $e){throw new HttpException(400,$e->getMessage());}$e=$this->db->fetchOne("SELECT * FROM collections WHERE client_request_id=?",[$key]);if($e){if((int)$e['agent_user_id']!==(int)$u['id'])throw new HttpException(409,'Client request ID already used');$l=$this->db->fetchOne("SELECT outstanding_paise FROM loans WHERE id=?",[$e['loan_id']]);return ['collection_id'=>(int)$e['id'],'reference'=>$e['collection_ref'],'state'=>$e['state'],'outstanding'=>Util::rupees($l['outstanding_paise']??0),'duplicate'=>true];}
        $l=$this->db->fetchOne("SELECT * FROM loans WHERE loan_account_no=?",[$x['loan_account_no']]);if(!$l)throw new HttpException(404,'Loan not found');BranchPolicy::assertAccess($u,(int)$l['branch_id']);$amount=Util::paise($x['amount']);
        $result=$this->loans->repay((int)$l['id'],$amount,'GL1100',$u,null,'COLLECTION_APP');
        $id=$this->db->insert("INSERT INTO collections(collection_ref,client_request_id,loan_id,agent_user_id,branch_id,amount_paise,mode,state,collected_at) VALUES(?,?,?,?,?,?,?,'AGENT_COLLECTED',NOW())",[$result['reference'],$key,$l['id'],$u['id'],$u['branch_id'],Util::paise($result['paid']),strtoupper($x['mode']??'CASH')]);
        return ['collection_id'=>$id,'reference'=>$result['reference'],'state'=>'AGENT_COLLECTED','outstanding'=>$result['outstanding'],'receipt'=>$result['receipt'],'duplicate'=>false];
    }

    public function visits(array $u): array {
        $rows=$this->db->fetchAll("SELECT v.*,c.name customer_name,l.loan_account_no FROM field_visits v LEFT JOIN customers c ON c.id=v.customer_id LEFT JOIN loans l ON l.id=v.loan_id WHERE v.agent_user_id=? AND v.branch_id=? AND DATE(v.visited_at)=CURDATE() ORDER BY v.id DESC",[$u['id'],$u['branch_id']]);
        return $rows;
    }
    public function recordVisit(array $x,array $u): array {
        Util::requireKeys($x,['client_request_id','outcome']);$key=trim((string)$x['client_request_id']);if($key==='')throw new HttpException(400,'client_request_id required');
        $existing=$this->db->fetchOne("SELECT * FROM field_visits WHERE client_request_id=?",[$key]);if($existing){if((int)$existing['agent_user_id']!==(int)$u['id'])throw new HttpException(409,'Client request ID already used');return ['visit_id'=>(int)$existing['id'],'visit_ref'=>$existing['visit_ref'],'duplicate'=>true];}
        $customerId=isset($x['customer_id'])?(int)$x['customer_id']:null;$loanId=isset($x['loan_id'])?(int)$x['loan_id']:null;
        if($loanId){$loan=$this->db->fetchOne("SELECT * FROM loans WHERE id=?",[$loanId]);if(!$loan)throw new HttpException(404,'Loan not found');BranchPolicy::assertAccess($u,(int)$loan['branch_id']);$customerId=(int)$loan['customer_id'];}
        if($customerId){$c=$this->db->fetchOne("SELECT * FROM customers WHERE id=?",[$customerId]);if(!$c)throw new HttpException(404,'Customer not found');BranchPolicy::assertAccess($u,(int)$c['branch_id']);}
        $outcome=strtoupper(trim((string)$x['outcome']));$allowed=['VISITED','PROMISE_TO_PAY','NOT_AVAILABLE','PAID','FOLLOW_UP','OTHER'];if(!in_array($outcome,$allowed,true))throw new HttpException(400,'Invalid visit outcome');
        $ref=Util::ref('VISIT');$id=$this->db->insert("INSERT INTO field_visits(visit_ref,client_request_id,agent_user_id,branch_id,customer_id,loan_id,outcome,notes,visited_at,created_at) VALUES(?,?,?,?,?,?,?,?,NOW(),NOW())",[$ref,$key,$u['id'],$u['branch_id'],$customerId,$loanId,$outcome,substr(trim((string)($x['notes']??'')),0,500)]);$this->audit->add($u['id'],'FIELD_VISIT','VISIT',$id,['visit_ref'=>$ref,'outcome'=>$outcome]);return ['visit_id'=>$id,'visit_ref'=>$ref,'duplicate'=>false];
    }
    public function overdue(array $u): array {
        $sql="SELECT DISTINCT l.id loan_id,l.loan_account_no,l.customer_id,c.name customer_name,c.mobile,l.outstanding_paise,l.status,MIN(s.due_date) next_due_date FROM loans l JOIN customers c ON c.id=l.customer_id LEFT JOIN loan_schedules s ON s.loan_id=l.id AND s.status IN ('DUE','PARTIAL') WHERE l.branch_id=? AND l.status IN ('ACTIVE','OVERDUE') AND (s.due_date<=CURDATE() OR l.status='OVERDUE') GROUP BY l.id,l.loan_account_no,l.customer_id,c.name,c.mobile,l.outstanding_paise,l.status ORDER BY next_due_date ASC LIMIT 500";
        $rows=$this->db->fetchAll($sql,[$u['branch_id']]);foreach($rows as &$r)$r['outstanding']=Util::rupees($r['outstanding_paise']);return $rows;
    }
    public function summary(array $u): array {
        $c=$this->db->fetchOne("SELECT COUNT(*) c,COALESCE(SUM(amount_paise),0) amount FROM collections WHERE agent_user_id=? AND branch_id=? AND DATE(collected_at)=CURDATE()",[$u['id'],$u['branch_id']]);$v=$this->db->fetchOne("SELECT COUNT(*) c FROM field_visits WHERE agent_user_id=? AND branch_id=? AND DATE(visited_at)=CURDATE()",[$u['id'],$u['branch_id']]);return ['collections'=>(int)($c['c']??0),'amount'=>Util::rupees((int)($c['amount']??0)),'visits'=>(int)($v['c']??0),'date'=>Util::date()];
    }
    public function pending(array $u,bool $admin=false): array {$sql="SELECT * FROM collections WHERE state<>'RECONCILED'";$p=[];if($admin){if($u['role']!=='SUPER_ADMIN'){$sql.=' AND branch_id=?';$p[]=$u['branch_id'];}}else{$sql.=' AND agent_user_id=? AND branch_id=?';$p[]=$u['id'];$p[]=$u['branch_id'];}$sql.=' ORDER BY id DESC';$r=$this->db->fetchAll($sql,$p);foreach($r as &$x)$x['amount']=Util::rupees($x['amount_paise']);return $r;}
    public function settle(int $id,array $u): array {return $this->db->transaction(function()use($id,$u){$c=$this->db->fetchOne("SELECT * FROM collections WHERE id=? FOR UPDATE",[$id]);if(!$c||$c['state']==='RECONCILED')throw new HttpException(400,'Pending collection required');BranchPolicy::assertAccess($u,(int)$c['branch_id']);$ref=Util::ref('AGSETTLE');$this->ledger->post('Agent cash settled at branch',[['gl_code'=>'GL1000','side'=>'DR','amount_paise'=>(int)$c['amount_paise']],['gl_code'=>'GL1100','side'=>'CR','amount_paise'=>(int)$c['amount_paise']]],$ref,(int)$c['branch_id'],'COLLECTION','COLLECTION_SETTLE:'.$id);$this->db->execute("UPDATE collections SET state='RECONCILED',settled_at=NOW() WHERE id=?",[$id]);$this->audit->add($u['id'],'SETTLE','COLLECTION',$id,$ref);return ['state'=>'RECONCILED','settlement_reference'=>$ref];});}


    public function bindDevice(int $deviceId,array $u): array {
        $d=$this->db->fetchOne("SELECT * FROM pos_devices WHERE id=?",[$deviceId]);
        if(!$d)throw new HttpException(404,'POS device not found');
        BranchPolicy::assertAccess($u,(int)$d['branch_id']);
        if(!in_array(strtoupper((string)($d['status']??'ACTIVE')),['ACTIVE','READY',''],true))throw new HttpException(400,'Device is not active');
        if($d['assigned_user_id']!==null && (int)$d['assigned_user_id']!==(int)$u['id'])throw new HttpException(409,'Device is assigned to another collection user');
        $this->db->execute("UPDATE pos_devices SET assigned_user_id=?,last_sync_at=NOW(),status='ACTIVE' WHERE id=?",[$u['id'],$deviceId]);
        $this->audit->add($u['id'],'BIND_DEVICE','POS_DEVICE',$deviceId,['device_code'=>$d['device_code']]);
        return ['device_id'=>$deviceId,'device_code'=>$d['device_code'],'status'=>'BOUND'];
    }
    public function adminRoutes(array $u,?string $date=null): array {
        $sql="SELECT r.*,u.display_name agent_name,u.username agent_username FROM collection_routes r JOIN users u ON u.id=r.agent_user_id WHERE 1=1";$p=[];
        if($u['role']!=='SUPER_ADMIN'){$sql.=' AND r.branch_id=?';$p[]=$u['branch_id'];}
        if($date){$sql.=' AND r.route_date=?';$p[]=$date;}
        $sql.=' ORDER BY r.route_date DESC,r.id DESC LIMIT 500';$rows=$this->db->fetchAll($sql,$p);
        foreach($rows as &$r){$r['stops']=$this->db->fetchAll("SELECT s.*,c.name customer_name,l.loan_account_no FROM collection_route_stops s LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN loans l ON l.id=s.loan_id WHERE s.route_id=? ORDER BY s.stop_no",[$r['id']]);}
        return $rows;
    }
    public function createRoute(array $x,array $u): array {
        Util::requireKeys($x,['agent_user_id','route_date','route_name']);$agentId=(int)$x['agent_user_id'];$branchId=(int)($x['branch_id']??$u['branch_id']??0);if($branchId<=0)throw new HttpException(400,'branch_id required');BranchPolicy::assertAccess($u,$branchId);
        $agent=$this->db->fetchOne("SELECT id,branch_id,role,active FROM users WHERE id=?",[$agentId]);if(!$agent||$agent['role']!=='COLLECTION'||!(bool)$agent['active']||(int)$agent['branch_id']!==$branchId)throw new HttpException(400,'Active collection agent in selected branch required');
        $date=trim((string)$x['route_date']);if(!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/',$date))throw new HttpException(400,'route_date must be YYYY-MM-DD');$name=substr(trim((string)$x['route_name']),0,120);if($name==='')throw new HttpException(400,'route_name required');$stops=is_array($x['stops']??null)?$x['stops']:[];
        return $this->db->transaction(function()use($u,$agentId,$branchId,$date,$name,$stops){$ref=Util::ref('ROUTE');$id=$this->db->insert("INSERT INTO collection_routes(route_ref,branch_id,agent_user_id,route_date,route_name,status,created_by,created_at) VALUES(?,?,?,?,?,'ASSIGNED',?,NOW())",[$ref,$branchId,$agentId,$date,$name,$u['id']]);$n=0;foreach($stops as $st){$n++;$customerId=!empty($st['customer_id'])?(int)$st['customer_id']:null;$loanId=!empty($st['loan_id'])?(int)$st['loan_id']:null;if($loanId){$l=$this->db->fetchOne("SELECT customer_id,branch_id FROM loans WHERE id=?",[$loanId]);if(!$l||(int)$l['branch_id']!==$branchId)throw new HttpException(400,'Invalid route loan');$customerId=(int)$l['customer_id'];}elseif($customerId){$c=$this->db->fetchOne("SELECT branch_id FROM customers WHERE id=?",[$customerId]);if(!$c||(int)$c['branch_id']!==$branchId)throw new HttpException(400,'Invalid route customer');}$this->db->insert("INSERT INTO collection_route_stops(route_id,stop_no,customer_id,loan_id,planned_amount_paise,status,notes) VALUES(?,?,?,?,?,'PENDING',?)",[$id,(int)($st['stop_no']??$n),$customerId,$loanId,Util::paise($st['planned_amount']??0),substr(trim((string)($st['notes']??'')),0,500)]);} $this->audit->add($u['id'],'CREATE','COLLECTION_ROUTE',$id,['route_ref'=>$ref,'agent_user_id'=>$agentId,'date'=>$date,'stops'=>$n]);return ['id'=>$id,'route_ref'=>$ref,'status'=>'ASSIGNED','stops'=>$n];});
    }

    public function devices(array $u): array {
        return $this->db->fetchAll("SELECT id,device_code,serial_no,last_sync_at,status,created_at FROM pos_devices WHERE branch_id=? AND (assigned_user_id=? OR assigned_user_id IS NULL) ORDER BY id DESC",[$u['branch_id'],$u['id']]);
    }
    public function routes(array $u,?string $date=null): array {
        $date=$date?:Util::date();$routes=$this->db->fetchAll("SELECT * FROM collection_routes WHERE agent_user_id=? AND branch_id=? AND route_date=? ORDER BY id",[$u['id'],$u['branch_id'],$date]);
        foreach($routes as &$r){$stops=$this->db->fetchAll("SELECT s.*,c.name customer_name,c.mobile,l.loan_account_no,l.outstanding_paise FROM collection_route_stops s LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN loans l ON l.id=s.loan_id WHERE s.route_id=? ORDER BY s.stop_no",[$r['id']]);foreach($stops as &$st){$st['planned_amount']=Util::rupees($st['planned_amount_paise']);$st['outstanding']=Util::rupees($st['outstanding_paise']??0);unset($st['planned_amount_paise'],$st['outstanding_paise']);}$r['stops']=$stops;}
        return $routes;
    }
    public function acknowledge(int $collectionId,array $x,array $u): array {
        $c=$this->db->fetchOne("SELECT c.*,l.customer_id FROM collections c JOIN loans l ON l.id=c.loan_id WHERE c.id=?",[$collectionId]);if(!$c)throw new HttpException(404,'Collection not found');if((int)$c['agent_user_id']!==(int)$u['id'])throw new HttpException(403,'Collection does not belong to this agent');BranchPolicy::assertAccess($u,(int)$c['branch_id']);$method=strtoupper(trim((string)($x['method']??'CUSTOMER_CONFIRM')));if(!in_array($method,['CUSTOMER_CONFIRM','OTP','SIGNATURE','RECEIPT'],true))throw new HttpException(400,'Invalid acknowledgement method');$existing=$this->db->fetchOne("SELECT * FROM collection_acknowledgements WHERE collection_id=?",[$collectionId]);if($existing)return ['acknowledgement_ref'=>$existing['acknowledgement_ref'],'status'=>'ACKNOWLEDGED','idempotent_replay'=>true];$ref=Util::ref('ACK');$id=$this->db->insert("INSERT INTO collection_acknowledgements(acknowledgement_ref,collection_id,agent_user_id,customer_id,acknowledgement_method,acknowledgement_value,acknowledged_at) VALUES(?,?,?,?,?,?,NOW())",[$ref,$collectionId,$u['id'],$c['customer_id'],$method,substr((string)($x['value']??''),0,255)]);$this->audit->add($u['id'],'ACKNOWLEDGE','COLLECTION',$collectionId,['ack_ref'=>$ref,'method'=>$method]);return ['id'=>$id,'acknowledgement_ref'=>$ref,'status'=>'ACKNOWLEDGED'];
    }
    public function eod(array $u,?string $date=null): array {
        $date=$date?:Util::date();$c=$this->db->fetchOne("SELECT COUNT(*) c,COALESCE(SUM(amount_paise),0) amount,COALESCE(SUM(CASE WHEN state<>'RECONCILED' THEN amount_paise ELSE 0 END),0) unsettled FROM collections WHERE agent_user_id=? AND branch_id=? AND DATE(collected_at)=?",[$u['id'],$u['branch_id'],$date]);$v=$this->db->fetchOne("SELECT COUNT(*) c FROM field_visits WHERE agent_user_id=? AND branch_id=? AND DATE(visited_at)=?",[$u['id'],$u['branch_id'],$date]);$existing=$this->db->fetchOne("SELECT * FROM collection_agent_eod WHERE agent_user_id=? AND business_date=?",[$u['id'],$date]);if($existing)return ['eod_ref'=>$existing['eod_ref'],'status'=>$existing['status'],'collection_count'=>(int)$existing['collection_count'],'collected'=>Util::rupees($existing['collected_paise']),'unsettled'=>Util::rupees($existing['unsettled_paise']),'visits'=>(int)$existing['visit_count'],'idempotent_replay'=>true];$ref=Util::ref('EODAG');$id=$this->db->insert("INSERT INTO collection_agent_eod(eod_ref,agent_user_id,branch_id,business_date,collection_count,collected_paise,unsettled_paise,visit_count,status,submitted_at) VALUES(?,?,?,?,?,?,?,?,'SUBMITTED',NOW())",[$ref,$u['id'],$u['branch_id'],$date,(int)($c['c']??0),(int)($c['amount']??0),(int)($c['unsettled']??0),(int)($v['c']??0)]);return ['id'=>$id,'eod_ref'=>$ref,'status'=>'SUBMITTED','collection_count'=>(int)($c['c']??0),'collected'=>Util::rupees((int)($c['amount']??0)),'unsettled'=>Util::rupees((int)($c['unsettled']??0)),'visits'=>(int)($v['c']??0)];
    }
}
