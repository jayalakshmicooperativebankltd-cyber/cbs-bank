<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
use PDO;
final class Database {
    public function __construct(private readonly PDO $pdo) {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
        $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);
    }
    public static function fromEnv(): self {
        $host=Env::get('DB_HOST','127.0.0.1'); $port=Env::int('DB_PORT',3306); $db=Env::get('DB_NAME','jayalakshmi_cbs');
        $user=Env::get('DB_USER',''); $pass=Env::get('DB_PASSWORD','');
        $dsn="mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
        return new self(new PDO($dsn,$user,$pass,[PDO::MYSQL_ATTR_INIT_COMMAND=>"SET NAMES utf8mb4"]));
    }
    public function pdo(): PDO { return $this->pdo; }
    public function fetchOne(string $sql,array $params=[]): ?array { $s=$this->pdo->prepare($sql); $s->execute($params); $r=$s->fetch(); return $r===false?null:$r; }
    public function fetchAll(string $sql,array $params=[]): array { $s=$this->pdo->prepare($sql); $s->execute($params); return $s->fetchAll() ?: []; }
    public function execute(string $sql,array $params=[]): int { $s=$this->pdo->prepare($sql); $s->execute($params); return $s->rowCount(); }
    public function insert(string $sql,array $params=[]): int { $this->execute($sql,$params); return (int)$this->pdo->lastInsertId(); }
    public function transaction(callable $fn): mixed {
        $this->pdo->beginTransaction();
        try{$v=$fn($this); $this->pdo->commit(); return $v;}catch(\Throwable $e){ if($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
    }
}
