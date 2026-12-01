<?php
declare(strict_types=1);
namespace Jayalakshmi\Zjmacs;

final class AccessControl
{
    /** actor must be built ONLY by existing authenticated CBS middleware; not POST data */
    public static function requireRole(array $actor, array $roles): void
    {
        if (!isset($actor['id'], $actor['role']) || !is_string($actor['id']) || trim($actor['id']) === '' ||
            !in_array((string)$actor['role'], $roles, true)) {
            throw new \RuntimeException('Not authorized for this operation.');
        }
    }
    public static function branch(array $actor, string $accountBranch): void
    {
        self::requireRole($actor, ['SUPER_ADMIN','COMPLIANCE','BRANCH_ADMIN','STAFF','CHECKER','CUSTOMER']);
        if (in_array($actor['role'], ['SUPER_ADMIN','COMPLIANCE'], true)) return;
        if (!isset($actor['branch_id']) || !hash_equals($accountBranch, (string)$actor['branch_id'])) {
            throw new \RuntimeException('Branch access denied.');
        }
    }
    public static function ownerOrStaff(array $actor, array $account): void
    {
        if (($actor['role'] ?? '') === 'CUSTOMER') {
            if (!isset($actor['customer_id']) || !hash_equals((string)$account['customer_id'], (string)$actor['customer_id'])) {
                throw new \RuntimeException('Account ownership verification failed.');
            }
            return;
        }
        self::branch($actor, (string)$account['branch_id']);
    }
}
