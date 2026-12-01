<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

final class Audit
{
    public function __construct(private \PDO $db) {}
    public function log(string $type, ?string $account, array $actor, array $metadata = []): void
    {
        $stmt = $this->db->prepare('INSERT INTO zjmacs_audit_events (event_type,account_ref,actor_id,actor_role,event_data_json) VALUES (?,?,?,?,?)');
        $stmt->execute([$type, $account, (string)($actor['id'] ?? 'SYSTEM'), (string)($actor['role'] ?? 'SYSTEM'),
            json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
    }
}
