<?php
declare(strict_types=1);
function cbs_api_base(): string {
    $env = getenv('CBS_API_BASE');
    if (is_string($env) && $env !== '') {
        return rtrim($env, '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    return $scheme.'://'.$host;
}
