<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use Hashox\AuditTrail\Data\AuditUser;
use Hashox\AuditTrail\Support\RequestSource;

/**
 * Immutable actor + request-context snapshot produced by
 * {@see ResolveAuditContext} (context keys).
 *
 * Scalars only (the queue decision): safe to serialize into a queue payload and to
 * spread straight into the columns — no Request, Model, or closure ever
 * survives resolution. The capture path feeds {@see toContextArray()} into
 * `AuditManager::log(..., $context)`; caller-supplied keys win so a manual
 * `logCustom()` context can still override anything detected here.
 *
 * @internal Implementation detail (src/Actions/*); the public
 * seams remain the `context` array keys of AuditManager::log().
 */
final readonly class AuditContext
{
    /**
     * @param  array<string, mixed>  $metadata  actor labels + console/queue/system extras
     */
    public function __construct(
        public string $source,
        public ?AuditUser $actor = null,
        public ?string $guard = null,
        public ?string $ip = null,
        public ?string $userAgent = null,
        public ?string $url = null,
        public ?string $method = null,
        public ?string $requestId = null,
        public ?string $command = null,
        public ?string $job = null,
        public ?string $systemUser = null,
        public array $metadata = [],
    ) {}

    /**
     * Column-ready context (keys: ip, user_agent, url, method,
     * source, guard, request_id, metadata). Null values are omitted — an
     * absent key means "nothing was captured", which storage maps to a null
     * column; `tenant_id` is deliberately not produced here (tenant).
     *
     * @return array<string, mixed>
     */
    public function toContextArray(): array
    {
        $context = [
            'source' => $this->source,
            // Console/queue/system process details ride the metadata JSON
            // overflow slot (no dedicated columns by design).
            'metadata' => [...$this->processMetadata(), ...$this->metadata],
        ];

        foreach ([
            'guard' => $this->guard,
            'ip' => $this->ip,
            'user_agent' => $this->userAgent,
            'url' => $this->url,
            'method' => $this->method,
            'request_id' => $this->requestId,
        ] as $key => $value) {
            if ($value !== null) {
                $context[$key] = $value;
            }
        }

        // Actor identity travels as its own keys so the manager maps them
        // onto user_id / user_type / user_name / user_email.
        if ($this->actor !== null) {
            $context['user'] = [
                'id' => $this->actor->id,
                'type' => $this->actor->type,
                'name' => $this->actor->name,
                'email' => $this->actor->email,
            ];
        }

        return $context;
    }

    /**
     * Sentinel for {@see self::with()} — distinguishes "keep current value"
     * from an explicit null ("clear this value"), which the disabled-toggle
     * gate in {@see ResolveAuditContext::handle()} relies on.
     */
    public const KEEP = "\0keep";

    /**
     * Immutable selective copy (used by the toggle gate in
     * {@see ResolveAuditContext::handle()} — a disabled knob must also drop a
     * caller override, never silently keep it). Omitted arguments keep their
     * current value; passing null clears that one.
     */
    public function with(
        ?string $guard = self::KEEP,
        ?string $ip = self::KEEP,
        ?string $userAgent = self::KEEP,
        ?string $url = self::KEEP,
        ?string $method = self::KEEP,
        ?string $requestId = self::KEEP,
    ): self {
        $keep = static fn (string|null $value, ?string $current): ?string
            => $value === self::KEEP ? $current : $value;

        return new self(
            source: $this->source,
            actor: $this->actor,
            guard: $keep($guard, $this->guard),
            ip: $keep($ip, $this->ip),
            userAgent: $keep($userAgent, $this->userAgent),
            url: $keep($url, $this->url),
            method: $keep($method, $this->method),
            requestId: $keep($requestId, $this->requestId),
            command: $this->command,
            job: $this->job,
            systemUser: $this->systemUser,
            metadata: $this->metadata,
        );
    }

    /**
     * Copy with the actor identity cleared (gate): user_id/user_type and
     * the guard attribution all disappear together.
     */
    public function withoutActor(): self
    {
        return new self(
            source: $this->source,
            actor: null,
            guard: null,
            ip: $this->ip,
            userAgent: $this->userAgent,
            url: $this->url,
            method: $this->method,
            requestId: $this->requestId,
            command: $this->command,
            job: $this->job,
            systemUser: $this->systemUser,
            metadata: $this->metadata,
        );
    }

    /**
     * Context-array shape used by {@see self::toContextArray()} for the
     * console/queue/system process details (overflow slots — the table
     * has no dedicated columns; the public-API decision's additive rule prefers
     * metadata over schema changes).
     *
     * @return array<string, string>
     */
    public function processMetadata(): array
    {
        $metadata = [];

        if ($this->command !== null) {
            $metadata[RequestSource::SOURCE_CONSOLE . '_command'] = $this->command;
        }

        if ($this->job !== null) {
            $metadata[RequestSource::SOURCE_QUEUE . '_job'] = $this->job;
        }

        if ($this->systemUser !== null) {
            $metadata['system_user'] = $this->systemUser;
        }

        return $metadata;
    }
}
