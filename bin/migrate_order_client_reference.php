<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
// Stores the payer-app's own reference (up to 64 chars) on the checkout order so it is returned in the collection.paid webhook.
$has=$db->fetchOne("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='razorpay_orders' AND COLUMN_NAME='client_reference'");
if(!$has)$db->execute("ALTER TABLE razorpay_orders ADD COLUMN client_reference VARCHAR(64) NULL DEFAULT NULL AFTER receipt");
echo "razorpay_orders.client_reference ready.\n";
