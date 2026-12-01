<?php
declare(strict_types=1);$root=dirname(__DIR__);require $root.'/src/bootstrap.php';use Jayalakshmi\Core\Database;$db=Database::fromEnv();$db->execute("DELETE FROM rate_limits WHERE window_start < ?",[time()-86400]);$db->execute("DELETE FROM api_tokens WHERE expires_at < DATE_SUB(NOW(),INTERVAL 7 DAY)");echo "cleanup complete\n";
