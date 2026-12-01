<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class HttpException extends \RuntimeException { public function __construct(public readonly int $status,string $message){parent::__construct($message);} }
