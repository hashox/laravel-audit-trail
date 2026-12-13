<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Source detection and request/console/queue metadata extraction for audit
 * context (`src/Support/*` — Internal).
 *
 * Two hard rules shape every accessor:
 * - **Never fabricate HTTP data outside a real request** (goal/): URL,
 * method, IP and user agent are only produced from a request the
 * framework actually handled (see {@see hasLiveRequest()}); the blank
 * console stub bound by `Bootstrap\SetRequestForConsole` is explicitly not
 * treated as a request.
 * - **Never persist credentials in URLs** (a known risk): query values
 * whose name matches the non-removable floor or the configured
 * `user.url_redact_query_keys` list are replaced by a fixed placeholder
 * before the URL leaves this class. Redaction is fail-safe: if a URL cannot
 * be parsed it is dropped entirely rather than stored raw.
 *
 * All reads are plain container/config/array accesses with no side effects —
 * nothing here dispatches events, touches the session, or resolves guards.
 *
 * @internal Implementation detail; replaceable in any release per the public-API decision.
 */
final class RequestSource
{
    public const SOURCE_HTTP = 'http';

    public const SOURCE_CONSOLE = 'console';

    public const SOURCE_QUEUE = 'queue';

    public const SOURCE_SYSTEM = 'system';

    /**
     * Value replacement inside stored URLs (shape kept, secret dropped — same
     * philosophy as the sanitizer's nested placeholder).
     */
    public const REDACTED = '***';

    /**
     * Bounded decision: token/session/OAuth credential query names
     * that are always redacted **in addition** to the floor
     * (SensitiveFieldPolicy::DEFAULT_EXCLUDED) — non-removable, config may
     * only extend via `user.url_redact_query_keys`. Matched with the policy's
     * exact-case-insensitive + whole-name glob semantics.
     *
     * @var list<string>
     */
    public const URL_REDACT_FLOOR = [
        'token',
        'code',
        'state',
        'signature',
        'password',
        '*_token',
        '*_secret',
    ];

    /**
     * column lengths the truncated values must never exceed.
     */
    private const MAX_IP = 45;

    private const MAX_METHOD = 10;

    private const MAX_URL = 199; // 255 minus the appended ellipsis headroom

    private const MAX_USER_AGENT = 2000;

    private const MAX_REQUEST_ID = 255;

    private const MAX_COMMAND = 255;

    private const MAX_SOURCE = 25;

    /**
     * Effective source label for the current process.
     * Precedence: an explicit override (capture-time caller) wins; then a
     * real in-flight request; then a queue-worker context; then console;
     * otherwise the run is attributed to `system`.
     *
     * Queue detection is property/binding-based (JobProcessing sets the
     * `queue.job` container binding for the whole job scope) — registering a
     * listener here would belong to the queue, not.
     */
    public static function detect(?string $override = null): string
    {
        $source = match (true) {
            $override !== null && $override !== '' => $override,
            self::hasLiveRequest() => self::SOURCE_HTTP,
            self::queueJobClass() !== null => self::SOURCE_QUEUE,
            // Bounded decision: `console` requires argv evidence —
            // the process demonstrably entered through a CLI entry point.
            // Without it (embedded runs, SAPIs without argv) attribution falls
            // to `system` rather than guessing a console context.
            app()->runningInConsole() && isset($_SERVER['argv']) => self::SOURCE_CONSOLE,
            default => self::SOURCE_SYSTEM,
        };

        // Unknown labels are tolerated (custom sources) but normalized to a
        // conservative slug; the column is a plain string.
        return Str::substr(mb_strtolower($source), 0, self::MAX_SOURCE);
    }

    /**
     * Whether a *real* HTTP request is in flight.
     *
     * Process-level signal, not container-level: the web SAPI (fpm, apache,
     * php -S) only populates `$_SERVER['REQUEST_METHOD']` while actually
     * serving a request, and Laravel binds that exchange's request instance
     * into the container (`Foundation\Http\Kernel::sendRequestThroughRouter`
     * → `instance()`). CLI processes — artisan runs, queue workers, PHPUnit
     * boots — never have it; their container holds only the blank console
     * stub from `Bootstrap\SetRequestForConsole` (whose *bag* copy of
     * REQUEST_METHOD must not be mistaken for a live exchange). Bag-level
     * keys alone therefore cannot discriminate, and this rule deliberately
     * does not try: host code that *synthesizes* a request for CLI
     * operations passes context explicitly through `handle()` overrides
     * (no HTTP data fabricated outside a real request).
     *
     * Known bounded limit: long-running SAPI-CLI HTTP runtimes that rebuild
     * the request without touching `$_SERVER` (e.g. Octane) read as
     * non-live here; per-request `$_SERVER` hydration is the Octane
     * follow-up noted in the handoff.
     */
    public static function hasLiveRequest(): bool
    {
        try {
            $method = $_SERVER['REQUEST_METHOD'] ?? null;

            if (! is_string($method) || $method === '') {
                return false;
            }

            return app()->bound('request') && app('request') instanceof Request;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Current request for metadata reads, or null outside real requests.
     */
    public static function request(): ?Request
    {
        if (! self::hasLiveRequest()) {
            return null;
        }

        /** @var Request $request */
        $request = app('request');

        return $request;
    }

    /**
     * Client IP — IPv4 and IPv6 (`ip_address` is 45 chars).
     * Trust configuration (proxy headers) is owned by the host app's
     * TrustProxies setup; `ip()` already honors it.
     */
    public static function ip(?Request $request = null): ?string
    {
        $request ??= self::request();

        $ip = $request?->ip();

        return $ip !== null && $ip !== '' ? Str::substr($ip, 0, self::MAX_IP) : null;
    }

    /**
     * Browser/device user agent string (`user_agent` text).
     */
    public static function userAgent(?Request $request = null): ?string
    {
        $request ??= self::request();

        $agent = $request?->userAgent();

        return $agent !== null && $agent !== '' ? Str::substr($agent, 0, self::MAX_USER_AGENT) : null;
    }

    /**
     * Full request URL with secrets stripped from the query string. Never re-encodes untouched parts: the original
     * `getRequestUri()` string is kept so the stored URL matches what the
     * client sent (minus redacted values).
     */
    public static function url(?Request $request = null, ?array $redactPatterns = null): ?string
    {
        $request ??= self::request();

        if ($request === null) {
            return null;
        }

        $uri = $request->getRequestUri();

        if ($uri === '' || ! str_starts_with($uri, '/')) {
            return null;
        }

        if (! str_contains($uri, '?')) {
            return self::clampUrl(rtrim($request->getSchemeAndHttpHost(), '/') . $uri);
        }

        $patterns = self::redactionPatterns($redactPatterns);
        $path = Str::before($uri, '?');
        $out = [];

        foreach (explode('&', Str::after($uri, '?')) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, null);

            $decoded = rawurldecode((string) $name);

            if ($value !== null && self::matchesAny($decoded, $patterns)) {
                $value = self::REDACTED;
            }

            $out[] = $value === null ? $pair : $name . '=' . $value;
        }

        return self::clampUrl(rtrim($request->getSchemeAndHttpHost(), '/') . $path . '?' . implode('&', $out));
    }

    /**
     * HTTP method, uppercased (`method`, 10 chars).
     */
    public static function method(?Request $request = null): ?string
    {
        $request ??= self::request();

        $method = $request?->getMethod();

        return $method !== null && $method !== ''
            ? Str::substr(mb_strtoupper($method), 0, self::MAX_METHOD)
            : null;
    }

    /**
     * Request/trace ID: read from the configured header names, then
     * from a `request.id` attribute a host middleware may set. Never
     * generated — inventing an ID that no external log system knows about
     * would be fabrication (a bounded decision).
     *
     * @param  list<string>  $headerNames
     */
    public static function requestId(array $headerNames, ?Request $request = null): ?string
    {
        $request ??= self::request();

        if ($request === null) {
            return null;
        }

        foreach ($headerNames as $header) {
            $value = $request->header($header);

            if ($value !== null && $value !== '') {
                return Str::substr($value, 0, self::MAX_REQUEST_ID);
            }
        }

        $attribute = $request->attributes->get('request.id');

        return is_scalar($attribute) && (string) $attribute !== ''
            ? Str::substr((string) $attribute, 0, self::MAX_REQUEST_ID)
            : null;
    }

    /**
     * Command name for console events. Derived from `$_SERVER['argv']`
     * — the first token after the entry script that is not a runtime name
     * (`artisan`, `think`) and not an option/argument value. No console
     * events are registered by this package and nothing is invented: null
     * whenever the command cannot be determined (unit runs, empty argv).
     */
    public static function consoleCommandName(): ?string
    {
        $argv = $_SERVER['argv'] ?? null;

        if (! is_array($argv)) {
            return null;
        }

        foreach ($argv as $index => $token) {
            // Index 0 is the script itself (php / binary path).
            if ($index === 0 || ! is_string($token) || $token === '') {
                continue;
            }

            if (in_array(mb_strtolower($token), self::KNOWN_NON_COMMAND_TOKENS, true)) {
                continue;
            }

            // Options or value arguments before any command name → unknown.
            if (str_starts_with($token, '-') || str_contains($token, '/') || str_contains($token, '\\')) {
                return null;
            }

            // Slugs only (letters, digits, `:`, `-`, `_`, `.`) — a token with
            // spaces or payloads is an argument, not the audited command.
            if (preg_match('/^[A-Za-z][A-Za-z0-9:_.\x2d]*$/', $token) === 1) {
                return Str::substr($token, 0, self::MAX_COMMAND);
            }

            return null;
        }

        return null;
    }

    /**
     * Job class for queue events ("job class, optional"). Reads the
     * `queue.job` binding Laravel's QueueWorker sets during JobProcessing
     * (its `name` is the job FQCN), with an Octane-aware fallback. Never
     * serializes the job instance — the class name string only.
     */
    public static function queueJobClass(): ?string
    {
        try {
            if (app()->bound('queue.job')) {
                $job = app('queue.job');

                if (is_object($job)) {
                    $name = $job->name ?? (property_exists($job, 'displayName') ? $job->displayName() : null);

                    if (is_string($name) && $name !== '') {
                        return Str::substr($name, 0, self::MAX_COMMAND);
                    }
                }
            }

            if (class_exists(\Laravel\Octane\CurrentJob::class)) {
                $job = \Laravel\Octane\CurrentJob::instance()?->job();

                if ($job !== null) {
                    return Str::substr($job::class, 0, self::MAX_COMMAND);
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * OS user running a console/system process ("system user,
     * optional"). Null when the function is disabled or unavailable — never
     * a placeholder guess.
     */
    public static function systemUser(): ?string
    {
        static $cached = false;
        static $user = null;

        if (! $cached) {
            $user = function_exists('get_current_user') ? @get_current_user() : false;
            $user = is_string($user) && $user !== '' ? Str::substr($user, 0, self::MAX_COMMAND) : null;
            $cached = true;
        }

        return $user;
    }

    /**
     * Merged, non-removable URL-redaction patterns: floor +
     * token/session floor + the configured extension list.
     *
     * @return list<string>
     */
    public static function redactionPatterns(?array $configured = null): array
    {
        $configured ??= array_values(array_map(
            'strval',
            (array) config('audit-trail.user.url_redact_query_keys', []),
        ));

        $patterns = array_merge(
            SensitiveFieldPolicy::DEFAULT_EXCLUDED,
            self::URL_REDACT_FLOOR,
            $configured,
        );

        return array_values(array_unique($patterns));
    }

    /**
     * Whole-name match with the policy's semantics (exact case-insensitive,
     * `*`/`?` glob); implemented locally so this class does not need a
     * per-model policy instance.
     *
     * @param  list<string>  $patterns
     */
    private static function matchesAny(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (! str_contains($pattern, '*') && ! str_contains($pattern, '?')) {
                if (strcasecmp($name, $pattern) === 0) {
                    return true;
                }

                continue;
            }

            $regex = '/^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '/')) . '$/i';

            if (preg_match($regex, $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fail-safe size guard for the `url` string column.
     */
    private static function clampUrl(string $url): ?string
    {
        if ($url === '' || str_contains($url, "\n") || str_contains($url, "\r")) {
            // Header-injection / log-forge shape: never store it.
            return null;
        }

        return Str::length($url) > self::MAX_URL
            ? Str::substr($url, 0, self::MAX_URL) . '…'
            : $url;
    }

    /**
     * argv tokens that name the runtime, not the audited command.
     *
     * @var list<string>
     */
    private const KNOWN_NON_COMMAND_TOKENS = ['artisan', 'think', 'php', 'swoole', 'octane'];
}
