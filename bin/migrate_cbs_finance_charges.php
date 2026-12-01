<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only');}
require dirname(__DIR__).'/src/bootstrap.php';
$db=\Jayalakshmi\Core\Database::fromEnv();
$column=$db->fetchOne("SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='loan_products' AND column_name='upfront_limit_bps'");
if((int)$column['n']===0){
    $db->execute('ALTER TABLE loan_products ADD COLUMN upfront_limit_bps INT NOT NULL DEFAULT 0');
}
$db->execute('CREATE TABLE IF NOT EXISTS cbs_loan_fee_snapshots (
    loan_id INT NOT NULL PRIMARY KEY,
    processing_paise BIGINT NOT NULL,
    upfront_paise BIGINT NOT NULL,
    FOREIGN KEY(loan_id) REFERENCES loans(id)
) ENGINE=InnoDB');
echo "CBS finance amendment migration installed. Existing loan terms are unchanged.\n";
