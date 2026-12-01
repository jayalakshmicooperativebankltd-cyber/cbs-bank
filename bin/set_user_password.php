<?php
declare(strict_types=1);
/**
 * List branch users and set a new random password for one of them (run on the server).
 *
 *   php bin/set_user_password.php --branch=vizag          # list users of branches matching "vizag"
 *   php bin/set_user_password.php --user=USERNAME         # set a NEW random password for that user
 *
 * The password is printed ONCE and is never stored in plain text (Argon2id/bcrypt hash only).
 * The user is also unlocked and, where supported, asked to change it at next login.
 */
use Jayalakshmi\Core\{AuthService, Database};

require dirname(__DIR__) . '/src/bootstrap.php';

$opt = [];
foreach ($argv as $a) { if (preg_match('/^--(branch|user)=(.+)$/', $a, $m)) $opt[$m[1]] = $m[2]; }
$db = Database::fromEnv();

if (isset($opt['branch'])) {
    $like = '%' . $opt['branch'] . '%';
    $rows = $db->fetchAll(
        "SELECT u.id,u.username,u.role,u.active,b.code branch_code,b.name branch_name
         FROM users u JOIN branches b ON b.id=u.branch_id
         WHERE (b.name LIKE ? OR b.code LIKE ?) ORDER BY u.role,u.username",
        [$like, $like]
    );
    if (!$rows) { echo "No users found for branch like '{$opt['branch']}'.\n"; exit(1); }
    foreach ($rows as $r) {
        printf("%-4s %-22s %-12s %-8s %s (%s)\n", $r['id'], $r['username'], $r['role'], $r['active'] ? 'active' : 'INACTIVE', $r['branch_name'], $r['branch_code']);
    }
    exit(0);
}

if (!isset($opt['user'])) { fwrite(STDERR, "Usage: --branch=NAME (list) or --user=USERNAME (reset)\n"); exit(2); }

$u = $db->fetchOne('SELECT id,username,role FROM users WHERE username=?', [$opt['user']]);
if (!$u) { fwrite(STDERR, "User not found: {$opt['user']}\n"); exit(1); }
if (in_array($u['role'], ['SUPER_ADMIN'], true)) { fwrite(STDERR, "Refusing to reset a SUPER_ADMIN here.\n"); exit(1); }

// 16 chars: guaranteed upper, lower, digit and symbol, from a CSPRNG.
$sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '#@%+='];
$pw = '';
foreach ($sets as $s) $pw .= $s[random_int(0, strlen($s) - 1)];
$all = implode('', $sets);
while (strlen($pw) < 16) $pw .= $all[random_int(0, strlen($all) - 1)];
$pw = str_shuffle($pw);

$db->execute(
    'UPDATE users SET password_hash=?,password_changed_at=NOW(),failed_login_count=0,locked_until=NULL WHERE id=?',
    [AuthService::hashPassword($pw), (int)$u['id']]
);
try { $db->execute('UPDATE users SET must_change_password=1 WHERE id=?', [(int)$u['id']]); } catch (Throwable) {}

echo "User:     {$u['username']} ({$u['role']})\n";
echo "Password: {$pw}\n";
echo "Shown once. Give it to the user securely and ask them to change it at first login.\n";
