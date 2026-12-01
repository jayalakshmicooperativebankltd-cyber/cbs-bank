<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class Router {
    private array $routes=[];
    public function add(string $method,string $pattern,callable $handler): void { $this->routes[]=[$method,$pattern,$this->compile($pattern),$handler]; }
    public function any(array $methods,string $pattern,callable $handler): void { foreach($methods as $m)$this->add($m,$pattern,$handler); }
    private function compile(string $pattern): string {
        $regex=''; $offset=0;
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)(:path)?\}/',$pattern,$matches,PREG_OFFSET_CAPTURE);
        foreach($matches[0] as $i=>$full){
            [$token,$pos]=$full;
            $regex.=preg_quote(substr($pattern,$offset,$pos-$offset),'~');
            $name=$matches[1][$i][0]; $greedy=($matches[2][$i][0]??'')===':path';
            $regex.=$greedy?'(?P<'.$name.'>.+)':'(?P<'.$name.'>[^/]+)';
            $offset=$pos+strlen($token);
        }
        $regex.=preg_quote(substr($pattern,$offset),'~');
        return '~^'.$regex.'$~';
    }
    public function dispatch(Request $r): never {
        if($r->method==='OPTIONS'){ http_response_code(204); exit; }
        foreach($this->routes as [$m,$pattern,$regex,$handler]){
            if($m!==$r->method) continue;
            if(preg_match($regex,$r->path,$matches)){
                $params=[]; foreach($matches as $k=>$v) if(is_string($k)) $params[$k]=$v;
                $result=$handler($r,$params);
                if($result instanceof RawResponse) { http_response_code($result->status); foreach($result->headers as $k=>$v) header("$k: $v"); echo $result->body; exit; }
                Response::json($result);
            }
        }
        throw new HttpException(404,'Route not found');
    }
}
