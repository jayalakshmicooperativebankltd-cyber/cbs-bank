<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {http_response_code(403);exit;}
require dirname(__DIR__) . '/src/bootstrap.php';
use Jayalakshmi\Core\Database;
try {
    $db = Database::fromEnv();
    $sql = file_get_contents(dirname(__DIR__) . '/database/razorpay_smart_collect_reconcile_v1.sql');
    if ($sql === false) throw new RuntimeException('Migration file missing');
    $sql = preg_replace('/^--.*$/m', '', $sql);
    $db->pdo()->exec(trim($sql));
    if (!$db->fetchOne("SHOW TABLES LIKE 'razorpay_sc_reconcile_state'")) throw new RuntimeException('Table missing');
    echo "Smart Collect reconciliation migration OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed: check DB, permissions and MySQL compatibility.\n");
    exit(1);
}
