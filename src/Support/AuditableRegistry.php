<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use Hashox\AuditTrail\Concerns\Auditable;
use Hashox\AuditTrail\Observers\AuditObserver;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use WeakMap;

/**
 * Per-model audit registration seam, one of the first items the public-API
 * decision settles.
 *
 * Two entry points converge here: the `Auditable` trait (model-side opt-in)
 * and the `audit-trail.models` config map (global opt-in, no model edits).
 * Both funnel into register(), which attaches {@see AuditObserver} to Eloquent
 * events at most once per model class and event, so using both methods cannot
 * duplicate listeners or audit entries ("observer dedupe guard").
 *
 * The dedupe state is keyed by a WeakMap on the *live event dispatcher*, i.e.
 * per application instance: it is seeded once per dispatcher from the
 * dispatcher's own raw listener list, which makes the guard (a) correct after
 * an application restart inside the same process (tests, Octane-style
 * sandboxes) and (b) aware of a host application that already attached the
 * package observer itself (known RISK: global registration duplicating
 * package or host listeners).
 *
 * @internal Implementation detail per the public-API decision (src/Support/*):
 * replaceable in any release. Consumers rely on the trait, the
 * config keys and the observer behavior, not on this class.
 */
final class AuditableRegistry
{
    private WeakMap $attached;

    /**
     * Class-level memo of "uses the Auditable trait" — a fact that cannot
     * change inside the process, so it survives application restarts.
     *
     * @var array<class-string, bool>
     */
    private array $traitUsers = [];

    public function __construct()
    {
        // dispatcher => model class => event => true
        $this->attached = new WeakMap();
    }

    /**
     * Registry instance shared with the service provider binding, so
     * registration state and dedupe guards stay consistent. Falls back to a
     * fresh instance when the package has not been booted (plain unit tests).
     */
    public static function resolve(): self
    {
        $container = Container::getInstance();

        return $container->bound(self::class) ? $container->make(self::class) : new self();
    }

    /**
     * Attach the package observer to one model class.
     *
     * Idempotent per class and event. Candidate events are the union of the
     * caller-supplied list (trait overrides), `models.<class>.events` and the
     * global `events` list, narrowed to the events the observer
     * actually implements — mirroring Laravel's own `Model::observe()`
     * behavior, so not-yet-shipped events (soft delete/restore, v1.1) are
     * skipped instead of registering dead listeners.
     *
     * Nothing is registered while the package is disabled (`enabled`).
     *
     * @param  array<string, mixed>  $options  recognized key: events (list<string>)
     */
    public function register(string $modelClass, array $options = []): void
    {
        $dispatcher = $this->dispatcher();

        if ($dispatcher === null) {
            // Eloquent model events cannot fire without a dispatcher
            // (DatabaseServiceProvider::boot has not run), so there is
            // nothing to attach to yet.
            return;
        }

        $state = $this->stateFor($dispatcher);

        // Hot path: Laravel re-runs trait initializers on every model
        // instantiation; when nothing new could be attached, skip config reads.
        if (isset($state[$modelClass]) && ! $this->addsEvent((array) ($options['events'] ?? []), array_keys($state[$modelClass]))) {
            return;
        }

        if (! AuditConfig::fromRuntime()->enabled) {
            return;
        }

        $this->assertAuditableClass($modelClass);

        foreach ($this->candidateEvents($modelClass, $options) as $event) {
            if (isset($state[$modelClass][$event])) {
                continue;
            }

            $dispatcher->listen(
                $this->listenerKey($modelClass, $event),
                AuditObserver::class . '@' . $event,
            );

            $state[$modelClass][$event] = true;
            $this->attached[$dispatcher] = $state;
        }
    }

    /**
     * Register every class listed in the `models` config map.
     *
     * Both documented shapes are accepted: the keyed map
     * (`[Product::class => ['events' => [...], 'except' => [...]]]`) and the
     * literal list of class names (`[Product::class.]`).
     */
    public function registerConfigured(): void
    {
        foreach ($this->configuredModels() as $modelClass => $options) {
            $this->register($modelClass, $options);
        }
    }

    /**
     * @return array<class-string, array<string, mixed>>
     */
    public function configuredModels(): array
    {
        $models = AuditConfig::fromRuntime()->models;
        $normalized = [];

        foreach ($models as $key => $value) {
            if (is_int($key) && is_string($value)) {
                // Plain list shape: class name as the value.
                $normalized[$value] = [];

                continue;
            }

            if (is_string($key)) {
                // Keyed shape: class name as the key.
                $normalized[$key] = is_array($value) ? $value : [];
            }
        }

        return $normalized;
    }

    /**
     * Whether the package observer is attached for a model class — for one
     * event, or for any event when `$event` is null.
     */
    public function isRegistered(string $modelClass, ?string $event = null): bool
    {
        $dispatcher = $this->dispatcher();

        if ($dispatcher === null) {
            return false;
        }

        $state = $this->stateFor($dispatcher)[$modelClass] ?? [];

        return $event === null ? $state !== [] : isset($state[$event]);
    }

    /**
     * Effective audited events for a model instance: trait override wins,
     * then the per-model config list, then the global `events` default.
     *
     * @return list<string>
     */
    public function eventsFor(Model $model): array
    {
        $traitEvents = $this->auditsViaTrait($model)
            ? array_values(array_map('strval', $model->auditableEvents()))
            : [];

        if ($traitEvents !== []) {
            return $traitEvents;
        }

        $options = $this->configuredModelOptions($model::class);

        return is_array($options['events'] ?? null)
            ? array_values(array_map('strval', $options['events']))
            : AuditConfig::fromRuntime()->events;
    }

    /**
     * Effective excluded fields for a model instance: the global
     * (`exclude_fields`) merged with the per-model config `except` list and
     * the trait's auditableExcept.
     *
     * Consumed by the capture paths when building old/new value sets; this
     * feature only guarantees the resolution is registration-driven.
     *
     * @return list<string>
     */
    public function exceptFor(Model $model): array
    {
        $options = $this->configuredModelOptions($model::class);
        $config = AuditConfig::fromRuntime();

        return array_values(array_unique(array_merge(
            $config->excludeFields,
            is_array($options['except'] ?? null) ? array_map('strval', $options['except']) : [],
            $this->auditsViaTrait($model) ? array_map('strval', $model->auditableExcept()) : [],
        )));
    }

    /**
     * Runtime gate asked by the observer before it hands an event to the
     * manager (`enabled`, per-instance disableAuditing, events).
     */
    public function shouldRecord(Model $model, string $event): bool
    {
        if (! AuditConfig::fromRuntime()->enabled) {
            return false;
        }

        if ($this->auditsViaTrait($model) && ! $model->isAuditingEnabled()) {
            return false;
        }

        return in_array($event, $this->eventsFor($model), true);
    }

    /**
     * Events the package observer is able to handle right now.
     *
     * @return list<string>
     */
    public function supportedEvents(): array
    {
        static $supported = [];

        if ($supported === []) {
            foreach ((new ReflectionClass(AuditObserver::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 1) {
                    continue;
                }

                $supported[] = $method->getName();
            }
        }

        return $supported;
    }

    public function listenerKey(string $modelClass, string $event): string
    {
        return "eloquent.{$event}: {$modelClass}";
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function candidateEvents(string $modelClass, array $options): array
    {
        $events = array_merge(
            array_map('strval', (array) ($options['events'] ?? [])),
            $this->stringList($this->configuredModelOptions($modelClass), 'events'),
            AuditConfig::fromRuntime()->events,
        );

        return array_values(array_unique(array_intersect($events, $this->supportedEvents())));
    }

    /**
     * @return array<string, mixed>
     */
    private function configuredModelOptions(string $modelClass): array
    {
        $configured = AuditConfig::fromRuntime()->models;

        foreach ($configured as $key => $value) {
            if ((is_int($key) && $value === $modelClass) || $key === $modelClass) {
                return is_array($value) ? $value : [];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function stringList(array $options, string $key): array
    {
        return is_array($options[$key] ?? null) ? array_values(array_map('strval', $options[$key])) : [];
    }

    /**
     * @param  list<string>  $wanted
     * @param  list<string>  $already
     */
    private function addsEvent(array $wanted, array $already): bool
    {
        return array_diff(array_map('strval', $wanted), $already) !== [];
    }

    /**
     * @return array<class-string, array<string, true>>
     */
    private function stateFor(Dispatcher $dispatcher): array
    {
        if (! isset($this->attached[$dispatcher])) {
            $this->attached[$dispatcher] = $this->detectAttached($dispatcher);
        }

        return $this->attached[$dispatcher];
    }

    /**
     * Seed the dedupe state from the dispatcher itself, so an observer the host
     * application attached manually (or one attached before this application
     * instance) is never registered a second time.
     *
     * @return array<class-string, array<string, true>>
     */
    private function detectAttached(Dispatcher $dispatcher): array
    {
        if (! method_exists($dispatcher, 'getRawListeners')) {
            return [];
        }

        $state = [];

        foreach ((array) $dispatcher->getRawListeners() as $key => $listeners) {
            if (preg_match('/^eloquent\.(?P<event>\w+): (?P<class>.+)$/', $key, $match) !== 1) {
                continue;
            }

            foreach ((array) $listeners as $listener) {
                if ($this->isPackageObserver($listener, $match['event'])) {
                    $state[$match['class']][$match['event']] = true;
                }
            }
        }

        return $state;
    }

    /**
     * Whether a model opted in through the Auditable trait.
     *
     * PHP's `instanceof` does not match traits, so the trait is detected by
     * name — the same check Laravel's own `bootTraits()` performs.
     */
    private function auditsViaTrait(Model $model): bool
    {
        $class = $model::class;

        return $this->traitUsers[$class]
            ??= in_array(Auditable::class, class_uses_recursive($class), true);
    }

    private function isPackageObserver(mixed $listener, string $event): bool
    {
        if (is_string($listener)) {
            return $listener === AuditObserver::class . '@' . $event;
        }

        return is_array($listener)
            && ($listener[0] ?? null) === AuditObserver::class
            && ($listener[1] ?? null) === $event;
    }

    private function dispatcher(): ?Dispatcher
    {
        $dispatcher = Model::getEventDispatcher();

        return $dispatcher instanceof Dispatcher ? $dispatcher : null;
    }

    private function assertAuditableClass(string $modelClass): void
    {
        if (! class_exists($modelClass)) {
            throw new InvalidArgumentException(
                "Audited model [{$modelClass}] does not exist; check audit-trail.models.",
            );
        }

        if (! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException(
                "Audited model [{$modelClass}] must extend " . Model::class . '; check audit-trail.models.',
            );
        }
    }
}
