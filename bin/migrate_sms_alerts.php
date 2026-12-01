<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
$db=Database::fromEnv();
$exists=$db->fetchOne("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='notification_queue'");
if((int)$exists['n']!==1)throw new RuntimeException('Base CBS notification_queue missing; install base migrations first');
$col=$db->fetchOne("SELECT COUNT(*) n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='notification_queue' AND column_name='event_key'");
if((int)$col['n']===0)$db->execute('ALTER TABLE notification_queue ADD COLUMN event_key VARCHAR(160) NULL');
$idx=$db->fetchOne("SELECT COUNT(*) n FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='notification_queue' AND index_name='uq_sms_event_key'");
if((int)$idx['n']===0)$db->execute('ALTER TABLE notification_queue ADD UNIQUE KEY uq_sms_event_key (event_key)');
$db->execute("CREATE TABLE IF NOT EXISTS sms_delivery_attempts (id BIGINT AUTO_INCREMENT PRIMARY KEY, notification_id BIGINT NOT NULL, status VARCHAR(32) NOT NULL, http_status INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX ix_sms_attempt_notification (notification_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
echo "OK: SMS alert migration installed (safe to rerun)\n";
