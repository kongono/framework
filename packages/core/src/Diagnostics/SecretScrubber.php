<?php

declare(strict_types=1);

namespace Kongono\Core\Diagnostics;

use Kongono\Core\Config;
use Stringable;
use Throwable;

/**
 * Scrubs credential, API key, URI/DSN password, PEM key, JWT, cookie, and JSON/quoted secret patterns
 * before logging or AI transmission. Optional strict mode (`scrubStrict()` / `KONGONO_AI_REDACT_STRICT=1`)
 * additionally masks unkeyed PII (emails, phones, SSNs, Luhn-valid payment cards) and internal URLs/private IPs.
 */
final class SecretScrubber
{
    /** @var list<array{0: string, 1: string}> */
    private const array RULES = [
        // PEM private keys (complete OR truncated e.g. via substr()) using non-backtracking unrolled pattern
        ['/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[^-]*+(?:-(?!----END [A-Z0-9 ]*PRIVATE KEY-----)[^-]*+)*+(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|\z)/', '[REDACTED_PRIVATE_KEY]'],
        // Database, cache, queue, mail, FTP, LDAP, WS, and HTTP URI credentials (handles @ inside passwords)
        ['/(postgres(?:ql)?|pgsql|mysql|mariadb|redis|rediss|amqp|amqps|mongodb(?:\+srv)?|https?|smtps?|ftps?|sftp|ldaps?|wss?):\/\/[^\s:@\/"\']*+:[^\s\/"\']+@/i', '$1://[REDACTED]@'],
        // Provider API keys, Stripe live/test/restricted keys, Resend, GitHub tokens, Slack tokens, webhook secrets, AWS keys, S3 presigned sigs
        ['/sk-ant-[A-Za-z0-9_-]{16,}/', '[REDACTED]'],
        ['/sk-(?:proj-|live_|test_)?[A-Za-z0-9_-]{16,}/', '[REDACTED]'],
        ['/(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{16,}/', '[REDACTED]'],
        ['/AIza[0-9A-Za-z_-]{20,}/', '[REDACTED]'],
        ['/\bgsk_[A-Za-z0-9_-]{20,}\b/', '[REDACTED]'],
        ['/\bre_[A-Za-z0-9_]{16,}\b/', '[REDACTED]'],
        ['/\bgh[pousr]_[A-Za-z0-9]{20,}\b/', '[REDACTED]'],
        ['/github_pat_[A-Za-z0-9_]{20,}/', '[REDACTED]'],
        ['/\bkgn_pat_[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{16,}\b/', '[REDACTED]'],
        ['/whsec_[A-Za-z0-9_-]{16,}/', '[REDACTED]'],
        ['/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/', '[REDACTED]'],
        ['/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/', '[REDACTED]'],
        ['/(X-Amz-Signature=)[^&\s"\']+/i', '$1[REDACTED]'],
        ['/(X-Amz-Security-Token=)[^&\s"\']+/i', '$1[REDACTED]'],
        // Authorization headers (Bearer including ':', '%', '=', Basic, Digest, AWS4-HMAC-SHA256) and Cookie / Set-Cookie header lines
        ['/Bearer\s+[A-Za-z0-9._~+:\/%-]+={0,3}/i', 'Bearer [REDACTED]'],
        ['/Basic\s+[A-Za-z0-9+\/_-]+={0,3}/i', 'Basic [REDACTED]'],
        ['/(Authorization\s*:\s*(?:Digest|AWS4-HMAC-SHA256)\s+)[^\r\n]+/i', '$1[REDACTED]'],
        ['/\b((?:set-)?cookie\s*:\s*)[^\r\n]+/i', '$1[REDACTED]'],
        ['/\b(kongono_(?:session|remember)=)[^;\s"\']+/i', '$1[REDACTED]'],
        ['/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{8,}\b/', '[REDACTED_JWT]'],
    ];

    /** @var list<string> */
    private const array SENSITIVE_KEYS = [
        'password',
        'passwd',
        'passphrase',
        'password_hash',
        'password_confirmation',
        'secret',
        'secret_key',
        'secret_access_key',
        'api_key',
        'apikey',
        'app_key',
        'token',
        'jwt',
        'access_token',
        'refresh_token',
        'csrf_token',
        'xsrf_token',
        'session_token',
        'auth_token',
        '_csrf',
        'authorization',
        'proxy_authorization',
        'private_key',
        'private_key_pem',
        'client_secret',
        'webhook_secret',
        'cookie',
        'set_cookie',
        'session_id',
        'signing_key',
        'credential',
        'credentials',
        'x_amz_signature',
        'x_amz_security_token',
        'x_goog_api_key',
        'x_kongono_key',
        'stripe_signature',
        'php_auth_pw',
        'credit_card',
        'card_number',
        'cvv',
        'cvc',
        'ssn',
        'otp',
        'totp',
        'recovery_code',
    ];

    /** @var list<string> */
    private const array SENSITIVE_KEY_PREFIXES = [
        'password_',
        'passwd_',
        'passphrase_',
        'secret_',
        'token_',
        'cookie_',
        'private_key_',
        'api_key_',
        'apikey_',
        'session_id_',
        'credential_',
        'credit_card_',
        'card_number_',
    ];

    /** @var list<array{0: string, 1: string}> Additional fail-closed PII & internal-topology rules applied by `scrubStrict()`. */
    private const array STRICT_RULES = [
        // Internal/private URLs & DSNs (RFC-1918, link-local 169.254/16, CGNAT 100.64/10, IPv6 ULA/link-local, internal TLDs)
        [
            '/(postgres(?:ql)?|pgsql|mysql|mariadb|redis|rediss|amqp|amqps|mongodb(?:\+srv)?|https?|smtps?|ftps?|sftp|ldaps?|wss?):\/\/(?:\[REDACTED\]@)?(?:(?:10\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:172\.(?:1[6-9]|2\d|3[01])\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:192\.168\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:169\.254\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:\[(?:f[cd][0-9a-f]{2}|fe[89ab][0-9a-f]):[0-9a-f:]+\])|(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\.(?:internal|local|corp|lan|intranet|private|localdomain|home\.arpa|svc\.cluster\.local|cluster\.local)))(?::\d{1,5})?/i',
            '$1://[REDACTED_INTERNAL_HOST]',
        ],
        // Standalone internal hostnames outside URLs (excluding bare .local to avoid code property false positives)
        [
            '/(?<![A-Za-z0-9_.\/-])(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.(?:internal|corp|lan|intranet|private|localdomain|home\.arpa|svc\.cluster\.local|cluster\.local))(?![A-Za-z0-9_-])/i',
            '[REDACTED_INTERNAL_HOST]',
        ],
        // Standalone RFC-1918, link-local (AWS/GCP metadata 169.254.169.254), and CGNAT IPv4 addresses (preserves 127.0.0.1 loopback)
        [
            '/(?<![0-9.])(?:(?:10\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:172\.(?:1[6-9]|2\d|3[01])\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:192\.168\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:169\.254\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))|(?:100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)))(?![0-9.])/',
            '[REDACTED_PRIVATE_IP]',
        ],
        // Unkeyed email addresses (excludes URLs like https://example.com/@user and already-redacted [REDACTED]@host)
        [
            '/\b[A-Za-z0-9._%+\-]{1,64}@[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,61}[A-Za-z0-9])?)+\b/',
            '[REDACTED_EMAIL]',
        ],
        // Unkeyed US Social Security Numbers (excludes UUIDs and ISO dates)
        [
            '/(?<![0-9A-Za-z-])(?!000|666|9\d\d)\d{3}-(?!00)\d{2}-(?!0000)\d{4}(?![0-9A-Za-z-])/',
            '[REDACTED_SSN]',
        ],
        // Unkeyed formatted phone numbers (international E.164 and North-American 3-3-4 formats)
        [
            '/(?<![0-9A-Za-z.\-])(?:\+[1-9]\d{0,2}[\s.\-](?:\(\d{2,4}\)|\d{2,4})[\s.\-]?\d{3,4}[\s.\-]?\d{3,4}|\+[1-9]\d{9,14}|\(\d{3}\)\s?\d{3}[\s.\-]\d{4}|\d{3}[\s.\-]\d{3}[\s.\-]\d{4})(?![0-9A-Za-z.\-])/',
            '[REDACTED_PHONE]',
        ],
    ];

    public static function scrub(string $text): string
    {
        $result = $text;
        foreach (self::RULES as [$pattern, $replacement]) {
            $replaced = preg_replace($pattern, $replacement, $result);
            if (!is_string($replaced)) {
                // Fail closed if PCRE hits backtrack/JIT limits so secrets can NEVER leak unscrubbed
                return '[REDACTED: SCRUB_FAILED]';
            }
            $result = $replaced;
        }

        return self::scrubSensitiveAssignments($result);
    }

    /**
     * Strict fail-closed redaction: runs `scrub()` AND masks unkeyed PII (emails, phone numbers,
     * US SSNs, Luhn-valid payment card numbers) plus internal/private URLs, hostnames, and RFC-1918/metadata IPs.
     */
    public static function scrubStrict(string $text): string
    {
        $result = self::scrub($text);
        if ('[REDACTED: SCRUB_FAILED]' === $result) {
            return $result;
        }

        // Luhn-verified payment card numbers run before phone/SSN patterns so 16-digit PANs match as a single card
        $cardScrubbed = preg_replace_callback(
            '/(?<![0-9A-Za-z])(?:[3456](?:[ -]?\d){12,18})(?![0-9A-Za-z])/',
            static function (array $m): string {
                $digits = preg_replace('/\D+/', '', $m[0]);
                if (!is_string($digits)) {
                    return '[REDACTED_CARD]';
                }
                $len = strlen($digits);
                if ($len < 13 || $len > 19 || !self::passesLuhn($digits)) {
                    return $m[0];
                }

                return '[REDACTED_CARD]';
            },
            $result,
        );
        if (!is_string($cardScrubbed)) {
            return '[REDACTED: SCRUB_FAILED]';
        }
        $result = $cardScrubbed;

        foreach (self::STRICT_RULES as [$pattern, $replacement]) {
            $replaced = preg_replace($pattern, $replacement, $result);
            if (!is_string($replaced)) {
                return '[REDACTED: SCRUB_FAILED]';
            }
            $result = $replaced;
        }

        return $result;
    }

    /** Check whether `KONGONO_AI_REDACT_STRICT` is enabled in the process environment. */
    public static function isStrictAiRedactionEnabled(): bool
    {
        $raw = strtolower(trim(Config::env('KONGONO_AI_REDACT_STRICT') ?? ''));

        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Scrub text destined for an AI companion or LLM payload.
     * Uses `scrubStrict()` when `$strict === true` or `KONGONO_AI_REDACT_STRICT=1`; otherwise `scrub()`.
     */
    public static function scrubForAi(string $text, ?bool $strict = null): string
    {
        $useStrict = $strict ?? self::isStrictAiRedactionEnabled();

        return $useStrict ? self::scrubStrict($text) : self::scrub($text);
    }

    /**
     * Recursively scrub structured arrays with `scrubStrict()` (credentials + unkeyed PII + internal URLs/IPs).
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function scrubArrayStrict(array $data, int $depth = 0): array
    {
        if ($depth >= 16) {
            return ['_truncated' => '[MAX_DEPTH]'];
        }

        $out = [];
        foreach ($data as $key => $value) {
            $safeKey = is_string($key) ? self::scrubStrict($key) : $key;
            if (is_string($key) && self::isSensitiveKey($key)) {
                $out[$safeKey] = '[REDACTED]';
                continue;
            }

            if (is_string($value)) {
                $out[$safeKey] = self::scrubStrict($value);
            } elseif (is_array($value)) {
                $out[$safeKey] = self::scrubArrayStrict($value, $depth + 1);
            } elseif ($value instanceof Throwable) {
                $out[$safeKey] = sprintf('[%s] %s', $value::class, self::scrubStrict($value->getMessage()));
            } elseif ($value instanceof Stringable) {
                $out[$safeKey] = self::scrubStrict((string) $value);
            } elseif (is_object($value)) {
                $out[$safeKey] = sprintf('[object %s]', $value::class);
            } else {
                $out[$safeKey] = $value;
            }
        }

        return $out;
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; --$i) {
            $n = ord($digits[$i]) - 48;
            if ($n < 0 || $n > 9) {
                return false;
            }
            if ($double) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $double = !$double;
        }

        return 0 === $sum % 10;
    }

    /**
     * Linear-time key-value assignment scrubber using `isSensitiveKey()` so arbitrarily long keys
     * (>48 chars, camelCase, snake_case, kebab-case) are redacted consistently without PCRE backtracking.
     */
    private static function scrubSensitiveAssignments(string $text): string
    {
        $patterns = [
            // Double-quoted values (`"key": "val"`, `key="val"`, `'key' => "val"`)
            [
                '/(["\']?)([A-Za-z_][A-Za-z0-9_.-]{1,255}+)\1(\s*(?:=>|[:=])\s*)"(?!\[REDACTED)(?!Bearer\s+\[REDACTED)(?!Basic\s+\[REDACTED)(?:\\\\.|[^"\\\\\r\n])*+"/i',
                '"[REDACTED]"',
                false,
            ],
            // Single-quoted values (`'key' => 'val'`, `key='val'`)
            [
                '/(["\']?)([A-Za-z_][A-Za-z0-9_.-]{1,255}+)\1(\s*(?:=>|[:=])\s*)\'(?!\[REDACTED)(?!Bearer\s+\[REDACTED)(?!Basic\s+\[REDACTED)(?:\\\\.|[^\'\\\\\r\n])*+\'/i',
                "'[REDACTED]'",
                false,
            ],
            // Unquoted values (`KEY=val`, `key: val`, `key => val`) — never clobber JSON/PHP `{`, `[`, `null`, `true`, `false`
            [
                '/(["\']?)([A-Za-z_][A-Za-z0-9_.-]{1,255}+)\1(\s*(?:=>|[:=])\s*)(?!\[REDACTED)(?!(?:Bearer|Basic|Digest|AWS4-HMAC-SHA256)\s+\[REDACTED)([^\s,;\]\[\{\}"\']+)/i',
                '[REDACTED]',
                true,
            ],
        ];

        $result = $text;
        foreach ($patterns as [$pattern, $redactedVal, $isUnquoted]) {
            $replaced = preg_replace_callback(
                $pattern,
                static function (array $m) use ($redactedVal, $isUnquoted): string {
                    if (!self::isSensitiveKey($m[2])) {
                        return $m[0];
                    }
                    if ($isUnquoted) {
                        $rawVal = strtolower($m[4] ?? '');
                        if (in_array($rawVal, ['null', 'true', 'false'], true)) {
                            return $m[0];
                        }
                        // Preserve valid JSON syntax when redacting unquoted scalar values under double-quoted JSON keys
                        if ('"' === $m[1] && str_contains($m[3], ':')) {
                            return $m[1] . $m[2] . $m[1] . $m[3] . '"[REDACTED]"';
                        }
                    }

                    return $m[1] . $m[2] . $m[1] . $m[3] . $redactedVal;
                },
                $result,
            );
            if (!is_string($replaced)) {
                return '[REDACTED: SCRUB_FAILED]';
            }
            $result = $replaced;
        }

        return $result;
    }

    /**
     * Recursively scrub structured arrays (logs, diagnostics, API/MCP payloads, AI context).
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function scrubArray(array $data, int $depth = 0): array
    {
        if ($depth >= 16) {
            return ['_truncated' => '[MAX_DEPTH]'];
        }

        $out = [];
        foreach ($data as $key => $value) {
            $safeKey = is_string($key) ? self::scrub($key) : $key;
            if (is_string($key) && self::isSensitiveKey($key)) {
                $out[$safeKey] = '[REDACTED]';
                continue;
            }

            if (is_string($value)) {
                $out[$safeKey] = self::scrub($value);
            } elseif (is_array($value)) {
                $out[$safeKey] = self::scrubArray($value, $depth + 1);
            } elseif ($value instanceof Throwable) {
                $out[$safeKey] = sprintf('[%s] %s', $value::class, self::scrub($value->getMessage()));
            } elseif ($value instanceof Stringable) {
                $out[$safeKey] = self::scrub((string) $value);
            } elseif (is_object($value)) {
                // Never pass un-scrubbed arbitrary objects (which json_encode may serialize with secret properties)
                $out[$safeKey] = sprintf('[object %s]', $value::class);
            } else {
                $out[$safeKey] = $value;
            }
        }

        return $out;
    }

    public static function isSensitiveKey(string $key): bool
    {
        // Normalize camelCase, acronyms (DBPassword, APISecret, JWTToken, SSHPrivateKey), and kebab-case into snake_case
        $snake = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', trim($key));
        $snake = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $snake);
        $normalized = strtolower(str_replace(['-', '.', ' '], '_', $snake));

        foreach (self::SENSITIVE_KEYS as $needle) {
            if (
                $normalized === $needle
                || str_ends_with($normalized, '_' . $needle)
                || str_contains($normalized, '_' . $needle . '_')
            ) {
                return true;
            }
        }
        foreach (self::SENSITIVE_KEY_PREFIXES as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
