<?php

declare(strict_types=1);

namespace Pmsrapi\V2\Http\Middleware;

use Closure;
use Pmsrapi\V2\Cache\RateLimiter;
use Pmsrapi\V2\Core\Config;
use Pmsrapi\V2\Exception\RateLimitException;
use Pmsrapi\V2\Http\Middleware;
use Pmsrapi\V2\Http\Request;
use Pmsrapi\V2\Http\Response;

/**
 * Per-caller request throttling via the Redis-backed RateLimiter.
 *
 * The caller is keyed by bearer token when present (so a token's budget is
 * shared across IPs) and falls back to the client IP for anonymous traffic.
 * Adds standard X-RateLimit-* headers; throws 429 with Retry-After when the
 * budget is exhausted.
 *
 * The static service token (ms_server_token) is not counted. It is the token
 * every other service of the cluster calls this one with (its `universe` entry),
 * so a budget keyed by it would be ONE budget shared by all callers: under
 * ordinary load they refuse each other at random (seen on OrderLemon's stage on
 * 2026-12-01: shop.ms answered 429 to bookings.ms, the API and login.ms alike).
 * Tokens issued by TokenStore and anonymous callers are still limited. Set
 * "service_token": true to count the service token as well.
 *
 * Tunable via secret config:
 *   "rate_limit": { "enabled": true, "max": 120, "window": 60, "service_token": false }
 */
final class RateLimitMiddleware implements Middleware
{
    public function __construct(
        private readonly Config $config,
        private readonly RateLimiter $limiter,
    ) {}

    public function process(Request $request, Closure $next): Response
    {
        // The debug + hive dashboards poll frequently and are admin-only — never throttle them.
        if (str_starts_with($request->path, '/_debug') || str_starts_with($request->path, '/hive')) {
            return $next($request);
        }

        if ((bool) $this->config->secret('rate_limit.enabled', true) === false) {
            return $next($request);
        }

        if ($this->isServiceToken($request) && (bool) $this->config->secret('rate_limit.service_token', false) === false) {
            return $next($request);
        }

        $max = (int) $this->config->secret('rate_limit.max', 120);
        $window = (int) $this->config->secret('rate_limit.window', 60);

        $result = $this->limiter->hit($this->identify($request), $max, $window);

        if (!$result->allowed) {
            throw new RateLimitException($result->retryAfter);
        }

        return $next($request)
            ->withHeader('X-RateLimit-Limit', (string) $result->limit)
            ->withHeader('X-RateLimit-Remaining', (string) $result->remaining);
    }

    /** True when the caller presents the static ms_server_token (constant-time compare). */
    private function isServiceToken(Request $request): bool
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '' || !$this->config->hasSecret('ms_server_token')) {
            return false;
        }

        return hash_equals($this->config->serverToken(), $token);
    }

    private function identify(Request $request): string
    {
        $token = $request->bearerToken();
        if ($token !== null && $token !== '') {
            return 'tok:' . substr(hash('sha256', $token), 0, 32);
        }

        return 'ip:' . $request->ip;
    }
}
