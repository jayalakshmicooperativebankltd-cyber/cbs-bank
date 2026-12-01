<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\{CmsAccounting,MinBalanceAverage,Util};
// Run once a day at day end (UTC), e.g. 23:55. Safe to re-run: an existing day is never overwritten.
// Needed by the monthly-average minimum balance charge. Runs even while CMS_MINBAL_MODE=off so history builds up.
$db=Database::fromEnv();
$date=$argv[1]??Util::date();
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||$date>Util::date()){fwrite(STDERR,"Usage: php bin/capture_daily_balances.php [YYYY-MM-DD <= today]\n");exit(2);}
$n=(new MinBalanceAverage($db,new CmsAccounting($db)))->captureSnapshots($date);
echo "Captured $n new closing-balance snapshots for $date.\n";
$r=(new MinBalanceAverage($db,new CmsAccounting($db)))->dailyReminders($date);
if($r>0)echo "Queued $r minimum-balance daily reminders (CMS_MINBAL_MODE=live).\n";
