<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
// Internal webhook inbox: every signed Collection API event is stored here, whether or not the client has an external webhook URL.
$db->execute("CREATE TABLE IF NOT EXISTS collection_webhook_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, client_id BIGINT UNSIGNED NOT NULL,
 dedupe_key CHAR(64) NOT NULL, event VARCHAR(40) NOT NULL, reference_id VARCHAR(80) NOT NULL DEFAULT '',
 amount_paise BIGINT NOT NULL DEFAULT 0, payload MEDIUMTEXT NOT NULL, signature CHAR(64) NOT NULL,
 external_status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL,
 UNIQUE KEY uq_event (client_id,dedupe_key), KEY ix_client_id (client_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
echo "Collection internal webhook inbox installed.\n";
