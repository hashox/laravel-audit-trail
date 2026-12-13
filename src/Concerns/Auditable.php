<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Concerns;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditableRegistry;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Adds auditing to a model.
 *
 * The trait only declares that a model is auditable. Actual registration is
 * handed to the package registry, which attaches the package observer once per
 * model event. Because of that, a model can also be listed in `audit-trail.models`
 * without creating duplicate listeners or duplicate audit entries (the trait wins,
 * and a dedupe guard prevents the overlap).
 *
 * The public methods are the ones below, plus isAuditingEnabled(). The
 * $auditingEnabled property is an internal detail.
 */
trait Auditable
{
    /**
     * Per-instance switch behind disableAuditing() and enableAuditing().
     */
    protected bool $auditingEnabled = true;

    /**
     * Eloquent model-initializer hook (Model::initializeTraits) that registers
     * this class for auditing.
     *
     * Laravel runs initializers once per instance, so the registry's per-class,
     * per-event dedupe guard is what keeps this cheap and stops double
     * registration. Without it we could attach duplicate package or host listeners.
     *
     * @internal Boot hook, not part of the consumer-facing surface.
     */
    public function initializeAuditable(): void
    {
        AuditableRegistry::resolve()->register(static::class, [
            'events' => $this->auditableEvents(),
        ]);
    }

    /**
     * The audit entries recorded for this model, through the auditable_type and
     * auditable_id morph relation.
     *
     * @return MorphMany<Audit, static>
     */
    public function audits(): MorphMany
    {
        return $this->morphMany(Audit::class, 'auditable');
    }

    /**
     * Stop auditing this instance (changes still pending in the request are
     * ignored); returns the model for chaining.
     */
    public function disableAuditing(): static
    {
        $this->auditingEnabled = false;

        return $this;
    }

    /**
     * Re-enable auditing for this instance after disableAuditing().
     */
    public function enableAuditing(): static
    {
        $this->auditingEnabled = true;

        return $this;
    }

    /**
     * Effective per-instance auditing state, honored by the package observer.
     */
    public function isAuditingEnabled(): bool
    {
        return $this->auditingEnabled;
    }

    /**
     * The events audited for this model. An empty list (the default) inherits the
     * configured events (audit-trail.events, or models.<class>.events); a
     * non-empty list wins over configuration.
     *
     * @return list<string>
     */
    public function auditableEvents(): array
    {
        return [];
    }

    /**
     * Fields never audited for this model. The registry merges this with the global
     * audit-trail.exclude_fields list and the per-model config except list; empty
     * means "nothing extra".
     *
     * @return list<string>
     */
    public function auditableExcept(): array
    {
        return [];
    }

    /**
     * Fields audited for this model when non-empty. The registry merges this with
     * the global audit-trail.include_fields list and the per-model config only
     * option. A non-empty set narrows the fields that get audited, but it never
     * re-admits an excluded field or a name on the sensitive floor: exclusion
     * always wins. Empty means "inherit".
     *
     * @return list<string>
     */
    public function auditableOnly(): array
    {
        return [];
    }
}
