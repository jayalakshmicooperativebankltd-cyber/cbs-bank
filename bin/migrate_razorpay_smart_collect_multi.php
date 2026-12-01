<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {http_response_code(403);exit;}
require dirname(__DIR__) . '/src/bootstrap.php';
use Jayalakshmi\Core\Database;
/** Creates the three NEW Smart Collect V2 tables. Idempotent (CREATE TABLE IF NOT EXISTS). */
try {
    $db = Database::fromEnv();
    $sql = file_get_contents(dirname(__DIR__) . '/database/razorpay_smart_collect_multi_v2.sql');
    if ($sql === false) throw new RuntimeException('Migration file missing');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $db->pdo()->exec($stmt);
    foreach (['razorpay_product_virtual_accounts','razorpay_va_provision_queue','razorpay_va_exceptions'] as $t) {
        if (!$db->fetchOne("SHOW TABLES LIKE '$t'")) throw new RuntimeException("Table missing: $t");
    }
    echo "Smart Collect V2 (multi-product) migration OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
