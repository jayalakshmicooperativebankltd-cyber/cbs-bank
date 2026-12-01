<?php
declare(strict_types=1);
/**
 * Backfill the Link Payment Statement from Razorpay for checkout orders created before the statement existed.
 * Read-only towards Razorpay (GET /orders/{id}/payments) and never touches the ledger or balances.
 *   - captured payment on an order CBS has credited (status PAID)  -> SUCCESS row with the CBS reference
 *   - failed payment attempt                                        -> FAILED row
 *   - captured payment on an order CBS has NOT credited             -> reported only (needs reconciliation)
 * Payer names did not exist before the statement, so old rows show mobile / UPI ID instead.
 * Safe to rerun (rows are keyed by Razorpay payment id).
 * Usage: php bin/backfill_shared_link_payments.php [--customer=ID] [--days=N]
 */
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
use Jayalakshmi\Core\Database;
use Jayalakshmi\Domain\{RazorpayLinkApi,SharedLinkPaymentStatement};

$opt=getopt('',['customer::','days::']);
$where=['1=1'];$args=[];
if(isset($opt['customer'])){$where[]='customer_id=?';$args[]=(int)$opt['customer'];}
$days=isset($opt['days'])?max(1,(int)$opt['days']):90;$where[]='created_at >= NOW() - INTERVAL '.$days.' DAY';

$db=Database::fromEnv();$api=new RazorpayLinkApi();$stmt=new SharedLinkPaymentStatement($db);
$orders=$db->fetchAll('SELECT * FROM razorpay_orders WHERE '.implode(' AND ',$where).' ORDER BY id',$args);
$ok=0;$failed=0;$uncredited=[];$errors=0;
foreach($orders as $o){
    try{$list=$api->fetchOrderPayments((string)$o['provider_order_id']);}
    catch(Throwable $e){$errors++;fwrite(STDERR,"SKIP {$o['provider_order_id']}: {$e->getMessage()}\n");continue;}
    $ctx=SharedLinkPaymentStatement::orderContext($o);
    foreach((is_array($list['items']??null)?$list['items']:[]) as $p){
        if(!is_array($p))continue;
        $st=strtolower((string)($p['status']??''));
        if($st==='captured'){
            if((string)$o['status']==='PAID'&&(string)($o['ledger_reference']??'')!==''){
                if($stmt->record($p,'SUCCESS',(string)$o['ledger_reference'],$ctx))$ok++;
            } else $uncredited[]=$o['provider_order_id'].' / '.($p['id']??'?').' ₹'.number_format(((int)($p['amount']??0))/100,2);
        } elseif($st==='failed'){
            if($stmt->record($p,'FAILED',null,$ctx))$failed++;
        }
    }
}
echo 'Orders checked: '.count($orders)."\nSUCCESS rows: $ok\nFAILED rows: $failed\nProvider errors: $errors\n";
if($uncredited){echo "Captured at Razorpay but NOT credited in this CBS database (reconcile these):\n  ".implode("\n  ",$uncredited)."\n";}
