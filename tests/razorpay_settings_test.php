<?php
declare(strict_types=1);
// Super Admin Razorpay settings tests. STAGING DATABASE ONLY (guarded). No Razorpay network calls.
// Uses obvious fake fixture values; never reads or prints real keys.
require dirname(__DIR__) . '/src/bootstrap.php';

use Jayalakshmi\Core\{Database, Env, HttpException};
use Jayalakshmi\Domain\RazorpaySettings;

$failures = 0; $passes = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$failures, &$passes): void {
    if ($ok) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n"; }
};
$throwsStatus = function (callable $fn, int $status): bool {
    try { $fn(); return false; } catch (HttpException $e) { return $e->status === $status; }
};

$dbName = (string) Env::get('DB_NAME', '');
$dbHost = (string) Env::get('DB_HOST', '');
if (!str_contains($dbName, 'staging') || !in_array($dbHost, ['127.0.0.1', 'localhost'], true)) {
    echo "SKIP: refusing to run against DB_NAME=$dbName DB_HOST=$dbHost\n";
    exit(0);
}
if (strlen((string) Env::get('APP_SECRET', '')) < 32) {
    echo "FAIL: APP_SECRET missing or too short; secrets cannot be stored\n";
    exit(1);
}

$db = Database::fromEnv();
$admin = ['id' => 1, 'role' => 'SUPER_ADMIN'];
const FAKE_SECRET = 'fixture-secret-AAAA-1234567890';
const FAKE_WEBHOOK = 'fixture-whsec-9876543210';
const NAMES = ['RAZORPAY_KEY_ID', 'RAZORPAY_KEY_SECRET', 'RAZORPAY_WEBHOOK_SECRET', 'RAZORPAY_PAYMENT_LINKS_ENABLED', 'RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED'];
$cleanup = function () use ($db): void {
    $db->execute('DELETE FROM razorpay_settings WHERE setting_key IN (?,?,?,?,?)', NAMES);
    RazorpaySettings::forget();
};

$cleanup();

// Access control.
$check('non-admin cannot save', $throwsStatus(fn() => RazorpaySettings::save($db, ['RAZORPAY_KEY_ID' => 'rzp_test_fixture1234'], ['id' => 9, 'role' => 'ADMIN']), 403));

// Validation.
$check('bad key id rejected', $throwsStatus(fn() => RazorpaySettings::save($db, ['RAZORPAY_KEY_ID' => 'not-a-key'], $admin), 400));
$check('key secret with spaces rejected', $throwsStatus(fn() => RazorpaySettings::save($db, ['RAZORPAY_KEY_SECRET' => 'has space in it 1234567890'], $admin), 400));
$check('bad flag value rejected', $throwsStatus(fn() => RazorpaySettings::save($db, ['RAZORPAY_PAYMENT_LINKS_ENABLED' => 'maybe'], $admin), 400));

// Save valid values.
RazorpaySettings::save($db, [
    'RAZORPAY_KEY_ID' => 'rzp_test_fixture1234',
    'RAZORPAY_KEY_SECRET' => FAKE_SECRET,
    'RAZORPAY_WEBHOOK_SECRET' => FAKE_WEBHOOK,
    'RAZORPAY_PAYMENT_LINKS_ENABLED' => 'false',
    'RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED' => 'true',
], $admin);

// Encrypted at rest: stored bytes must not contain the plaintext.
$stored = $db->fetchOne("SELECT setting_value,is_secret FROM razorpay_settings WHERE setting_key='RAZORPAY_KEY_SECRET'");
$check('secret stored with is_secret=1', $stored !== null && (int) $stored['is_secret'] === 1);
$check('secret not stored in plaintext', $stored !== null && !str_contains((string) $stored['setting_value'], FAKE_SECRET));

// Reads come back decrypted through the service.
RazorpaySettings::forget();
$check('get() returns decrypted key secret', RazorpaySettings::secret('RAZORPAY_KEY_SECRET') === FAKE_SECRET);
$check('get() returns decrypted webhook secret', RazorpaySettings::secret('RAZORPAY_WEBHOOK_SECRET') === FAKE_WEBHOOK);
$check('DB flag overrides .env default (virtual accounts on)', RazorpaySettings::bool('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED') === true);
$check('DB flag false overrides any .env value', RazorpaySettings::bool('RAZORPAY_PAYMENT_LINKS_ENABLED', true) === false);

// The view must never contain secret values or fragments.
$view = json_encode(RazorpaySettings::view(), JSON_THROW_ON_ERROR);
$check('view contains no secret value', !str_contains($view, FAKE_SECRET) && !str_contains($view, FAKE_WEBHOOK));
$check('view masks key id to prefix + last 4', str_contains($view, 'rzp_test_****1234'));
$check('view reports secrets as configured, not their content', RazorpaySettings::view()['key_secret']['configured'] === true);

// Blank secret keeps the current value.
RazorpaySettings::save($db, ['RAZORPAY_KEY_SECRET' => '', 'RAZORPAY_WEBHOOK_SECRET' => ''], $admin);
RazorpaySettings::forget();
$check('blank secret keeps current value', RazorpaySettings::secret('RAZORPAY_KEY_SECRET') === FAKE_SECRET);

// Clear falls back to .env.
RazorpaySettings::save($db, ['clear' => ['RAZORPAY_WEBHOOK_SECRET']], $admin);
RazorpaySettings::forget();
$envWebhook = (string) (Env::get('RAZORPAY_WEBHOOK_SECRET') ?? '');
$check('clear removes DB row', $db->fetchOne("SELECT 1 ok FROM razorpay_settings WHERE setting_key='RAZORPAY_WEBHOOK_SECRET'") === null);
$check('after clear, value comes from .env', RazorpaySettings::secret('RAZORPAY_WEBHOOK_SECRET') === trim($envWebhook));

// Tampering with the stored ciphertext must be detected, not silently used.
$db->execute("UPDATE razorpay_settings SET setting_value=? WHERE setting_key='RAZORPAY_KEY_SECRET'", [base64_encode(str_repeat('x', 60))]);
RazorpaySettings::forget();
$check('tampered ciphertext is refused', $throwsStatus(fn() => RazorpaySettings::secret('RAZORPAY_KEY_SECRET'), 503));

$cleanup();
echo "Result: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
