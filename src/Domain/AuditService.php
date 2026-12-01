<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Database;
final class AuditService {
    public function __construct(private Database $db){}
    public function add(?int $actor,string $action,string $entityType,string|int $entityId,mixed $details=[]): void {
        $d=is_string($details)?$details:json_encode($details,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $this->db->execute("INSERT INTO audit_events(actor_user_id,action,entity_type,entity_id,details,created_at) VALUES(?,?,?,?,?,NOW())",[$actor,$action,$entityType,(string)$entityId,$d]);
    }
}
