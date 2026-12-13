<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Contracts\UserResolver;
use Hashox\AuditTrail\Data\AuditUser;
use Hashox\AuditTrail\Resolvers\GuardUserResolver;
use Hashox\AuditTrail\Support\AuditConfig;
use Hashox\AuditTrail\Support\RequestSource;
use Throwable;

/**
 * Single read-side seam that resolves actor + request/console/queue/system
 * context for one audit event, including the context keys and the queue
 * decision's snapshot rules.
 *
 * The capture paths call {@see handle()} (or consume its
 * {@see AuditContext::toContextArray()} directly) instead of touching
 * `request()`, `Auth`, or config themselves, so:
 * - config toggles are honored in exactly one place;
 * - nothing HTTP is fabricated outside a real in-flight request — the
 * framework's blank console stub does not count as a request;
 * - URLs pass through the query-value redaction floor before leaving the
 * context (known risk "request URLs contain credentials or tokens");
 * - guest/system actors get explicit config labels in `metadata.actor_label`
 * and never an invented user record.
 *
 * Config is re-read per call (runtime-flip semantics, the same rule the
 * registration gate follows); the injected resolver exists for tests
 * and for consumers who bound their own `UserResolver` in the container —
 * `audit-trail.user.resolver` precedence itself is owned by the service
 * provider binding.
 *
 * @internal Implementation detail (src/Actions/*); the capture
 * behavior it implements is the public context-key contract.
 */
final class ResolveAuditContext
{
    public function __construct(
        private readonly ?UserResolver $resolver = null,
    ) {}

    /**
     * Resolve the snapshot for the current process state.
     *
     * @param  array<string, mixed>  $overrides  caller-supplied context wins
     * (explicit log()/logCustom() context keys, capture-side seam)
     */
    public function handle(array $overrides = []): AuditContext
    {
        $config = AuditConfig::fromRuntime();

        $source = RequestSource::detect(
            isset($overrides['source']) && is_string($overrides['source']) && $overrides['source'] !== ''
                ? $overrides['source']
                : null,
        );

        $actor = $config->userEnabled ? $this->resolveActor($config) : null;
        $metadata = [];

        // Explicit labels for non-user actors — attached as
        // metadata only, user_id/user_type stay null (never fabricated).
        // Skipped entirely when user tracking is disabled (no identity
        // of any kind, not even a label).
        if ($config->userEnabled && $actor === null) {
            $label = $config->actorLabels[$source] ?? null;

            if (is_string($label) && $label !== '') {
                $metadata['actor_label'] = $label;
            }
        }

        $request = RequestSource::request();
        $isHttp = $source === RequestSource::SOURCE_HTTP;

        $guard = $this->firstStringOverride($overrides, ['guard']) ?? $actor?->guard;
        $ip = $this->firstStringOverride($overrides, ['ip', 'ip_address'])
            ?? ($config->storeIp && $request !== null ? RequestSource::ip($request) : null);
        $userAgent = $this->firstStringOverride($overrides, ['user_agent'])
            ?? ($config->storeUserAgent && $request !== null ? RequestSource::userAgent($request) : null);
        $url = $this->firstStringOverride($overrides, ['url'])
            ?? ($config->storeUrl && $isHttp ? RequestSource::url($request, $config->urlRedactQueryKeys) : null);
        $method = $this->firstStringOverride($overrides, ['method'])
            ?? ($config->storeMethod && $isHttp ? RequestSource::method($request) : null);
        $requestId = $this->firstStringOverride($overrides, ['request_id'])
            ?? ($config->storeRequestId && $request !== null ? RequestSource::requestId($config->requestIdHeaders, $request) : null);

        // Console events: command name when determinable; nothing is
        // invented for processes where argv is unavailable.
        $command = $this->firstStringOverride($overrides, ['command', 'console_command'])
            ?? ($source === RequestSource::SOURCE_CONSOLE && $config->storeConsoleCommand ? RequestSource::consoleCommandName() : null);

        // Queue events: job class from the worker's own scope binding.
        $job = $this->firstStringOverride($overrides, ['job', 'queue_job'])
            ?? ($source === RequestSource::SOURCE_QUEUE && $config->storeQueueJob ? RequestSource::queueJobClass() : null);

        // "system user, optional" / "system actor, optional".
        $systemUser = $this->firstStringOverride($overrides, ['system_user'])
            ?? (in_array($source, [RequestSource::SOURCE_CONSOLE, RequestSource::SOURCE_QUEUE, RequestSource::SOURCE_SYSTEM], true)
                && $config->storeSystemUser ? RequestSource::systemUser() : null);

        $overrideMetadata = $overrides['metadata'] ?? null;

        if (is_array($overrideMetadata)) {
            $metadata = [...$metadata, ...$overrideMetadata];
        }

        $context = new AuditContext(
            source: $source,
            actor: $actor,
            guard: $guard,
            ip: $ip,
            userAgent: $userAgent,
            url: $url,
            method: $method,
            requestId: $requestId,
            command: $command,
            job: $job,
            systemUser: $systemUser,
            metadata: $metadata,
        );

        // A disabled toggle is authoritative even against caller
        // overrides — the same gate the capture path applies to a
        // hand-passed log() context (AuditConfig::disabledContextKeys()).
        foreach ($config->disabledContextKeys() as $key) {
            $context = match ($key) {
                'ip' => $context->with(ip: null),
                'user_agent' => $context->with(userAgent: null),
                'url' => $context->with(url: null),
                'method' => $context->with(method: null),
                'request_id' => $context->with(requestId: null),
                'user' => $context->withoutActor(),
                'guard' => $context->with(guard: null),
                default => $context,
            };
        }

        return $context;
    }

    /**
     * Actor via the container-bound resolver — custom `user.resolver` class
     * when configured (provider binding, precedence), guard traversal
     * otherwise. A broken custom resolver must never take down the audited
     * operation: it degrades to "no actor" (the queue decision's fail-open reporting is
     * the capture path's job, not this one's).
     */
    private function resolveActor(AuditConfig $config): ?AuditUser
    {
        try {
            return ($this->resolver ?? new GuardUserResolver($config))->resolve();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * First non-empty string among the given override keys.
     *
     * @param  list<string>  $keys
     */
    private function firstStringOverride(array $overrides, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $overrides[$key] ?? null;

            if (is_scalar($value) && is_string($value) && $value !== '') {
                return $value;
            }

            if (is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }
}
