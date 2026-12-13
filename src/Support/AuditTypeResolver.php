<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Support;

use Hashox\AuditTrail\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The single `{type}` route-segment resolution authority (extraction
 * the API-and-tenant decision — the API "reuses
 * behavior, never reimplements it").
 *
 * Two deliberately different vocabularies (the actor/subject
 * asymmetry):
 * - **Subject types** (`/model/{type}/{id}`) must resolve to an audited
 * Eloquent model — the config `models` map, the {@see Auditable}
 * trait or an attached observer.
 * - **Actor types** (`/user/{type}/{id}`) resolve to *any* Eloquent model:
 * an actor class need not be an audited subject (even allows a
 * resolver-backed identity), so requiring audited-ness would hide real
 * activity.
 *
 * Resolution path (both): a real `class_exists()` name wins, otherwise a
 * registered morph alias ({@see Relation::getMorphedModel()}); anything else
 * — a non-existent class, a non-model, a non-audited subject — throws
 * {@see ModelNotFoundException} carrying NO detail about the supplied value,
 * so every HTTP caller maps it to one generic 404 that is not a
 * class-existence oracle and leaks no FQCN (a deliberate rule).
 *
 * @internal Implementation detail (src/Support/*): replaceable in
 * any release; the observable surface is the generic-404 behavior
 * of the model-history/user-activity routes (web and API).
 */
final class AuditTypeResolver
{
    /**
     * `user_id` is an unsigned big-int column; an actor id outside
     * that shape can never match a stored identity. This is also what keeps
     * the label words "guest"/"system" from ever resolving as an
     * identity — they are not numeric.
     */
    public const USER_ID_PATTERN = '/^\d{1,20}$/';

    /**
     * Resolve a subject `{type}` segment to an audited Eloquent FQCN.
     *
     * Mirrors {@see \Hashox\AuditTrail\Actions\RestoreAuditVersion::resolveSubject()}:
     * the stored `auditable_type` is the concrete `$model::class`
     * (BuildAuditPayload), so the resolved name — not the alias — is what
     * {@see \Hashox\AuditTrail\Queries\AuditLogQuery::forRecord()} compares.
     *
     * @return class-string<Model>
     *
     * @throws ModelNotFoundException when the value does not resolve to an audited model
     */
    public static function resolveAuditableType(string $type): string
    {
        $candidate = self::resolveModelClass($type);

        if ($candidate === null || ! self::isAudited($candidate)) {
            throw (new ModelNotFoundException())->setModel($type);
        }

        return $candidate;
    }

    /**
     * Resolve an actor `{type}` segment to a concrete user-model FQCN — no
     * audited-allow-list check (see class docblock). The write path stores
     * `$user::class`, but a host with `enforceMorphMap()` stores the alias,
     * so both must resolve.
     *
     * @return class-string<Model>
     *
     * @throws ModelNotFoundException when the value does not resolve to an Eloquent model
     */
    public static function resolveUserType(string $type): string
    {
        $candidate = self::resolveModelClass($type);

        if ($candidate === null) {
            throw (new ModelNotFoundException())->setModel($type);
        }

        return $candidate;
    }

    /**
     * Whether an actor `{id}` segment can be a stored identity at all
     * ({@see self::USER_ID_PATTERN}).
     */
    public static function isValidUserId(string $id): bool
    {
        return preg_match(self::USER_ID_PATTERN, $id) === 1;
    }

    /**
     * The shared resolution step: a real class name wins, otherwise a
     * registered morph alias; the result must be a concrete {@see Model}
     * subclass. Returns null (never throws) so both public methods own their
     * own rejection semantics.
     *
     * @return class-string<Model>|null
     */
    private static function resolveModelClass(string $type): ?string
    {
        $candidate = class_exists($type) ? $type : (Relation::getMorphedModel($type) ?? null);

        if (! is_string($candidate) || ! class_exists($candidate) || ! is_subclass_of($candidate, Model::class)) {
            return null;
        }

        /** @var class-string<Model> $candidate */
        return $candidate;
    }

    /**
     * Whether the package audits a model class through any of its three
     * opt-in paths: the config `models` map, the {@see Auditable}
     * trait, or an already-attached observer. Trait use is detected
     * by name (`class_uses_recursive`), never `instanceof` — the same check
     * {@see AuditableRegistry} performs.
     *
     * @param  class-string<Model>  $class
     */
    private static function isAudited(string $class): bool
    {
        $registry = AuditableRegistry::resolve();

        return array_key_exists($class, $registry->configuredModels())
            || in_array(Auditable::class, class_uses_recursive($class), true)
            || $registry->isRegistered($class);
    }
}
