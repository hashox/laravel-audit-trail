<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Middleware;

use Closure;
use Hashox\AuditTrail\Support\AuditConfig;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guest-access gate for the dashboard route group
 *
 *
 * Runs BEFORE any authentication/permission middleware and decides, for
 * unauthenticated requests only:
 * - guest access denied (the secure default — `allow_guest = false`):
 * 403, no redirect target invented (the package owns no login route);
 * - IP allowlist: when non-empty, the request IP — as resolved by
 * `$request->ip()`, i.e. through whatever trusted-proxy configuration the
 * host owns — must match an exact address or an IPv4/IPv6 CIDR range;
 * - access token: when `dashboard.guest_access_token` is configured,
 * the presented value must match (constant-time) arriving as query
 * `access_token`, `X-Audit-Token` header, or a Bearer `Authorization`
 * header. The configured token is never echoed, logged, or compared in
 * plain text beyond the hash_equals read (safeguards);
 * - read-only mode: guests may only use safe methods; POST /
 * PUT / PATCH / DELETE always 403 while `read_only_for_guest` is on, even
 * with a valid token.
 *
 * Authenticated requests pass through untouched — AuthorizeAuditAccess and
 * the abilities govern them.
 *
 * Every denial aborts with the same generic 403 body: no audit records, no
 * configured secrets, no hint of which check failed beyond a static reason
 * Failures are ordered cheapest-first (config → IP → token) but all
 * produce the same shape so the response cannot be used to probe the
 * configuration.
 *
 * @internal Concrete middleware (src/Http/Middleware/* —
 * Internal); the alias `audit-trail.guest` and its and
 * behavior are the documented surface.
 */
final class ValidateGuestAccess
{
    /** Query parameter carrying the guest token (example wire name). */
    public const TOKEN_QUERY_KEY = 'access_token';

    /** Dedicated header for API-style guest token input. */
    public const TOKEN_HEADER = 'X-Audit-Token';

    public function __construct(private readonly AuditConfig $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null) {
            return $next($request);
        }

        // Guests are denied unless the conservative relaxation
        // pair (requires_login = false AND allow_guest = true) is configured.
        if (! $this->config->allowGuest || $this->config->requiresLogin) {
            $this->deny('Guest access is not enabled.');
        }

        // An empty allowlist denies every guest (secure default);
        // trust boundaries (proxies) belong to the host's TrustProxies config,
        // which $request->ip() already honors.
        if (! self::ipAllowed($request->ip() ?? '', $this->config->guestIpAllowlist)) {
            $this->deny('This source is not allowed.');
        }

        // Token gating only exists when a token is configured; an
        // unconfigured token means IP restriction alone protects the route.
        if ($this->config->guestToken !== null && ! $this->tokenMatches($request)) {
            $this->deny('A valid access token is required.');
        }

        // Read-only is a floor — a valid guest token buys
        // viewing, never state changes.
        if ($this->config->readOnlyForGuest && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $this->deny('Guest access is read-only.');
        }

        return $next($request);
    }

    /**
     * Constant-time comparison against the configured token; the presented
     * value is discarded immediately after (never stored, logged, or
     * reflected — family safeguard).
     */
    private function tokenMatches(Request $request): bool
    {
        $presented = $this->presentedToken($request);

        return $presented !== null
            && hash_equals($this->config->guestToken, $presented);
    }

    /**
     * Token input surface (query for dashboard links, header for
     * API): first non-empty of query access_token, X-Audit-Token header,
     * Bearer Authorization header.
     */
    private function presentedToken(Request $request): ?string
    {
        $query = $request->query(self::TOKEN_QUERY_KEY);

        if (is_string($query) && $query !== '') {
            return $query;
        }

        $header = $request->header(self::TOKEN_HEADER);

        if (is_string($header) && $header !== '') {
            return $header;
        }

        $authorization = $request->header('Authorization');

        if (is_string($authorization) && preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Exact-address or CIDR membership for IPv4 and IPv6. Non-CIDR entries
     * compare canonically (whitespace-trimmed, case-folded for IPv6).
     *
     * @param  list<string>  $allowlist
     */
    public static function ipAllowed(string $ip, array $allowlist): bool
    {
        $ip = trim($ip);

        if ($ip === '') {
            return false;
        }

        foreach ($allowlist as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            if (! str_contains($entry, '/')) {
                if (strcasecmp($ip, $entry) === 0) {
                    return true;
                }

                continue;
            }

            if (self::ipInCidr($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bitwise network membership via inet_pton (works for v4 and v6; an
     * unparseable address or range never matches).
     */
    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr, 2);

        $ipBin = @inet_pton($ip);
        $networkBin = @inet_pton(trim($network));
        $bits = (int) $bits;

        if ($ipBin === false || $networkBin === false || strlen($ipBin) !== strlen($networkBin)) {
            return false;
        }

        $length = strlen($ipBin) * 8;

        if ($bits < 0 || $bits > $length) {
            return false;
        }

        if ($bits === 0) {
            return false; // /0 would allow everything; explicit ranges only.
        }

        $mask = str_repeat('1', $bits) . str_repeat('0', $length - $bits);
        $maskBin = implode('', array_map(
            static fn (string $byte): string => chr((int) bindec($byte)),
            str_split($mask, 8),
        ));

        return ($ipBin & $maskBin) === ($networkBin & $maskBin);
    }

    /**
     * Uniform denial: generic 403 JSON for JSON clients, standard 403 HTML
     * otherwise — in both cases a static message with zero configuration or
     * record detail.
     */
    private function deny(string $reason): never
    {
        abort(403, $reason);
    }
}
