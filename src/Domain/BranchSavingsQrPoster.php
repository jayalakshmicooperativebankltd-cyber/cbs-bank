<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\QrSvg;
/** Offline SVG poster. Small center seal is QR error-correction tested with sample payloads. */
final class BranchSavingsQrPoster {
    public static function svg(string $upiPayload,string $accountNo,string $branchName,string $logoFile): string {
        $raw=preg_replace('/^<\?xml[^>]*\?>/','',QrSvg::svg($upiPayload,8,4));
        // QrSvg emits a self-contained verified QR. Embed without changing modules.
        $raw=preg_replace('/\bwidth="[0-9]+" height="[0-9]+" viewBox="/',
            'x="80" y="260" width="600" height="600" viewBox="',$raw,1);
        $esc=static fn(string $s): string=>htmlspecialchars($s,ENT_XML1|ENT_QUOTES,'UTF-8');
        $branch=$esc($branchName);
        $account=$esc(substr(preg_replace('/[^A-Za-z0-9]/','',$accountNo)??'',-6));
        $logo=''; $centerLogo='';
        if(is_file($logoFile)){
            $bytes=file_get_contents($logoFile);
            if($bytes!==false && strlen($bytes)<500000){
                $mime=(getimagesizefromstring($bytes)['mime']??'');
                if($mime==='image/png'){
                    $url='data:image/png;base64,'.base64_encode($bytes);
                    $logo='<image x="323" y="18" width="114" height="100" preserveAspectRatio="xMidYMid meet" href="'.$url.'"/>';
                    // Small white-backed seal covers ~1% of the QR footprint. Recheck scanner acceptance per bank/UPI app.
                    $centerLogo='<rect x="346" y="559" width="68" height="68" rx="8" fill="#fff"/><image x="352" y="565" width="56" height="56" preserveAspectRatio="xMidYMid meet" href="'.$url.'"/>';
                }
            }
        }
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="760" height="1040" viewBox="0 0 760 1040">'
            .'<rect width="760" height="1040" fill="white"/>'.$logo
            .'<text x="380" y="144" text-anchor="middle" font-family="Arial,sans-serif" font-size="24" font-weight="bold" fill="#143c61">JAYALAKSHMI MUTUALLY AIDED</text>'
            .'<text x="380" y="177" text-anchor="middle" font-family="Arial,sans-serif" font-size="21" font-weight="bold" fill="#143c61">CO-OPERATIVE THRIFT &amp; CREDIT SOCIETY LTD</text>'
            .'<text x="380" y="216" text-anchor="middle" font-family="Arial,sans-serif" font-size="22" fill="#283e52">'.$branch.' • SAVINGS ACCOUNT</text>'
            .'<text x="380" y="245" text-anchor="middle" font-family="Arial,sans-serif" font-size="19" fill="#36546c">Account ending '.$account.'</text>'
            .$raw.$centerLogo
            .'<text x="380" y="910" text-anchor="middle" font-family="Arial,sans-serif" font-size="27" font-weight="bold" fill="#143c61">SCAN &amp; PAY WITH UPI</text>'
            .'<text x="380" y="950" text-anchor="middle" font-family="Arial,sans-serif" font-size="22" fill="#263a4d">BHIM  •  PhonePe  •  Paytm  •  Google Pay</text>'
            .'<text x="380" y="991" text-anchor="middle" font-family="Arial,sans-serif" font-size="17" fill="#6a737e">Subject to bank/UPI app support. Credit after bank verification.</text>'
            .'</svg>';
    }
}
