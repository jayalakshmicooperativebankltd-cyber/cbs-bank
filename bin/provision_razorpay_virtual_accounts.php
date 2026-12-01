<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {http_response_code(403);exit;}
/**
 * Smart Collect V2 cron: detect eligible CBS targets without a Razorpay VA, queue them, and work the retry queue.
 *
 *   php bin/provision_razorpay_virtual_accounts.php                 # scan + run queue (default 25 provider calls)
 *   php bin/provision_razorpay_virtual_accounts.php --scan-only     # only queue eligible targets (no provider calls)
 *   php bin/provision_razorpay_virtual_accounts.php --limit=50      # provider calls per run (1-200)
 *
 * Safe to run repeatedly and concurrently (advisory lock). Never changes balances. Never creates a second VA for a target.
 */
require dirname(__DIR__) . '/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\RazorpayVaProvisioner;

$scanOnly = false; $limit = 25;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--scan-only') { $scanOnly = true; continue; }
    if (preg_match('/^--limit=(\d+)$/D', $a, $m)) { $limit = (int) $m[1]; continue; }
    if ($a === '--help') { echo "Usage: php bin/provision_razorpay_virtual_accounts.php [--scan-only] [--limit=25]\n"; exit(0); }
    fwrite(STDERR, "Unknown option. Use --help.\n"); exit(2);
}
try {
    $p = new RazorpayVaProvisioner(Database::fromEnv());
    $out = ['queued' => $p->scanMissing(500)];
    if (!$scanOnly) $out['run'] = $p->runQueue($limit);
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    error_log('Smart Collect provisioning cannot run: ' . $e->getMessage());
    fwrite(STDERR, 'Smart Collect provisioning not completed: ' . $e->getMessage() . "\n");
    exit(1);
}
