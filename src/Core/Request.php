<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class Request {
    public readonly string $method; public readonly string $path; public readonly array $query; public readonly array $headers; private ?array $json=null; private ?string $rawBody=null;
    public function __construct(?string $method=null,?string $uri=null){
        $this->method=strtoupper($method??($_SERVER['REQUEST_METHOD']??'GET'));
        $this->path=rawurldecode(parse_url($uri??($_SERVER['REQUEST_URI']??'/'),PHP_URL_PATH)?:'/');
        $this->query=$_GET;
        $h=[]; foreach($_SERVER as $k=>$v){ if(str_starts_with($k,'HTTP_')) $h[strtolower(str_replace('_','-',substr($k,5)))]=$v; }
        if(isset($_SERVER['CONTENT_TYPE'])) $h['content-type']=$_SERVER['CONTENT_TYPE'];
        if(isset($_SERVER['HTTP_AUTHORIZATION'])) $h['authorization']=$_SERVER['HTTP_AUTHORIZATION'];
        $this->headers=$h;
    }
    public function header(string $name,?string $default=null): ?string { return $this->headers[strtolower($name)]??$default; }
    public function raw(): string {
        if($this->rawBody!==null) return $this->rawBody;
        $len=(int)($_SERVER['CONTENT_LENGTH']??0); $max=Env::int('MAX_JSON_BODY_BYTES',1048576);
        if($len>$max) throw new HttpException(413,'Request body too large');
        return $this->rawBody=file_get_contents('php://input') ?: '';
    }
    public function json(): array {
        if($this->json!==null) return $this->json;
        $raw=$this->raw();
        if($raw==='') return $this->json=[];
        try{$v=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new HttpException(400,'Invalid JSON body');}
        if(!is_array($v)) throw new HttpException(400,'JSON object required');
        return $this->json=$v;
    }
}
