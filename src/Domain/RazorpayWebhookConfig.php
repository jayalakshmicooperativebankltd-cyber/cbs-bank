<?php
declare(strict_types=1);
namespace Jayalakshmi\Domain;
use Jayalakshmi\Core\Env;

/** Razorpay inbound webhook URLs and secret from .env (Dashboard registration must match). */
final class RazorpayWebhookConfig {
    private const DEFAULT_PRIMARY = 'https://collections.jlkcbank.in/webhook/razorpay.php';
    private const DEFAULT_ALT = 'https://collections.jlkcbank.in';

    public static function primaryUrl(): string {
        return self::normalizeUrl((string)(Env::get('RAZORPAY_WEBHOOK_URL', '') ?? ''), self::DEFAULT_PRIMARY);
    }

    public static function altUrl(): string {
        return self::normalizeUrl((string)(Env::get('RAZORPAY_WEBHOOK_URL_ALT', '') ?? ''), self::DEFAULT_ALT);
    }

    /** Both Dashboard URLs (primary + explicit path); same RAZORPAY_WEBHOOK_SECRET for each. */
    public static function urls(): array {
        $out = [];
        foreach ([self::primaryUrl(), self::altUrl()] as $u) {
            if ($u !== '' && !in_array($u, $out, true)) {
                $out[] = $u;
            }
        }
        return $out;
    }

    public static function secret(): string {
        return RazorpaySettings::secret('RAZORPAY_WEBHOOK_SECRET');
    }

    public static function secretConfigured(): bool {
        return self::secret() !== '';
    }

    public static function info(): array {
        return [
            'webhook_secret_configured' => self::secretConfigured(),
            'webhook_url' => self::primaryUrl(),
            'webhook_url_alt' => self::altUrl(),
            'webhook_urls' => self::urls(),
            'handler_script' => '/webhook/razorpay.php',
            'note' => 'Register webhook_url and/or webhook_url_alt in Razorpay Dashboard with the same RAZORPAY_WEBHOOK_SECRET.',
        ];
    }

    /** Whether the current HTTP request hit one of the configured webhook URLs (host + path). */
    public static function matchesCurrentRequest(): bool {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        $cur = rtrim($uri, '/') ?: '/';
        foreach (self::urls() as $url) {
            $p = parse_url($url);
            if (strtolower((string)($p['host'] ?? '')) !== $host) {
                continue;
            }
            $path = rtrim((string)($p['path'] ?? ''), '/') ?: '/';
            if ($path === $cur) {
                return true;
            }
        }
        return false;
    }

    private static function normalizeUrl(string $raw, string $fallback): string {
        $s = trim($raw);
        if ($s === '') {
            return $fallback;
        }
        if (!preg_match('#^https://#i', $s)) {
            $s = 'https://'.ltrim($s, '/');
        }
        return rtrim($s, '/');
    }
}