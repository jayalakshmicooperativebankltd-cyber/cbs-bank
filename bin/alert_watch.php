<?php
declare(strict_types=1);
/**
 * c12 alert watcher (READ-ONLY). Emails ALERT_EMAIL only when something NEW needs attention:
 *  1. Razorpay order has a payment id but is not PAID/POSTED (paid, not credited).
 *  2. New CBS_ERROR lines in public/error_log (app 500s).
 *  3. New suspense_items / razorpay_va_exceptions rows (unknown or review payments).
 * Never changes money or data. State kept in storage/cache/alert_watch.json.
 * Usage: php bin/alert_watch.php            (send email if new issues)
 *        php bin/alert_watch.php --dry-run  (print only, no email, no state save)
 */
use Jayalakshmi\Core\{Database, Env};
require dirname(__DIR__) . '/src/bootstrap.php';
if (PHP_SAPI !== 'cli') { exit(2); }

/** Minimal SMTP over SSL (Gmail 465) with AUTH LOGIN. Returns true on 250 after DATA. */
function smtp_send(string $to,string $subject,string $body): bool {
    $host=(string)Env::get('SMTP_HOST','');$port=(int)Env::get('SMTP_PORT','465');$user=(string)Env::get('SMTP_USER','');$pass=(string)Env::get('SMTP_PASSWORD','');
    if($host===''||$user===''||$pass==='')return false;
    $fp=@stream_socket_client("ssl://$host:$port",$en,$es,15);if(!$fp){fwrite(STDERR,"SMTP connect failed: $es\n");return false;}
    stream_set_timeout($fp,15);
    $rd=function()use($fp){$r='';while(($l=fgets($fp,515))!==false){$r.=$l;if(isset($l[3])&&$l[3]===' ')break;}return $r;};
    $cmd=function(string $c,string $ok,string $step)use($fp,$rd){fwrite($fp,$c."\r\n");$r=$rd();if(strncmp($r,$ok,3)!==0){fwrite(STDERR,"SMTP step $step failed: ".substr(trim(preg_replace('/\s+/',' ',$r)),0,60)."\n");return false;}return true;};
    if(strncmp($rd(),'220',3)!==0){fclose($fp);return false;}
    $ok=$cmd('EHLO cbs-alert','250','EHLO')&&$cmd('AUTH LOGIN','334','AUTH')&&$cmd(base64_encode($user),'334','USER')&&$cmd(base64_encode($pass),'235','PASSWORD')
      &&$cmd("MAIL FROM:<$user>",'250','MAIL')&&$cmd("RCPT TO:<$to>",'250','RCPT')&&$cmd('DATA','354','DATA');
    if($ok){$msg="From: CBS Alerts <$user>\r\nTo: <$to>\r\nSubject: $subject\r\nDate: ".date('r')."\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n".str_replace("\n","\r\n",str_replace("\n.","\n..",str_replace("\r\n","\n",$body)))."\r\n.";$ok=$cmd($msg,'250','BODY');}
    @fwrite($fp,"QUIT\r\n");fclose($fp);return $ok;
}

$dry = in_array('--dry-run', $argv, true);
if (in_array('--test-mail', $argv, true)) { $t=(string)Env::get('ALERT_EMAIL',''); echo smtp_send($t,'[CBS ALERT] test','Test from CBS alert watcher. Ignore.') ? "test mail sent to $t\n" : "test mail FAILED\n"; exit; }
$root = dirname(__DIR__);
$stateFile = $root . '/storage/cache/alert_watch.json';
$state = is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
$db = Database::fromEnv();
$issues = [];
$has = fn(string $t): bool => (bool)$db->fetchOne('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$t]);

// 1. Paid but not credited (provider payment id present, status not final). Alert once per order.
$seen = $state['orders'] ?? [];
if ($has('razorpay_orders')) {
    $rows = $db->fetchAll("SELECT id,provider_order_id,provider_payment_id,amount_paise,status,created_at FROM razorpay_orders
        WHERE provider_payment_id IS NOT NULL AND provider_payment_id<>'' AND status NOT IN ('PAID','POSTED')
        AND created_at < NOW() - INTERVAL 10 MINUTE ORDER BY id DESC LIMIT 50");
    foreach ($rows as $r) {
        if (in_array((int)$r['id'], $seen, true)) continue;
        $issues[] = sprintf('PAID-NOT-CREDITED order #%d %s pay %s Rs %.2f status %s (%s)', $r['id'], $r['provider_order_id'], $r['provider_payment_id'], $r['amount_paise']/100, $r['status'], $r['created_at']);
        $seen[] = (int)$r['id'];
    }
}
$state['orders'] = array_slice($seen, -500);

// 2. New app errors since last run (by file offset).
$log = $root . '/public/error_log';
if (is_file($log)) {
    $size = filesize($log); $off = (int)($state['log_off'] ?? 0);
    if ($size < $off) $off = 0; // rotated
    if ($size > $off) {
        $fh = fopen($log, 'r'); fseek($fh, $off); $chunk = stream_get_contents($fh, 2000000); fclose($fh);
        preg_match_all('/^\[[^\]]+\] CBS_ERROR\[[a-f0-9]+\][^\n]{0,180}/m', (string)$chunk, $m);
        $n = count($m[0]);
        if ($n) { $issues[] = "APP ERRORS: $n new. Latest: " . end($m[0]); }
        $off = $size;
    }
    $state['log_off'] = $off;
}

// 3. New suspense / review items.
foreach (['suspense_items' => 'SUSPENSE', 'razorpay_va_exceptions' => 'VA REVIEW'] as $t => $label) {
    if (!$has($t)) continue;
    $last = (int)($state['last_' . $t] ?? -1);
    $max = (int)($db->fetchOne("SELECT COALESCE(MAX(id),0) m FROM $t")['m'] ?? 0);
    if ($last < 0) { $state['last_' . $t] = $max; continue; } // first run: baseline, no alert
    if ($max > $last) {
        $c = (int)$db->fetchOne("SELECT COUNT(*) c FROM $t WHERE id>?", [$last])['c'];
        $issues[] = "$label: $c new item(s) in $t (ids " . ($last + 1) . "-$max). Review in Super Admin.";
    }
    $state['last_' . $t] = $max;
}

$host = parse_url((string)Env::get('PUBLIC_CORE_URL', ''), PHP_URL_HOST) ?: gethostname();
if (!$issues) { echo date('c') . " OK no new issues ($host)\n"; }
else {
    $body = "CBS alert from $host at " . date('Y-m-d H:i:s') . "\n\n- " . implode("\n- ", $issues) . "\n\nRead-only alert. Check before acting. Never post payments by hand.\n";
    echo $body;
    $to = (string)Env::get('ALERT_EMAIL', '');
    if (!$dry && $to !== '') {
        $subj = "[CBS ALERT] $host: " . count($issues) . ' issue(s)';
        $ok = smtp_send($to, $subj, $body) || @mail($to, $subj, $body, "From: cbs-alert@$host\r\nContent-Type: text/plain; charset=utf-8");
        echo $ok ? "mail sent\n" : "mail FAILED\n";
    } elseif (!$dry) { echo "ALERT_EMAIL not set, no mail sent\n"; }
}
if (!$dry) { @file_put_contents($stateFile, json_encode($state), LOCK_EX); }
