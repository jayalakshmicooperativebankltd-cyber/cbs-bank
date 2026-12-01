<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {http_response_code(403);exit;}
require dirname(__DIR__) . '/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\RazorpaySmartCollectReconciler;

$options = ['limit' => 100, 'max-pages' => 10, 'backfill-days' => 7, 'account-id' => null];
$preview = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--preview') {$preview = true;continue;}
    if ($arg === '--help') {
        echo "Usage: php bin/reconcile_razorpay_virtual_accounts.php [--preview] [--limit=100] [--max-pages=10] [--backfill-days=7] [--account-id=123]\n";
        exit;
    }
    if (!preg_match('/^--(limit|max-pages|backfill-days|account-id)=(\d+)$/D', $arg, $m)) {
        fwrite(STDERR, "Unknown option. Use --help.\n");exit(2);
    }
    $options[$m[1]] = (int)$m[2];
}
try {
    $db = Database::fromEnv();
    $result = (new RazorpaySmartCollectReconciler($db))->runBatch(
        $options['limit'], $options['max-pages'], $options['backfill-days'],
        $options['account-id'], $preview);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(($result['errors'] || $result['attention']) ? 1 : 0);
} catch (Throwable $e) {
    error_log('Smart Collect reconciliation cannot run: ' . $e->getMessage());
    fwrite(STDERR, "Smart Collect reconciliation not completed; check migration, config, DB and logs.\n");
    exit(1);
}
