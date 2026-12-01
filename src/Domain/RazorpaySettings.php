<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\{Database,Env,HttpException};

/**
 * Razorpay keys and feature flags, editable by Super Admin.
 *
 * Precedence per setting: a row in razorpay_settings wins; otherwise the .env value is used,
 * so existing installs keep working with no migration of values. Secret values are stored
 * AES-256-GCM encrypted (key derived from APP_SECRET) and are NEVER returned by view().
 */
final class RazorpaySettings {
    /** Setting name => [is_secret, is_flag]. Names match the .env keys so the fallback is obvious. */
    private const KEYS = [
        'RAZORPAY_KEY_ID'                   => [0, 0],
        'RAZORPAY_KEY_SECRET'               => [1, 0],
        'RAZORPAY_WEBHOOK_SECRET'           => [1, 0],
        'RAZORPAY_PAYMENT_LINKS_ENABLED'    => [0, 1],
        'RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED' => [0, 1],
        'RAZORPAY_VA_AUTO_PROVISION'        => [0, 1], // Smart Collect V2: create VAs automatically for new eligible records (default OFF)
    ];
    private const CRYPTO_CONTEXT = 'JAYALAKSHMI-CBS-RAZORPAY-SETTINGS';

    /** Per-process cache: name => ['value' => ?string, 'source' => 'DB'|'ENV', 'is_secret' => bool]. */
    private static ?array $cache = null;
    private static bool $tableReady = false;

    public static function get(string $name): ?string {
        $rows = self::rows();
        if (array_key_exists($name, $rows)) {
            return $rows[$name]['value'];
        }
        return Env::get($name);
    }

    public static function secret(string $name): string {
        return trim((string) (self::get($name) ?? ''));
    }

    public static function bool(string $name, bool $default = false): bool {
        $v = self::get($name);
        if ($v === null) {
            return $default;
        }
        return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
    }

    /** Clear the per-process cache (after a save, and in tests). */
    public static function forget(): void {
        self::$cache = null;
        self::$tableReady = false;
    }

    /** Super Admin view. Never includes secret values or fragments of them. */
    public static function view(): array {
        $rows = self::rows();
        $src = static function (string $name) use ($rows): string {
            if (isset($rows[$name])) return 'DB';
            return Env::get($name) !== null && Env::get($name) !== '' ? 'ENV' : 'NONE';
        };
        $keyId = self::get('RAZORPAY_KEY_ID');
        return [
            'table_ready'    => self::$tableReady,
            'app_secret_ok'  => strlen((string) Env::get('APP_SECRET', '')) >= 32,
            'key_id'         => ['configured' => (string) $keyId !== '', 'masked' => self::mask((string) $keyId), 'source' => $src('RAZORPAY_KEY_ID')],
            'key_secret'     => ['configured' => self::secret('RAZORPAY_KEY_SECRET') !== '', 'source' => $src('RAZORPAY_KEY_SECRET')],
            'webhook_secret' => ['configured' => self::secret('RAZORPAY_WEBHOOK_SECRET') !== '', 'source' => $src('RAZORPAY_WEBHOOK_SECRET')],
            'payment_links_enabled'    => ['enabled' => self::bool('RAZORPAY_PAYMENT_LINKS_ENABLED'), 'source' => $src('RAZORPAY_PAYMENT_LINKS_ENABLED')],
            'virtual_accounts_enabled' => ['enabled' => self::bool('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED'), 'source' => $src('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED')],
            'va_auto_provision'        => ['enabled' => self::bool('RAZORPAY_VA_AUTO_PROVISION'), 'source' => $src('RAZORPAY_VA_AUTO_PROVISION')],
            'webhook'        => RazorpayWebhookConfig::info(),
        ];
    }

    /**
     * Save changes from the Super Admin form. Empty secret fields mean "keep current value".
     * `clear` lists setting names to remove from the DB (falls back to .env).
     */
    public static function save(Database $db, array $x, array $user): array {
        if (($user['role'] ?? '') !== 'SUPER_ADMIN') {
            throw new HttpException(403, 'Super Admin only');
        }
        self::rows();
        if (!self::$tableReady) {
            throw new HttpException(503, 'Razorpay settings table is missing. Run bin/migrate_razorpay_settings.php first.');
        }

        $changed = [];
        $clear = is_array($x['clear'] ?? null) ? $x['clear'] : [];
        foreach ($clear as $name) {
            $name = (string) $name;
            if (!array_key_exists($name, self::KEYS)) {
                throw new HttpException(400, 'Unknown setting: ' . $name);
            }
            $db->execute('DELETE FROM razorpay_settings WHERE setting_key=?', [$name]);
            $changed[] = $name . ' (reset to .env)';
        }

        foreach (self::KEYS as $name => [$isSecret, $isFlag]) {
            if (in_array($name, $clear, true) || !array_key_exists($name, $x)) {
                continue;
            }
            $raw = $x[$name];
            if ($isFlag) {
                $bool = self::parseBool($raw);
                if ($bool === null) {
                    throw new HttpException(400, $name . ' must be true or false');
                }
                self::upsert($db, $name, $bool ? 'true' : 'false', 0, (int) ($user['id'] ?? 0));
                $changed[] = $name;
                continue;
            }
            $value = trim((string) $raw);
            if ($value === '') {
                continue; // keep current value
            }
            self::validate($name, $value);
            if ($isSecret) {
                self::upsert($db, $name, self::encrypt($value), 1, (int) ($user['id'] ?? 0));
            } else {
                self::upsert($db, $name, $value, 0, (int) ($user['id'] ?? 0));
            }
            $changed[] = $name;
        }

        self::forget();
        if ($changed !== []) {
            (new AuditService($db))->add((int) ($user['id'] ?? 0), 'RAZORPAY_SETTINGS_UPDATE', 'RAZORPAY_SETTINGS', 1, ['changed' => $changed]);
        }
        return ['status' => 'SAVED', 'changed' => $changed] + self::view();
    }

    /** Validate a value without revealing it. Throws 400 with a generic message. */
    private static function validate(string $name, string $value): void {
        $ok = match ($name) {
            'RAZORPAY_KEY_ID'        => (bool) preg_match('/^rzp_(live|test)_[A-Za-z0-9]{8,64}$/D', $value),
            'RAZORPAY_KEY_SECRET'    => (bool) preg_match('/^[\x21-\x7E]{16,128}$/D', $value),
            'RAZORPAY_WEBHOOK_SECRET'=> (bool) preg_match('/^[\x21-\x7E]{8,128}$/D', $value),
            default                  => false,
        };
        if (!$ok) {
            throw new HttpException(400, $name === 'RAZORPAY_KEY_ID'
                ? 'Key ID must look like rzp_test_... or rzp_live_... with no spaces'
                : $name . ' has an invalid format (no spaces; check the value copied from Razorpay)');
        }
    }

    private static function parseBool(mixed $raw): ?bool {
        if (is_bool($raw)) return $raw;
        $s = strtolower(trim((string) $raw));
        if (in_array($s, ['1', 'true', 'yes', 'on'], true)) return true;
        if (in_array($s, ['0', 'false', 'no', 'off', ''], true)) return false;
        return null;
    }

    private static function upsert(Database $db, string $name, string $value, int $isSecret, int $userId): void {
        $db->execute(
            'INSERT INTO razorpay_settings(setting_key,setting_value,is_secret,updated_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_secret=VALUES(is_secret),updated_by=VALUES(updated_by)',
            [$name, $value, $isSecret, $userId ?: null]
        );
    }

    /** Load (once per process) every DB row, decrypting secrets. A missing table means "no DB overrides". */
    private static function rows(): array {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $out = [];
        try {
            $db = Database::fromEnv();
            $list = $db->fetchAll('SELECT setting_key,setting_value,is_secret FROM razorpay_settings');
            self::$tableReady = true;
        } catch (\PDOException $e) {
            if ((string) $e->getCode() !== '42S02') {
                throw $e; // database unreachable or permission problem: do not silently fall back
            }
            $list = []; // table not migrated yet
            self::$tableReady = false;
        }
        foreach ($list as $r) {
            $name = (string) $r['setting_key'];
            if (!array_key_exists($name, self::KEYS)) {
                continue;
            }
            $value = $r['setting_value'] === null ? null : (string) $r['setting_value'];
            if ((int) $r['is_secret'] === 1 && $value !== null) {
                $value = self::decrypt($value);
            }
            $out[$name] = ['value' => $value, 'source' => 'DB', 'is_secret' => (int) $r['is_secret'] === 1];
        }
        self::$cache = $out;
        return $out;
    }

    private static function cryptKey(): string {
        $app = (string) Env::get('APP_SECRET', '');
        if (strlen($app) < 32) {
            throw new HttpException(503, 'APP_SECRET must be at least 32 characters before Razorpay secrets can be stored');
        }
        return hash_hmac('sha256', self::CRYPTO_CONTEXT, $app, true);
    }

    private static function encrypt(string $plain): string {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::cryptKey(), OPENSSL_RAW_DATA, $iv, $tag, self::CRYPTO_CONTEXT);
        if ($cipher === false) {
            throw new HttpException(500, 'Encryption failed');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    private static function decrypt(string $stored): string {
        $raw = base64_decode($stored, true);
        if ($raw === false || strlen($raw) < 29) {
            throw new HttpException(503, 'Stored Razorpay secret is unreadable');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::cryptKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::CRYPTO_CONTEXT);
        if ($plain === false) {
            throw new HttpException(503, 'Stored Razorpay secret cannot be decrypted (APP_SECRET changed?)');
        }
        return $plain;
    }

    private static function mask(string $keyId): string {
        if ($keyId === '') return '';
        $prefix = preg_match('/^(rzp_(?:live|test)_)/', $keyId, $m) ? $m[1] : '';
        return $prefix . '****' . substr($keyId, -4);
    }
}
