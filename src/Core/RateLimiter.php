<?php
declare(strict_types=1);
namespace Jayalakshmi\Core;
final class RateLimiter {
    public function __construct(private Database $db){}
    public function hit(string $bucket,int $limit,int $windowSeconds): void {
        $now=time(); $start=intdiv($now,$windowSeconds)*$windowSeconds;
        $this->db->execute("INSERT INTO rate_limits(bucket_key,window_start,hit_count,updated_at) VALUES(?,?,1,NOW()) ON DUPLICATE KEY UPDATE hit_count=hit_count+1,updated_at=NOW()",[$bucket,$start]);
        $row=$this->db->fetchOne("SELECT hit_count FROM rate_limits WHERE bucket_key=? AND window_start=?",[$bucket,$start]);
        if((int)($row['hit_count']??0)>$limit) throw new HttpException(429,'Too many requests');
    }
}
