<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Observers;

use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Support\AuditableRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * The single model-event observer the package attaches for audited models
 * (the public-API decision "single write entry point for trait,
 * observer, jobs, custom logging and console").
 *
 * Responsibilities are deliberately the *event timing* knowledge only:
 * which raw attribute set is available at each moment, the registration-level
 * gates owned by the registry (enabled, per-instance disable,
 * effective events) and the empty-change-set skip. Field
 * inclusion/exclusion, masking, snapshot mode
 * (store_full_snapshot) and request/console context stay with
 * the capture, which consume
 * {@see \Hashox\AuditTrail\Contracts\AuditManager::log()} from here.
 *
 * Listeners are attached as `AuditObserver@event` strings, so Laravel resolves
 * this class from the container on each event (constructor injection works
 * and a host app can swap the binding).
 *
 * @internal Implementation detail per the public-API decision (src/Observers/*):
 * replaceable in any release; consumers register models through the
 * Auditable trait or the audit-trail.models config map.
 */
final class AuditObserver
{
    public function __construct(
        private readonly AuditManager $manager,
        private readonly AuditableRegistry $registry,
    ) {}

    public function created(Model $model): void
    {
        // Raw (uncast) attribute values; the manager owns sanitization.
        $this->record('created', $model, [], $model->getAttributes());
    }

    public function updated(Model $model): void
    {
        $changes = $model->getChanges();

        // An unchanged save fires nothing at all in Eloquent, and a
        // save that produced no attribute changes records no update entry.
        if ($changes === []) {
            return;
        }

        // `updated` fires before syncOriginal(), so the pre-change values are
        // still readable from the original snapshot.
        $old = array_intersect_key($model->getRawOriginal(), $changes);

        $this->record('updated', $model, $old, $changes);
    }

    public function deleted(Model $model): void
    {
        $this->record('deleted', $model, $model->getAttributes(), []);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function record(string $event, Model $model, array $old, array $new): void
    {
        if (! $this->registry->shouldRecord($model, $event)) {
            return;
        }

        // Context (ip/url/method/guard/source/request id/tenant) is
        // resolved by the capture; the write seam is already frozen.
        $this->manager->log($event, $model, $old, $new, []);
    }
}
