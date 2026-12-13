<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Controllers\Api;

use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The optional audit-annotation API controller (comments,
 * tags, v2.0).
 *
 * Five operations mount INSIDE the read-only API group — list/store
 * comments and list/attach/detach tags — and, exactly like
 * {@see AuditLogController}, every one **reuses** an existing seam rather than
 * re-implementing a rule:
 * - authorization is the `audit-trail.authorize:{action}` route middleware over
 * the {@see \Hashox\AuditTrail\Support\AuditGate} seam (reads
 * `view_detail`, writes `annotate`) — never an annotation-only vocabulary;
 * - tenant isolation is the {@see TenantContext} verdict: the parent
 * audit record is resolved inside `assertReadableScope()` (403 null-scope)
 * and `assertRecordVisible()` (404 cross-tenant) BEFORE any annotation row is
 * touched, so a cross-tenant attempt is one generic 404 that discloses no
 * existence (the API-and-tenant decision), and annotation rows inherit the record's
 * `tenant_id`;
 * - the tag taxonomy is the configurable `annotations.tags.allowed` list,
 * enforced with `Rule::in()` so a value outside the closed vocabulary is a
 * 422, never stored.
 *
 * Content safety: comment bodies and tag values are stored RAW and
 * escaped only on output — the JSON encoder escapes them for transport and the
 * shared `<x-audit-trail::audit.annotations>` component prints every value
 * through `{{ }}`, so submitted HTML/script is never rendered as markup. The
 * only content controls are the length bound (`annotations.comments.max_length`,
 * known risk "unmoderated comment content") and the per-record tag cap
 * (`annotations.tags.max_per_audit`, known risk "taxonomy grows without
 * controls").
 *
 * Disabled-feature safety: the routes register only while `api.enabled` AND
 * `annotations.enabled` are both on, and every action re-checks BOTH switches
 * at request time so a stale route cache cannot keep a disabled surface
 * reachable (the export/restore/analytics precedent). A disabled annotation API
 * is a generic 404 that reveals nothing.
 *
 * Persistence uses the query builder directly against the two derived tables
 * (`{table_name}_comments`, `{table_name}_tags`) — a bounded decision
 * (owner-confirmed) that keeps annotation rows out of the write-once
 * {@see Audit} model and adds no Eloquent model surface.
 *
 * @internal Concrete controller (src/Http/Controllers/*); the
 * observable surface is the `audit-trail.api.*` annotation routes,
 * not this class.
 */
final class AuditAnnotationController
{
    /** Hard ceiling for `annotations.comments.max_length` (text column bound). */
    private const MAX_COMMENT_LENGTH = 65535;

    /** Hard ceiling for `annotations.tags.max_per_audit`. */
    private const MAX_TAGS_PER_AUDIT = 100;

    /** Conservative bound on a single tag token length. */
    private const MAX_TAG_LENGTH = 64;

    /**
     * List the comments on one audit record (route `audit-trail.api.comments.index`,
     * ability `permissions.view_detail`). Each entry carries its author +
     * timestamp metadata.
     */
    public function listComments(string $id): JsonResponse
    {
        $audit = $this->resolveAudit($id);

        $rows = DB::table($this->commentsTable())
            ->where('audit_id', $audit->id)
            ->orderBy('id')
            ->get();

        return $this->collection(
            $rows->map(fn (object $row): array => $this->presentComment($row))->all(),
        );
    }

    /**
     * Create a comment on one audit record (route `audit-trail.api.comments.store`,
     * ability `permissions.annotate`). The author is the authenticated principal
     * — never a client-supplied identity — and the body is length-bounded,
     * stored raw and escaped on output.
     */
    public function storeComment(Request $request, string $id): JsonResponse
    {
        $audit = $this->resolveAudit($id);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:' . $this->commentMaxLength()],
        ]);

        $actor = $request->user();
        $now = Carbon::now();

        $commentId = DB::table($this->commentsTable())->insertGetId([
            'audit_id' => $audit->id,
            'user_id' => $actor?->getAuthIdentifier(),
            'user_type' => $this->actorType($actor),
            'user_name' => $this->actorName($actor),
            'body' => $validated['body'],
            'tenant_id' => $audit->tenant_id,
            'created_at' => $now,
        ]);

        $row = DB::table($this->commentsTable())->where('id', $commentId)->first();

        return new JsonResponse(
            ['data' => $this->presentComment((object) $row), 'links' => ['self' => $request->url()]],
            201,
        );
    }

    /**
     * List the tags on one audit record (route `audit-trail.api.tags.index`,
     * ability `permissions.view_detail`).
     */
    public function listTags(string $id): JsonResponse
    {
        $audit = $this->resolveAudit($id);

        $rows = DB::table($this->tagsTable())
            ->where('audit_id', $audit->id)
            ->orderBy('tag')
            ->get();

        return $this->collection(
            $rows->map(fn (object $row): array => $this->presentTag($row))->all(),
        );
    }

    /**
     * Attach a tag to one audit record (route `audit-trail.api.tags.attach`,
     * ability `permissions.annotate`). The tag
     * must be in the configurable taxonomy (`Rule::in`) and the record must not
     * already be at the per-record cap; attach is idempotent (the unique
     * (audit_id, tag) arbiter makes a replay a no-op, never a duplicate).
     */
    public function attachTag(Request $request, string $id): JsonResponse
    {
        $audit = $this->resolveAudit($id);
        $allowed = $this->allowedTags();

        $validated = $request->validate([
            'tag' => ['required', 'string', 'max:' . self::MAX_TAG_LENGTH, Rule::in($allowed)],
        ]);

        $tag = (string) $validated['tag'];
        $table = $this->tagsTable();
        $cap = $this->maxTagsPerAudit();

        $already = DB::table($table)->where('audit_id', $audit->id)->where('tag', $tag)->exists();

        if (! $already) {
            $count = DB::table($table)->where('audit_id', $audit->id)->count();

            // Per-record taxonomy-growth bound (a known risk): a further attach
            // past the cap is a 422, never a silent drop.
            if ($count >= $cap) {
                abort(422, 'Tag limit reached for this audit record.');
            }
        }

        DB::table($table)->insertOrIgnore([
            'audit_id' => $audit->id,
            'tag' => $tag,
            'tenant_id' => $audit->tenant_id,
            'created_at' => Carbon::now(),
        ]);

        return new JsonResponse(
            ['data' => $this->tagsFor($audit), 'links' => ['self' => $request->url()]],
            $already ? 200 : 201,
        );
    }

    /**
     * Detach a tag from one audit record (route `audit-trail.api.tags.detach`,
     * ability `permissions.annotate`). Detaching
     * is not taxonomy-restricted — a value removed from the taxonomy after it
     * was attached can still be detached — and is tenant-scoped through the
     * already-verified parent record. Idempotent: detaching an absent tag is a
     * no-op.
     */
    public function detachTag(Request $request, string $id, string $tag): JsonResponse
    {
        $audit = $this->resolveAudit($id);

        DB::table($this->tagsTable())
            ->where('audit_id', $audit->id)
            ->where('tag', $tag)
            ->delete();

        return new JsonResponse(
            ['data' => $this->tagsFor($audit), 'links' => ['self' => $request->url()]],
        );
    }

    /**
     * Resolve and tenant-gate the parent audit record every operation annotates
     * A null-scope caller on an isolated deployment is a 403; a missing
     * id AND a cross-tenant id are both one generic 404 — never the framework's
     * "No query results for model […]" body, which would echo the FQCN and id.
     */
    private function resolveAudit(string $id): Audit
    {
        $this->assertAnnotationsEnabled();

        $tenants = app(TenantContext::class);
        $tenants->assertReadableScope();

        $audit = Audit::query()->find($id);

        if (! $audit instanceof Audit) {
            abort(404);
        }

        $tenants->assertRecordVisible($audit);

        return $audit;
    }

    /**
     * Re-check BOTH activation switches at request time (the API-and-tenant decision stale
     * route-cache guard): annotations live inside the API group, so they require
     * `api.enabled` AND `annotations.enabled`. A disabled surface answers with
     * the same generic 404 as an unknown route — no capability is disclosed.
     */
    private function assertAnnotationsEnabled(): void
    {
        abort_unless(
            (bool) config('audit-trail.api.enabled', false)
                && (bool) config('audit-trail.annotations.enabled', false),
            404,
        );
    }

    /**
     * The present tags for a record, in a stable order (attach/detach return the
     * resulting set so a client can refresh without a second call).
     *
     * @return list<array<string, mixed>>
     */
    private function tagsFor(Audit $audit): array
    {
        return DB::table($this->tagsTable())
            ->where('audit_id', $audit->id)
            ->orderBy('tag')
            ->get()
            ->map(fn (object $row): array => $this->presentTag($row))
            ->all();
    }

    /**
     * The uniform `{data, meta, links}` envelope (the API-and-tenant decision), matching the
     * read API's shape so a client parses annotations like any other collection.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function collection(array $items): JsonResponse
    {
        $meta = ['count' => count($items)];

        $tenants = app(TenantContext::class);

        if ($tenants->enabled()) {
            $meta['tenant_id'] = $tenants->resolveCurrent();
        }

        return new JsonResponse([
            'data' => $items,
            'meta' => $meta,
            'links' => ['self' => request()->url()],
        ]);
    }

    /**
     * Comment output shape (author + timestamp metadata). `body` is the raw
     * stored value — JSON-encoded here (transport-safe) and `{{ }}`-escaped by
     * the component; `created_at` is ISO-8601 UTC like the read API.
     *
     * @return array<string, mixed>
     */
    private function presentComment(object $row): array
    {
        return [
            'id' => $row->id,
            'audit_id' => $row->audit_id,
            'body' => $row->body,
            'user_id' => $row->user_id,
            'user_type' => $row->user_type,
            'user_name' => $row->user_name,
            'created_at' => $this->iso($row->created_at ?? null),
        ];
    }

    /**
     * Tag output shape. `tag` is the raw stored taxonomy value, escaped on
     * output.
     *
     * @return array<string, mixed>
     */
    private function presentTag(object $row): array
    {
        return [
            'id' => $row->id,
            'audit_id' => $row->audit_id,
            'tag' => $row->tag,
            'created_at' => $this->iso($row->created_at ?? null),
        ];
    }

    /**
     * ISO-8601 UTC for a stored timestamp (the API-and-tenant decision API-read convention);
     * null passes through untouched.
     */
    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The acting principal's morph class (the user_type shape); null for
     * an unauthenticated caller (unreachable on the auth-gated API, defensive).
     */
    private function actorType(?Authenticatable $actor): ?string
    {
        return $actor instanceof \Illuminate\Database\Eloquent\Model
            ? $actor->getMorphClass()
            : ($actor === null ? null : $actor::class);
    }

    /**
     * The acting principal's display name (author metadata), read from the
     * first configured `user.display_fields` entry present on the model — never
     * a hardcoded attribute, so a host's custom user model attributes correctly.
     */
    private function actorName(?Authenticatable $actor): ?string
    {
        if ($actor === null) {
            return null;
        }

        $fields = (array) config('audit-trail.user.display_fields', ['name', 'email']);

        foreach ($fields as $field) {
            $field = is_string($field) ? $field : '';

            if ($field === '') {
                continue;
            }

            $value = $actor instanceof \Illuminate\Database\Eloquent\Model
                ? $actor->getAttribute($field)
                : ($actor->{$field} ?? null);

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * `annotations.comments.max_length`, clamped to 1..{@see self::MAX_COMMENT_LENGTH}.
     */
    private function commentMaxLength(): int
    {
        return min(self::MAX_COMMENT_LENGTH, max(1, (int) config('audit-trail.annotations.comments.max_length', 2000)));
    }

    /**
     * `annotations.tags.max_per_audit`, clamped to 1..{@see self::MAX_TAGS_PER_AUDIT}.
     */
    private function maxTagsPerAudit(): int
    {
        return min(self::MAX_TAGS_PER_AUDIT, max(1, (int) config('audit-trail.annotations.tags.max_per_audit', 10)));
    }

    /**
     * The closed tag taxonomy (`annotations.tags.allowed`) as a string list; an
     * empty list disables attaching entirely (`Rule::in([])` rejects every tag).
     *
     * @return list<string>
     */
    private function allowedTags(): array
    {
        return array_values(array_filter(
            array_map('strval', (array) config('audit-trail.annotations.tags.allowed', [])),
            static fn (string $tag): bool => $tag !== '',
        ));
    }

    /**
     * Derived comment-table name (`{table_name}_comments`), resolved from config
     * the same way the migration and the {@see Audit} model resolve the audit
     * table, so a renamed table renames its annotations with it.
     */
    private function commentsTable(): string
    {
        return config('audit-trail.table_name', 'audit_logs') . '_comments';
    }

    /**
     * Derived tag-table name (`{table_name}_tags`).
     */
    private function tagsTable(): string
    {
        return config('audit-trail.table_name', 'audit_logs') . '_tags';
    }
}
