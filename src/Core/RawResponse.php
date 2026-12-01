<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class RawResponse { public function __construct(public string $body,public string $contentType='text/plain; charset=utf-8',public int $status=200,public array $headers=[]){$this->headers=['Content-Type'=>$contentType]+$headers;} }
