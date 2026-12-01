<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Env,HttpException};

/** Server-only Razorpay Basic Auth transport; never exposed to browser. */
final class RazorpayLinkApi {
    private $transport;
    public function __construct(?callable $transport=null) {$this->transport=$transport;}
    public function create(array $payload): array {return $this->request('POST','/payment_links',$payload);}
    /** Razorpay Order for Standard Checkout (opens the native payment modal instead of a hosted link page). */
    public function createOrder(array $payload): array {return $this->request('POST','/orders',$payload);}
    public function fetch(string $id): array {
        if(!preg_match('/^plink_[A-Za-z0-9]{8,70}$/D',$id))throw new HttpException(400,'Invalid provider link ID');
        return $this->request('GET','/payment_links/'.rawurlencode($id),null);
    }
    public function fetchOrder(string $id): array {
        if(!preg_match('/^order_[A-Za-z0-9]{8,70}$/D',$id))throw new HttpException(400,'Invalid order ID');
        return $this->request('GET','/orders/'.rawurlencode($id),null);
    }
    public function fetchPayment(string $id): array {
        if(!preg_match('/^pay_[A-Za-z0-9]{8,70}$/D',$id))throw new HttpException(400,'Invalid payment ID');
        return $this->request('GET','/payments/'.rawurlencode($id),null);
    }
    public function fetchOrderPayments(string $orderId): array {
        if(!preg_match('/^order_[A-Za-z0-9]{8,70}$/D',$orderId))throw new HttpException(400,'Invalid order ID');
        return $this->request('GET','/orders/'.rawurlencode($orderId).'/payments',null);
    }
    /** Reusable (multiple_use) Razorpay QR code for a current account. */
    public function createQrCode(array $payload): array {return $this->request('POST','/payments/qr_codes',$payload);}
    public function closeQrCode(string $id): array {
        if(!preg_match('/^qr_[A-Za-z0-9]{8,70}$/D',$id))throw new HttpException(400,'Invalid QR code ID');
        return $this->request('POST','/payments/qr_codes/'.rawurlencode($id).'/close',null);
    }
    /** Smart Collect virtual account (bank_account receiver) for one CBS account. Gated separately from Payment Links. */
    public function createVirtualAccount(array $payload): array {return $this->request('POST','/virtual_accounts',$payload,'RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED');}
    /**
     * Smart Collect: GET /v1/virtual_accounts/{va_id}/payments.
     * The response is tied to a single Razorpay-issued VA, never to client-supplied CBS notes.
     * Razorpay docs: count <= 100, skip, from/to (Unix seconds).
     */
    public function fetchVirtualAccountPayments(string $id, array $options = []): array {
        if (!preg_match('/^va_[A-Za-z0-9]{8,70}$/D', $id)) {
            throw new HttpException(400, 'Invalid Smart Collect virtual account ID');
        }
        $allowed = ['count', 'skip', 'from', 'to'];
        foreach ($options as $key => $value) {
            if (!in_array($key, $allowed, true) || !is_int($value) || $value < 0) {
                throw new HttpException(400, 'Invalid Smart Collect query parameter');
            }
        }
        $count = $options['count'] ?? 100;
        $skip = $options['skip'] ?? 0;
        if ($count < 1 || $count > 100 || $skip > 2000000000 ||
            (isset($options['from'], $options['to']) && $options['from'] > $options['to'])) {
            throw new HttpException(400, 'Invalid Smart Collect pagination or date window');
        }
        $query = ['count' => $count, 'skip' => $skip];
        if (isset($options['from'])) $query['from'] = $options['from'];
        if (isset($options['to'])) $query['to'] = $options['to'];
        return $this->request('GET', '/virtual_accounts/' . rawurlencode($id) . '/payments?' . http_build_query($query), null,
            'RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED');
    }
    private function request(string $method,string $path,?array $payload,string $gate='RAZORPAY_PAYMENT_LINKS_ENABLED'): array {
        if(!RazorpaySettings::bool($gate,false))throw new HttpException(503,$gate==='RAZORPAY_PAYMENT_LINKS_ENABLED'?'Payment Links disabled in CBS configuration':'Smart Collect virtual accounts disabled in CBS configuration');
        $key=RazorpaySettings::secret('RAZORPAY_KEY_ID');$secret=RazorpaySettings::secret('RAZORPAY_KEY_SECRET');
        if($key===''||$secret==='')throw new HttpException(503,'Razorpay API credentials not configured');
        $uri='https://api.razorpay.com/v1'.$path;
        if($this->transport!==null){$out=($this->transport)($method,$uri,$payload,$key,$secret);if(!is_array($out))throw new HttpException(502,'Provider response not JSON');return $out;}
        $json=$payload===null?'':json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $headers=['Authorization: Basic '.base64_encode($key.':'.$secret),'Accept: application/json'];
        if($payload!==null)$headers[]='Content-Type: application/json';
        if(function_exists('curl_init')) {
            $ch=curl_init($uri);$opt=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
            if($payload!==null)$opt[CURLOPT_POSTFIELDS]=$json;
            curl_setopt_array($ch,$opt);$raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$failed=$raw===false;curl_close($ch);
            if($failed)throw new HttpException(502,'Razorpay transport unavailable');
        } else {
            $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$json,'timeout'=>8,'ignore_errors'=>true],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
            $raw=@file_get_contents($uri,false,$ctx);$status=0;
            foreach($http_response_header??[] as $line){if(preg_match('~^HTTP/\S+\s+(\d{3})~',$line,$m))$status=(int)$m[1];}
            if($raw===false)throw new HttpException(502,'Razorpay transport unavailable');
        }
        if(!is_string($raw)||strlen($raw)>1048576)throw new HttpException(502,'Invalid provider response length');
        $data=json_decode($raw,true);
        if($status<200||$status>=300||!is_array($data)){
            // Log the provider error server-side (never returned to the client) to aid debugging.
            error_log('RAZORPAY_API '.$method.' '.$path.' -> HTTP '.$status.' '.substr((string)$raw,0,400));
            // Do not leak provider errors, API keys, customer PII, or upstream response body.
            throw new HttpException(502,'Razorpay API request failed (HTTP '.$status.')');
        }
        return $data;
    }
}
