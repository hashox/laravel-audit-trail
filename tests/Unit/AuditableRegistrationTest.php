<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Unit;

use Hashox\AuditTrail\AuditTrailServiceProvider;
use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Contracts\AuditManager;
use Hashox\AuditTrail\Contracts\AuditStorage;
use Hashox\AuditTrail\Contracts\UserResolver;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Observers\AuditObserver;
use Hashox\AuditTrail\Support\AuditableRegistry;
use Hashox\AuditTrail\Tests\Fixtures\Models\Article;
use Hashox\AuditTrail\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Events\Dispatcher;
use InvalidArgumentException;
use LogicException;

/**
 * Tests per-model audit registration (the trait, the config entry and both
 * registration methods) and the dedupe guard that keeps the two
 * paths from registering — or logging — twice, the first two requirements of
 * the public-API decision.
 *
 * Capture is NOT part of this feature: AuditManagerImpl::log() still fails
 * fast (the scaffold seam), so every assertion here runs against a
 * recording fake bound in place of the public contract. That proves which
 * model events reach the write seam, in what order and with which raw value
 * sets — the real `audit_logs` inspection becomes runnable in the capture
 * feature without changing a single expectation here.
 */
final class AuditableRegistrationTest extends TestCase
{
    private RecordingAuditManager $recorder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->recorder = new RecordingAuditManager();

        // Bound after provider registration so the observer (resolved from the
        // container per event) receives the fake through the public contract.
        $this->app->instance(AuditManager::class, $this->recorder);
    }

    // ------------------------------------------------------------------
    // Trait-based and config-based registration both enable auditing
    // ------------------------------------------------------------------

    public function test_trait_registration_enables_auditing(): void
    {
        $model = TraitAuditedArticle::query()->create(['title' => 'First', 'body' => 'Body']);

        self::assertTrue(
            $this->registry()->isRegistered(TraitAuditedArticle::class),
            'Adding the Auditable trait must register the model.',
        );

        $model->update(['title' => 'Second']);
        $model->delete();

        self::assertSame(
            ['created', 'updated', 'deleted'],
            $this->recorder->events(),
            'The MVP  event set must reach the write seam once each.',
        );

        $created = $this->recorder->entries[0];
        self::assertSame($model, $created['subject']);
        self::assertSame([], $created['old']);
        self::assertSame('First', $created['new']['title']);

        $updated = $this->recorder->entries[1];
        self::assertSame('Second', $updated['new']['title']);
        self::assertSame('First', $updated['old']['title']);

        $deleted = $this->recorder->entries[2];
        self::assertSame('Second', $deleted['old']['title']);
        self::assertSame([], $deleted['new']);
    }

    public function test_config_registration_enables_auditing_without_the_trait(): void
    {
        $this->bootPackageWithConfig(['models' => [ConfigRegisteredArticle::class => []]]);

        self::assertTrue(
            $this->registry()->isRegistered(ConfigRegisteredArticle::class, 'created'),
            'A model named only in audit-trail.models must be audited.',
        );

        $model = ConfigRegisteredArticle::query()->create(['title' => 'Configured']);

        self::assertSame(['created'], $this->recorder->events());
        self::assertSame($model, $this->recorder->entries[0]['subject']);
    }

    public function test_config_registration_accepts_the_plain_list_shape(): void
    {
        // types `models` as a plain array of models; documents
        // the keyed map. Both shapes register.
        $this->bootPackageWithConfig(['models' => [ConfigRegisteredArticle::class]]);

        ConfigRegisteredArticle::query()->create(['title' => 'Configured']);

        self::assertSame(['created'], $this->recorder->events());
    }

    // ------------------------------------------------------------------
    // Using both methods never duplicates listeners or log entries
    // ------------------------------------------------------------------

    public function test_trait_and_config_registration_do_not_duplicate_listeners_or_entries(): void
    {
        $class = TraitAndConfigAuditedArticle::class;

        // Config path first, then two instantiations of the trait model, then
        // the config path again — the order must not matter.
        $this->bootPackageWithConfig(['models' => [$class => []]]);

        $model = $class::query()->create(['title' => 'Once']);
        new $class();
        $this->bootPackageWithConfig(['models' => [$class => []]]);

        foreach (['created', 'updated', 'deleted'] as $event) {
            self::assertSame(
                1,
                $this->observerListenerCount($class, $event),
                "Observer must be attached exactly once for [{$event}] (dedupe guard).",
            );
        }

        $model->update(['title' => 'Twice']);
        $model->delete();

        self::assertSame(
            ['created', 'updated', 'deleted'],
            $this->recorder->events(),
            'Combined registration must not log an entry twice.',
        );
    }

    public function test_repeated_instantiation_does_not_grow_the_listener_set(): void
    {
        // Laravel re-runs trait initializers on every instantiation.
        for ($i = 0; $i < 5; $i++) {
            new TraitAuditedArticle();
        }

        self::assertSame(1, $this->observerListenerCount(TraitAuditedArticle::class, 'created'));

        TraitAuditedArticle::query()->create(['title' => 'Once']);

        self::assertSame(['created'], $this->recorder->events());
    }

    public function test_a_host_registered_package_observer_is_not_attached_again(): void
    {
        $class = ConfigRegisteredArticle::class;

        // RISK: global registration duplicating package or host listeners — a
        // consumer may already have attached the observer in their own provider.
        $this->app['events']->listen("eloquent.created: {$class}", AuditObserver::class . '@created');

        $this->bootPackageWithConfig(['models' => [$class => []]]);

        self::assertSame(1, $this->observerListenerCount($class, 'created'));

        $class::query()->create(['title' => 'Once']);

        self::assertSame(['created'], $this->recorder->events());
    }

    public function test_dedupe_state_follows_the_dispatcher_instance(): void
    {
        // Long-running/sandboxed runtimes create more than one application per
        // process: state keyed by process would make the second application
        // believe it was already registered and silently never audit.
        $class = TraitAuditedArticle::class;
        $original = Model::getEventDispatcher();

        try {
            Model::setEventDispatcher($fresh = new Dispatcher($this->app));
            $registry = $this->registry();

            self::assertFalse($registry->isRegistered($class, 'created'));

            $registry->register($class);
            $registry->register($class);

            self::assertSame(
                1,
                count($fresh->getRawListeners()["eloquent.created: {$class}"] ?? []),
                'A new dispatcher must get exactly one attachment, not none and not two.',
            );
        } finally {
            Model::setEventDispatcher($original);
        }
    }

    // ------------------------------------------------------------------
    // Non-audited models stay untouched
    // ------------------------------------------------------------------

    public function test_non_audited_model_produces_no_audit_records(): void
    {
        $article = $this->makeArticle();
        $article->update(['title' => 'Changed']);
        $article->delete();

        self::assertFalse($this->registry()->isRegistered(Article::class));
        self::assertSame([], $this->recorder->entries, 'A model without trait or config entry must not be audited.');
    }

    // ------------------------------------------------------------------
    // An unchanged save produces no updated audit record
    // ------------------------------------------------------------------

    public function test_unchanged_save_does_not_record_an_update(): void
    {
        $model = TraitAuditedArticle::query()->create(['title' => 'Stable']);
        $this->recorder->entries = [];

        $model->save();
        $model->refresh()->save();

        self::assertSame([], $this->recorder->events(), 'Saving without attribute changes must record nothing.');
    }

    public function test_observer_skips_an_update_event_with_an_empty_change_set(): void
    {
        $model = TraitAuditedArticle::query()->create(['title' => 'Stable']);
        $this->recorder->entries = [];

        // Direct observer call: a retrieved model has no changes at all, so the
        // empty-change-set guard holds even if something else fires `updated`.
        (new AuditObserver($this->recorder, $this->registry()))->updated(TraitAuditedArticle::find($model->getKey()));

        self::assertSame([], $this->recorder->events());
    }

    // ------------------------------------------------------------------
    // Disabling the package prevents registration and capture
    // ------------------------------------------------------------------

    public function test_disabled_package_prevents_listener_registration_and_capture(): void
    {
        $this->bootPackageWithConfig(['enabled' => false, 'models' => [ConfigRegisteredArticle::class => []]]);

        self::assertFalse($this->registry()->isRegistered(ConfigRegisteredArticle::class));

        // The trait path goes through the same gate on model boot.
        ConfigRegisteredArticle::query()->create(['title' => 'Quiet']);
        TraitAuditedArticle::query()->create(['title' => 'Quiet']);

        self::assertFalse($this->registry()->isRegistered(TraitAuditedArticle::class));
        self::assertSame([], $this->recorder->entries);
    }

    public function test_package_disabled_after_registration_stops_capture(): void
    {
        $this->bootPackageWithConfig(['models' => [ConfigRegisteredArticle::class => []]]);

        config(['audit-trail.enabled' => false]);

        ConfigRegisteredArticle::query()->create(['title' => 'Quiet']);

        self::assertSame([], $this->recorder->entries, 'The observer re-checks audit-trail.enabled per event.');
    }

    public function test_disable_auditing_on_one_instance_skips_capture_only_for_that_instance(): void
    {
        $model = TraitAuditedArticle::query()->create(['title' => 'First']);
        $other = TraitAuditedArticle::query()->create(['title' => 'Other']);

        self::assertSame(['created', 'created'], $this->recorder->events());
        $this->recorder->entries = [];

        $model->disableAuditing()->update(['title' => 'Silent']);
        self::assertFalse($model->isAuditingEnabled());
        self::assertSame([], $this->recorder->events());

        $other->update(['title' => 'Audited']);
        self::assertSame(['updated'], $this->recorder->events(), 'Other instances must stay audited.');

        $this->recorder->entries = [];
        $model->enableAuditing()->update(['title' => 'Heard again']);
        self::assertSame(['updated'], $this->recorder->events());
    }

    // ------------------------------------------------------------------
    // Event/field resolution owned by registration (the public-API decision)
    // ------------------------------------------------------------------

    public function test_trait_event_override_wins_over_configuration(): void
    {
        $class = ScopedAuditedArticle::class;

        $this->bootPackageWithConfig(['models' => [$class => ['events' => ['created', 'updated', 'deleted']]]]);

        $model = $class::query()->create(['title' => 'First']);
        $model->update(['title' => 'Second']);
        $model->delete();

        self::assertSame(['created'], $this->registry()->eventsFor($model));
        self::assertSame(
            ['created'],
            $this->recorder->events(),
            'The trait override wins over the configured event list (the public-API decision item 2).',
        );
    }

    public function test_per_model_config_event_list_restricts_capture(): void
    {
        $class = ConfigRegisteredArticle::class;

        $this->bootPackageWithConfig(['models' => [$class => ['events' => ['updated']]]]);

        $model = $class::query()->create(['title' => 'First']);
        self::assertSame([], $this->recorder->events(), 'created is not in this model\'s effective event list.');

        $model->update(['title' => 'Second']);
        self::assertSame(['updated'], $this->recorder->events());
    }

    public function test_events_the_observer_does_not_implement_never_get_a_listener(): void
    {
        // Soft delete/restore tracking (track_soft_deletes) lands with
        // its own; naming a not-yet-supported event must not attach a
        // dead listener — the candidate set is narrowed to what the observer
        // actually implements, exactly like Laravel's own Model::observe().
        $class = ConfigRegisteredArticle::class;

        $this->bootPackageWithConfig(['models' => [$class => ['events' => ['trashed', 'restored']]]]);

        self::assertNotContains('trashed', $this->registry()->supportedEvents());
        self::assertSame(0, $this->observerListenerCount($class, 'trashed'));
        self::assertSame(0, $this->observerListenerCount($class, 'restored'));
    }

    public function test_excluded_fields_merge_config_and_trait_over_the_global_list(): void
    {
        $class = ScopedAuditedArticle::class;

        config(["audit-trail.models" => [$class => ['except' => ['status']]]]);

        $model = new $class();
        $except = $this->registry()->exceptFor($model);

        // global defaults (exclude_fields) stay excluded even when
        // a model narrows its own list; the trait and per-model lists are added.
        self::assertContains('password', $except);
        self::assertContains('remember_token', $except);
        self::assertContains('secret', $except);
        self::assertContains('body', $except, 'Trait auditableExcept must be merged.');
        self::assertContains('status', $except, 'Per-model config except must be merged.');
    }

    // ------------------------------------------------------------------
    // Public trait surface and configuration validation
    // ------------------------------------------------------------------

    public function test_trait_exposes_the_morph_relation_to_audit_entries(): void
    {
        $model = TraitAuditedArticle::query()->create(['title' => 'First']);

        $relation = $model->audits();

        self::assertInstanceOf(MorphMany::class, $relation);
        self::assertInstanceOf(Audit::class, $relation->getRelated());
        self::assertSame('audit_logs', $relation->getRelated()->getTable());
        self::assertSame('auditable_type', $relation->getMorphType());
        self::assertSame('auditable_id', $relation->getForeignKeyName());
    }

    public function test_unknown_model_class_in_configuration_fails_fast(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->bootPackageWithConfig(['models' => ['App\\Models\\MissingArticle' => []]]);
    }

    public function test_non_model_class_in_configuration_fails_fast(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->bootPackageWithConfig(['models' => [stdClass::class => []]]);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function registry(): AuditableRegistry
    {
        return $this->app->make(AuditableRegistry::class);
    }

    /**
     * Re-run the package boot pass with the given `audit-trail.*` overrides,
     * i.e. what a host application with this published configuration would
     * register (config is read at boot, not per call).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function bootPackageWithConfig(array $overrides): void
    {
        foreach ($overrides as $key => $value) {
            config(['audit-trail.' . $key => $value]);
        }

        (new AuditTrailServiceProvider($this->app))->boot();
    }

    /**
     * How many times the package observer is attached for one model event.
     */
    private function observerListenerCount(string $modelClass, string $event): int
    {
        $listeners = $this->app['events']->getRawListeners()["eloquent.{$event}: {$modelClass}"] ?? [];

        return count(array_filter(
            $listeners,
            static fn (mixed $listener): bool => $listener === AuditObserver::class . '@' . $event
                || (is_array($listener) && ($listener[0] ?? null) === AuditObserver::class
                    && ($listener[1] ?? null) === $event),
        ));
    }
}

// ----------------------------------------------------------------------
// Recording fake for the frozen write seam
// ----------------------------------------------------------------------

/**
 * Captures what registration hands to AuditManager::log() without performing
 * a write — capture (diff/sanitization/context) is a later v1.0 feature and the
 * scaffolded implementation still fails fast on purpose.
 *
 * @internal
 */
final class RecordingAuditManager implements AuditManager
{
    /** @var list<array{event: string, subject: Model|string|null, old: array<string, mixed>, new: array<string, mixed>, context: array<string, mixed>}> */
    public array $entries = [];

    /**
     * @return list<string>
     */
    public function events(): array
    {
        return array_column($this->entries, 'event');
    }

    public function log(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit {
        $this->entries[] = compact('event', 'subject', 'old', 'new', 'context');

        return null;
    }

    public function logCustom(string $event, array $context = [], Model|string|null $subject = null): ?Audit
    {
        $this->log($event, $subject, [], [], $context);

        return null;
    }

    public function recordCustom(
        string $event,
        Model|string|null $subject,
        array $old = [],
        array $new = [],
        array $context = [],
    ): ?Audit {
        $this->log($event, $subject, $old, $new, $context);

        return null;
    }

    public function disabled(callable $callback): mixed
    {
        throw new LogicException('Suspension is implemented with the capture paths (scaffold seam).');
    }

    public function storage(): AuditStorage
    {
        throw new LogicException('Storage access from the manager is implemented with the capture paths.');
    }

    public function userResolver(): UserResolver
    {
        throw new LogicException('User resolution is implemented with the capture paths (scaffold seam).');
    }
}

// ----------------------------------------------------------------------
// Fixture models (same `articles` table as tests/Fixtures/Models/Article)
// ----------------------------------------------------------------------

/**
 * @internal
 */
abstract class RegistrationFixture extends Model
{
    protected $table = 'articles';

    /** @var list<string> */
    protected $fillable = ['user_id', 'title', 'body', 'status'];
}

/**
 * Trait-only registration.
 *
 * @internal
 */
final class TraitAuditedArticle extends RegistrationFixture
{
    use Auditable;
}

/**
 * Config-only registration; never uses the trait.
 *
 * @internal
 */
final class ConfigRegisteredArticle extends RegistrationFixture {}

/**
 * Registered by both methods at once.
 *
 * @internal
 */
final class TraitAndConfigAuditedArticle extends RegistrationFixture
{
    use Auditable;
}

/**
 * Trait overrides: audits only `created`, and excludes an extra field.
 *
 * @internal
 */
final class ScopedAuditedArticle extends RegistrationFixture
{
    use Auditable;

    /** @return list<string> */
    public function auditableEvents(): array
    {
        return ['created'];
    }

    /** @return list<string> */
    public function auditableExcept(): array
    {
        return ['body'];
    }
}
