-- Run bin/migrate_sms_alerts.php, NOT this file standalone. It handles an existing table.
-- For reference only. Never put provider keys into SQL.
CREATE TABLE IF NOT EXISTS sms_delivery_attempts (
 id BIGINT AUTO_INCREMENT PRIMARY KEY,
 notification_id BIGINT NOT NULL,
 status VARCHAR(32) NOT NULL,
 http_status INT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX ix_sms_attempt_notification (notification_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- notification_queue: add nullable event_key VARCHAR(160) and UNIQUE index uq_sms_event_key
