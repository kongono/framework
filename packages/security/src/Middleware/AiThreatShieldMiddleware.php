<?php

declare(strict_types=1);

namespace Kongono\Security\Middleware;

use Closure;
use Kongono\Core\Cache\AtomicCacheInterface;
use Kongono\Core\Cache\CacheInterface;
use Kongono\Http\HttpException;
use Kongono\Http\Response;
use Kongono\Http\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Autonomous AI-hacker & automated recon defense middleware.
 *
 * Defends persistent-runtime Kongono apps with:
 * - Zero-trust IP ban enforcement backed by any CacheInterface
 * - Configurable recon honeypot trap paths (/.env, /wp-login.php, /actuator/env, etc.)
 * - Hidden form honeypot field trap (catches blind form-filling bots)
 * - 404/401/405 reconnaissance burst auto-banning
 * - Cost-aware compute/AI budget limiting per client window
 * - Content-negotiated HTML error pages for browsers and lightweight JSON for APIs/bots
 * - Optional allowlist for local development loopback or trusted healthcheck IPs
 */
final readonly class AiThreatShieldMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    public const array DEFAULT_HONEYPOT_PATHS = [
        '/.env',
        '/.env.local',
        '/.env.production',
        '/.git/config',
        '/wp-login.php',
        '/wp-admin',
        '/xmlrpc.php',
        '/phpinfo.php',
        '/actuator/env',
        '/config.php.bak',
        '/server-status',
    ];

    /** @var list<string> */
    private array $canonicalHoneypotPaths;

    /** @var list<string> */
    private array $normalizedAllowList;

    /**
     * @param list<string>                                             $honeypotPaths
     * @param (Closure(ServerRequestInterface): string)|null           $clientResolver
     * @param list<string>                                             $allowList
     * @param (Closure(int, string, string, int): string)|null         $htmlRenderer
     */
    public function __construct(
        private CacheInterface $cache,
        array $honeypotPaths = self::DEFAULT_HONEYPOT_PATHS,
        private ?string $honeypotField = '_hp_website',
        private int $banSeconds = 900,
        private int $maxProbesPerWindow = 15,
        private int $probeWindowSeconds = 60,
        private int $maxCostUnitsPerWindow = 0,
        private int $costWindowSeconds = 60,
        private ?Closure $clientResolver = null,
        array $allowList = [],
        private ?Closure $htmlRenderer = null,
    ) {
        $canonical = [];
        foreach ($honeypotPaths as $trap) {
            $norm = $this->canonicalizePath($trap);
            if ('/' !== $norm) {
                $canonical[] = $norm;
            }
        }
        $this->canonicalHoneypotPaths = array_values(array_unique($canonical));

        $allowed = [];
        foreach ($allowList as $entry) {
            $trimmed = trim($entry);
            if ('' !== $trimmed) {
                $allowed[] = $trimmed;
            }
        }
        $this->normalizedAllowList = array_values(array_unique($allowed));
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $clientId = $this->resolveClient($request);

        if ($this->isAllowListed($clientId)) {
            return $handler->handle($request)->withHeader('X-Kongono-Shield', 'allowlisted');
        }

        if ($this->isBanned($clientId)) {
            return $this->blockedResponse(
                $request,
                403,
                'KGN-SHIELD-403',
                'blocked',
                'Access denied by Kongono AI Threat Shield.',
                max(1, $this->banSeconds),
            );
        }

        $normalizedPath = $this->canonicalizePath($request->getUri()->getPath());
        if ($this->matchesHoneypotPath($normalizedPath)) {
            $this->ban($clientId, 'honeypot_path:' . $normalizedPath);

            return $this->blockedResponse(
                $request,
                403,
                'KGN-SHIELD-403',
                'honeypot-triggered',
                'Forbidden.',
                max(1, $this->banSeconds),
            );
        }

        if (null !== $this->honeypotField && '' !== $this->honeypotField) {
            [$triggered, $request] = $this->inspectHoneypotField($request, $this->honeypotField);
            if ($triggered) {
                $this->ban($clientId, 'honeypot_field:' . $this->honeypotField);

                return $this->blockedResponse(
                    $request,
                    403,
                    'KGN-SHIELD-403',
                    'honeypot-field',
                    'Forbidden.',
                    max(1, $this->banSeconds),
                );
            }
        }

        if ($this->maxCostUnitsPerWindow > 0 && $this->currentCostUnits($clientId) >= $this->maxCostUnitsPerWindow) {
            return $this->blockedResponse(
                $request,
                429,
                'KGN-SHIELD-BUDGET-429',
                'budget-exceeded',
                'Compute budget exceeded for this window.',
                max(1, $this->costWindowSeconds),
            );
        }

        try {
            $response = $handler->handle($request);
        } catch (HttpException $e) {
            if ($this->maxProbesPerWindow > 0 && (401 === $e->statusCode || 404 === $e->statusCode || 405 === $e->statusCode)) {
                $probes = $this->incrementProbes($clientId);
                if ($probes >= $this->maxProbesPerWindow) {
                    $this->ban($clientId, 'recon_burst');
                }
            }
            throw $e;
        }

        $status = $response->getStatusCode();
        if ($this->maxProbesPerWindow > 0 && (401 === $status || 404 === $status || 405 === $status)) {
            $probes = $this->incrementProbes($clientId);
            if ($probes >= $this->maxProbesPerWindow) {
                $this->ban($clientId, 'recon_burst');
            }
        }

        return $response->withHeader('X-Kongono-Shield', 'active');
    }

    public function isBanned(string $clientId): bool
    {
        return null !== $this->cache->get($this->banKey($clientId));
    }

    public function isAllowListed(string $clientId): bool
    {
        return in_array($clientId, $this->normalizedAllowList, true);
    }

    public function ban(string $clientId, string $reason = 'manual'): void
    {
        $this->cache->set($this->banKey($clientId), $reason, max(1, $this->banSeconds));
    }

    public function unban(string $clientId): void
    {
        $this->cache->delete($this->banKey($clientId));
    }

    /**
     * Record weighted cost units (e.g. LLM tokens, heavy PDF renders, expensive queries)
     * against a client identifier for the current budget window.
     */
    public function recordCostUnits(string $clientId, int $units): int
    {
        $key = $this->costKey($clientId);
        $delta = max(0, $units);
        $ttl = max(1, $this->costWindowSeconds) + 1;
        if ($this->cache instanceof AtomicCacheInterface) {
            return $this->cache->increment($key, $delta, $ttl);
        }

        $raw = $this->cache->get($key, 0);
        $current = is_int($raw) ? $raw : 0;
        $updated = $current + $delta;
        $this->cache->set($key, $updated, $ttl);

        return $updated;
    }

    public function currentCostUnits(string $clientId): int
    {
        $raw = $this->cache->get($this->costKey($clientId), 0);

        return is_int($raw) ? $raw : 0;
    }

    private function matchesHoneypotPath(string $normalizedPath): bool
    {
        foreach ($this->canonicalHoneypotPaths as $canonicalTrap) {
            if ($normalizedPath === $canonicalTrap || str_starts_with($normalizedPath, $canonicalTrap . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Canonicalize request paths before honeypot matching to defeat evasion via
     * `//.env`, `/../.env`, `/foo/../.env`, `/%2e%2e/.env`, `\.env`, `/.env;foo`, or trailing dots.
     */
    private function canonicalizePath(string $rawPath): string
    {
        $decoded = $rawPath;
        for ($i = 0; $i < 2; ++$i) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }
        $decoded = str_replace(["\0", '\\'], ['', '/'], $decoded);
        $collapsed = (string) preg_replace('#/+#', '/', '/' . ltrim($decoded, '/'));
        $segments = [];
        foreach (explode('/', $collapsed) as $seg) {
            // Strip RFC 3986 matrix parameters (e.g. /.env;foo=bar)
            $semi = strpos($seg, ';');
            if (false !== $semi) {
                $seg = substr($seg, 0, $semi);
            }
            if ('' === $seg || '.' === $seg) {
                continue;
            }
            if ('..' === $seg) {
                array_pop($segments);
                continue;
            }
            $cleaned = rtrim($seg, '. ');
            if ('' === $cleaned) {
                continue;
            }
            $segments[] = $cleaned;
        }

        return '/' . strtolower(implode('/', $segments));
    }

    /**
     * @return array{0: bool, 1: ServerRequestInterface}
     */
    private function inspectHoneypotField(ServerRequestInterface $request, string $field): array
    {
        $method = strtoupper($request->getMethod());
        if (!in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            return [false, $request];
        }
        $parsed = $request->getParsedBody();
        if (is_array($parsed) && array_key_exists($field, $parsed)) {
            $value = $parsed[$field];

            return [is_string($value) ? '' !== trim($value) : null !== $value && false !== $value, $request];
        }

        // Also inspect JSON payloads using bounded chunk reads so chunked transfers cannot OOM or bypass honeypots via >1 MiB padding
        if (str_contains(strtolower($request->getHeaderLine('Content-Type')), 'application/json')) {
            $stream = $request->getBody();
            $size = $stream->getSize();
            $maxBytes = 1_048_576;
            if (null !== $size && $size > $maxBytes) {
                throw new HttpException(413, 'Request payload exceeds maximum inspectable size.');
            }
            $seekable = $stream->isSeekable();
            if ($seekable) {
                $stream->rewind();
            }
            $raw = '';
            $exceeded = false;
            while (!$stream->eof()) {
                $chunk = $stream->read(65536);
                if ('' === $chunk) {
                    break;
                }
                $raw .= $chunk;
                if (strlen($raw) > $maxBytes) {
                    $exceeded = true;
                    break;
                }
            }
            if ($exceeded) {
                if ($seekable) {
                    $stream->rewind();
                }
                throw new HttpException(413, 'Request payload exceeds maximum inspectable size.');
            }
            if ($seekable) {
                $stream->rewind();
            } else {
                $request = $request->withBody(Stream::fromString($raw));
            }

            if ('' !== $raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && array_key_exists($field, $decoded)) {
                    $value = $decoded[$field];

                    return [is_string($value) ? '' !== trim($value) : null !== $value && false !== $value, $request];
                }
            }
        }

        return [false, $request];
    }

    private function incrementProbes(string $clientId): int
    {
        $window = max(1, $this->probeWindowSeconds);
        $bucket = (int) floor(time() / $window);
        $key = sprintf('threat_shield:probes:%s:%d', hash('sha256', $clientId), $bucket);
        if ($this->cache instanceof AtomicCacheInterface) {
            return $this->cache->increment($key, 1, $window + 1);
        }

        $raw = $this->cache->get($key, 0);
        $next = (is_int($raw) ? $raw : 0) + 1;
        $this->cache->set($key, $next, $window + 1);

        return $next;
    }

    private function resolveClient(ServerRequestInterface $request): string
    {
        if (null !== $this->clientResolver) {
            return ($this->clientResolver)($request);
        }

        $server = $request->getServerParams();

        return is_string($server['REMOTE_ADDR'] ?? null) && '' !== $server['REMOTE_ADDR']
            ? $server['REMOTE_ADDR']
            : 'local';
    }

    private function banKey(string $clientId): string
    {
        return 'threat_shield:ban:' . hash('sha256', $clientId);
    }

    private function costKey(string $clientId): string
    {
        return sprintf('threat_shield:cost:%s:%d', hash('sha256', $clientId), (int) floor(time() / max(1, $this->costWindowSeconds)));
    }

    private function blockedResponse(
        ServerRequestInterface $request,
        int $statusCode,
        string $errorCode,
        string $reasonHeader,
        string $message,
        int $retryAfterSeconds,
    ): Response {
        $headers = [
            'Retry-After' => (string) $retryAfterSeconds,
            'X-Kongono-Shield' => $reasonHeader,
            'Cache-Control' => 'no-store',
        ];

        if ($this->prefersHtml($request)) {
            $html = null !== $this->htmlRenderer
                ? ($this->htmlRenderer)($statusCode, $errorCode, $message, $retryAfterSeconds)
                : $this->defaultBlockedHtml($statusCode, $errorCode, $message, $retryAfterSeconds);

            return Response::html($html, $statusCode, $headers + [
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'",
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return Response::json([
            'error' => [
                'code' => $errorCode,
                'message' => $message,
            ],
        ], $statusCode, $headers);
    }

    private function prefersHtml(ServerRequestInterface $request): bool
    {
        if ('xmlhttprequest' === strtolower(trim($request->getHeaderLine('X-Requested-With')))) {
            return false;
        }
        $accept = strtolower($request->getHeaderLine('Accept'));
        if ('' === $accept || !str_contains($accept, 'text/html')) {
            return false;
        }
        $htmlPos = strpos($accept, 'text/html');
        $jsonPos = strpos($accept, 'application/json');

        return false === $jsonPos || $htmlPos < $jsonPos;
    }

    private function defaultBlockedHtml(
        int $statusCode,
        string $errorCode,
        string $message,
        int $retryAfterSeconds,
    ): string {
        $heading = 429 === $statusCode ? 'Too Many Requests' : 'Access Temporarily Restricted';
        $hint = 429 === $statusCode
            ? sprintf('This client exceeded the compute budget for the current window. Please try again in %d seconds.', $retryAfterSeconds)
            : sprintf('Automated threat protection temporarily restricted this connection. If you believe this is a mistake, wait %s and try again.', $this->formatDuration($retryAfterSeconds));

        $safeHeading = htmlspecialchars($heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCode = htmlspecialchars($errorCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeHint = htmlspecialchars($hint, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$statusCode} — {$safeHeading}</title>
  <style>
    :root { color-scheme: dark; }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      display: grid;
      place-items: center;
      padding: 24px;
      background: #0b1020;
      color: #e2e8f0;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
    }
    main {
      width: 100%;
      max-width: 480px;
      padding: 32px;
      border-radius: 16px;
      background: #12182b;
      border: 1px solid rgba(148, 163, 184, 0.22);
      box-shadow: 0 24px 60px rgba(0, 0, 0, 0.45);
    }
    .badge {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 5px 11px;
      border-radius: 999px;
      background: rgba(239, 68, 68, 0.14);
      border: 1px solid rgba(239, 68, 68, 0.35);
      color: #fca5a5;
      font: 600 12px/1 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      letter-spacing: 0.02em;
    }
    h1 {
      margin: 18px 0 10px;
      font-size: 24px;
      line-height: 1.25;
      letter-spacing: -0.02em;
      color: #f8fafc;
    }
    p {
      margin: 0 0 14px;
      font-size: 14px;
      line-height: 1.6;
      color: #94a3b8;
    }
    .meta {
      margin-top: 20px;
      padding-top: 16px;
      border-top: 1px solid rgba(148, 163, 184, 0.16);
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      font-size: 12px;
      color: #64748b;
    }
    a {
      color: #818cf8;
      text-decoration: none;
      font-weight: 600;
    }
    a:hover { text-decoration: underline; }
  </style>
</head>
<body>
  <main role="alert">
    <span class="badge">HTTP {$statusCode} &middot; {$safeCode}</span>
    <h1>{$safeHeading}</h1>
    <p>{$safeMessage}</p>
    <p>{$safeHint}</p>
    <div class="meta">
      <span>Kongono AI Threat Shield</span>
      <a href="/">Return Home</a>
    </div>
  </main>
</body>
</html>
HTML;
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' seconds';
        }
        $minutes = (int) ceil($seconds / 60);

        return 1 === $minutes ? '1 minute' : $minutes . ' minutes';
    }
}
