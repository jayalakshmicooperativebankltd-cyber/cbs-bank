<?php
declare(strict_types=1);
/**
 * Re-attaches orphaned InnoDB .ibd files to a rebuilt jlkc_cbs5 schema.
 *
 * Needed because the InnoDB system tablespace (ibdata1) was replaced, which
 * drops the catalog entries that map table names to their .ibd files. The data
 * pages survive, so the tables can be recreated and the old tablespaces
 * re-imported.
 *
 * Phases (run in order):
 *   backup   copy the orphaned .ibd/.frm files out of the MySQL data directory
 *   create   recreate the empty database (data directory must be cleared offline first)
 *   rebuild  recreate the schema from schema.sql + seed.sql + runtime migrations
 *   import   discard each fresh tablespace and import the backed-up one
 *   verify   report row counts per table
 */
$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';
require __DIR__ . '/sql_runner.php';

use Jayalakshmi\Core\{Database, Env};
use Jayalakshmi\Domain\{CustomerAccountAdminService, EmployeeRoleService};

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "Run from CLI only.\n"); exit(2); }

$phase   = $argv[1] ?? '';
$dbName  = Env::get('DB_NAME', 'jlkc_cbs5');
$dataDir = rtrim(getenv('MYSQL_DATA_DIR') ?: 'C:/xampp/mysql/data', '/\\') . '/' . $dbName;
$backup  = rtrim(getenv('IBD_BACKUP_DIR') ?: 'C:/Users/HP/Desktop/jlkc_cbs5_ibd_backup', '/\\');

function out(string $m): void { echo $m . "\n"; flush(); }

/** Tables that have a recoverable tablespace, derived from the backup folder. */
function backedUpTables(string $backup): array {
    $tables = [];
    foreach (glob($backup . '/*.ibd') ?: [] as $file) {
        $tables[] = basename($file, '.ibd');
    }
    sort($tables);
    return $tables;
}

/**
 * Splits a SHOW CREATE TABLE body into its secondary indexes and foreign keys,
 * each with the ALTER clause needed to add it back. PRIMARY KEY is left alone:
 * it is the clustered index and must stay in place for the import to line up.
 *
 * @return array{0:list<array{name:string,add:string}>,1:list<array{name:string,add:string}>}
 */
function parseDdl(string $create): array {
    $indexes = []; $fks = [];
    foreach (explode("\n", $create) as $line) {
        $line = rtrim(trim($line), ',');
        if (preg_match('/^CONSTRAINT `([^`]+)` (FOREIGN KEY .+)$/', $line, $m)) {
            $fks[] = ['name' => $m[1], 'add' => "ADD CONSTRAINT `{$m[1]}` {$m[2]}"];
        } elseif (preg_match('/^(UNIQUE |FULLTEXT |SPATIAL )?KEY `([^`]+)` (.+)$/', $line, $m)) {
            $type = trim($m[1]);
            $indexes[] = ['name' => $m[2], 'add' => trim("ADD $type KEY `{$m[2]}` {$m[3]}")];
        }
    }
    return [$indexes, $fks];
}

switch ($phase) {

case 'backup':
    if (!is_dir($dataDir)) { fwrite(STDERR, "Data directory not found: $dataDir\n"); exit(1); }
    if (!is_dir($backup) && !mkdir($backup, 0777, true)) { fwrite(STDERR, "Cannot create $backup\n"); exit(1); }
    $copied = 0; $bytes = 0;
    foreach (glob($dataDir . '/*') ?: [] as $file) {
        if (!is_file($file)) continue;
        $dest = $backup . '/' . basename($file);
        if (!copy($file, $dest)) { fwrite(STDERR, "Failed to copy $file\n"); exit(1); }
        $copied++; $bytes += filesize($file);
    }
    out("Backed up $copied files (" . round($bytes / 1048576, 1) . " MB) to $backup");
    out('Tablespaces available for recovery: ' . count(backedUpTables($backup)));
    break;

case 'create':
    $tables = backedUpTables($backup);
    if (count($tables) < 90) {
        fwrite(STDERR, 'Refusing to continue: only ' . count($tables) . " tablespaces backed up in $backup\n");
        exit(1);
    }
    // The data directory has to be cleared with the server stopped. Deleting
    // tablespace files under a running mysqld wedges it in "Closing tables".
    $leftover = glob($dataDir . '/*') ?: [];
    if ($leftover) {
        fwrite(STDERR, 'Data directory is not empty (' . count($leftover) . " files). Stop MySQL and remove $dataDir first.\n");
        exit(1);
    }
    // Connect without a default schema: the database does not exist yet.
    $pdo = new PDO(
        'mysql:host=' . Env::get('DB_HOST', '127.0.0.1') . ';port=' . Env::int('DB_PORT', 3306),
        Env::get('DB_USER', ''),
        Env::get('DB_PASSWORD', '')
    );
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    out("Created empty database $dbName");
    break;

case 'rebuild':
    $db = Database::fromEnv();
    runSqlFile($db, $root . '/database/schema.sql');
    runSqlFile($db, $root . '/database/seed.sql');
    (new EmployeeRoleService($db))->ensureSchema();
    (new CustomerAccountAdminService($db))->ensureSchema();
    $count = $db->fetchOne(
        "SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema=?",
        [$dbName]
    );
    out("Schema rebuilt: {$count['c']} tables created");
    break;

case 'import':
    $db  = Database::fromEnv();
    $pdo = $db->pdo();
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

    $tables = backedUpTables($backup);
    $ddl = [];
    foreach ($tables as $table) {
        $row = $db->fetchOne("SHOW CREATE TABLE `$table`");
        if ($row) $ddl[$table] = parseDdl($row['Create Table']);
    }

    // Without a .cfg file InnoDB refuses to import into a table that has secondary
    // indexes, so every index and foreign key is stripped first and rebuilt after.
    foreach ($ddl as $table => [$indexes, $fks]) {
        foreach ($fks as $fk) {
            try { $pdo->exec("ALTER TABLE `$table` DROP FOREIGN KEY `{$fk['name']}`"); } catch (Throwable) {}
        }
    }
    foreach ($ddl as $table => [$indexes, $fks]) {
        foreach ($indexes as $ix) {
            try { $pdo->exec("ALTER TABLE `$table` DROP INDEX `{$ix['name']}`"); } catch (Throwable) {}
        }
    }

    $ok = []; $failed = [];
    foreach ($tables as $table) {
        if (!isset($ddl[$table])) { $failed[$table] = 'no table definition'; continue; }
        try {
            $pdo->exec("ALTER TABLE `$table` DISCARD TABLESPACE");
            if (!copy($backup . "/$table.ibd", $dataDir . "/$table.ibd")) {
                throw new RuntimeException('copy failed');
            }
            $pdo->exec("ALTER TABLE `$table` IMPORT TABLESPACE");
            $ok[$table] = (int)$db->fetchOne("SELECT COUNT(*) AS c FROM `$table`")['c'];
        } catch (Throwable $e) {
            $failed[$table] = $e->getMessage();
            try { $pdo->exec("DROP TABLE `$table`"); } catch (Throwable) {}
        }
    }

    // Tables whose tablespace could not be imported are recreated empty.
    if ($failed) runSqlFile($db, $root . '/database/schema.sql');

    $indexErrors = [];
    foreach ($ddl as $table => [$indexes, $fks]) {
        foreach ($indexes as $ix) {
            try { $pdo->exec("ALTER TABLE `$table` {$ix['add']}"); }
            catch (Throwable $e) { $indexErrors[] = "$table.{$ix['name']}: " . $e->getMessage(); }
        }
    }
    foreach ($ddl as $table => [$indexes, $fks]) {
        foreach ($fks as $fk) {
            try { $pdo->exec("ALTER TABLE `$table` {$fk['add']}"); }
            catch (Throwable $e) { $indexErrors[] = "$table.{$fk['name']}: " . $e->getMessage(); }
        }
    }

    // IMPORT does not carry the auto-increment counter, so realign it with the data.
    foreach (array_keys($ok) as $table) {
        $col = $db->fetchOne(
            "SELECT column_name AS c FROM information_schema.columns
             WHERE table_schema=? AND table_name=? AND extra LIKE '%auto_increment%'",
            [$dbName, $table]
        );
        if (!$col) continue;
        $max = (int)$db->fetchOne("SELECT COALESCE(MAX(`{$col['c']}`),0) AS m FROM `$table`")['m'];
        try { $pdo->exec("ALTER TABLE `$table` AUTO_INCREMENT=" . ($max + 1)); } catch (Throwable) {}
    }

    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    out('Imported: ' . count($ok) . ' | failed: ' . count($failed));
    foreach ($ok as $t => $c) if ($c > 0) out(sprintf('  %-38s %d rows', $t, $c));
    foreach ($failed as $t => $m) out("  FAILED $t :: $m");
    foreach ($indexErrors as $e) out("  INDEX/FK NOT RESTORED $e");
    break;

case 'verify':
    $db = Database::fromEnv();
    $rows = $db->fetchAll(
        "SELECT table_name AS t FROM information_schema.tables WHERE table_schema=? ORDER BY table_name",
        [$dbName]
    );
    $total = 0;
    foreach ($rows as $r) {
        $c = (int)$db->fetchOne("SELECT COUNT(*) AS c FROM `{$r['t']}`")['c'];
        $total += $c;
        if ($c > 0) out(sprintf('%-38s %d', $r['t'], $c));
    }
    out('---');
    out(count($rows) . " tables, $total rows total");
    break;

default:
    fwrite(STDERR, "Usage: php bin/ibd_recover.php backup|create|rebuild|import|verify\n");
    exit(2);
}
