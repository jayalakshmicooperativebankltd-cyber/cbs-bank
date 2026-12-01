<?php
declare(strict_types=1);
$uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($uri !== '/' && $uri !== '') {
    $file = __DIR__.$uri;
    if (is_file($file)) {
        return false;
    }
    if (is_dir($file)) {
        $normalized = rtrim($uri, '/');
        if ($uri === $normalized) {
            header('Location: '.$normalized.'/', true, 301);
            exit;
        }
        $index = rtrim($file, '/\\').DIRECTORY_SEPARATOR.'index.php';
        if (is_file($index)) {
            require $index;
            return true;
        }
    }
}
if ($uri === '/' || $uri === '') {
    // Razorpay dashboard webhook (bare domain root POST) → verified ledger credit handler.
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        require __DIR__.'/webhook/razorpay.php';
        return true;
    }
    require __DIR__.'/home.php';
    return true;
}
require __DIR__.'/index.php';
