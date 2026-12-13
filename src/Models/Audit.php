<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Models;

use Hashox\AuditTrail\Support\AuditValueSanitizer;
use Hashox\AuditTrail\Support\SensitiveFieldPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * The audit-log Eloquent model. The class name and columns are part of the public
 * API.
 *
 * Rows are write-once by design: $fillable is empty, so normal mass assignment
 * (request arrays passed to new, create, fill or update) can never set or change
 * an audit column. The only in-package way to build one is the internal
 * {@see self::newFromEvent()} factory, which the storage layer calls with data that
 * has already been sanitized. Masking and exclusion happen earlier, in the manager,
 * before a model instance ever reaches storage.
 *
 * Rows have no updated_at column: changes outside the package's privacy seams
 * (delete/anonymize, handled through the storage layer) are not model-level
 * operations.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $user_type
 * @property string|null $user_name
 * @property string|null $user_email
 * @property string $auditable_type
 * @property string $auditable_id
 * @property string $event
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property list<string>|null $changed_fields
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $url
 * @property string|null $method
 * @property string|null $source
 * @property string|null $request_id
 * @property string|null $guard
 * @property string|null $tenant_id
 * @property array<string, mixed>|null $metadata
 * @property string|null $checksum
 * @property string|null $prev_hash
 * @property \Illuminate\Support\Carbon|null $created_at
 *
 * @mixin \Illuminate\Database\Eloquent\Builder
 */
class Audit extends Model
{
    /**
     * No attribute is ever mass-assignable. Internal writes go through
     * newFromEvent(), and the schema has no updated_at column.
     *
     * @var array<int, string>
     */
    protected $fillable = [];

    /**
     * Write-once rows: only created_at is maintained, so there is no updated_at.
     */
    public const UPDATED_AT = null;

    /**
     * The table name is configurable (audit-trail.table_name), so it is resolved
     * from config per instance rather than a static $table. The migration and
     * storage layers resolve it the same way.
     */
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable((string) config('audit-trail.table_name', 'audit_logs'));
    }

    /**
     * Internal-only way to build a model from an already-sanitized attribute
     * array. This is the only creation path besides the privacy-seam updates.
     *
     * It bypasses the mass-assignment guard on purpose: callers are the package's
     * own manager and storage layers, never consumer or request data.
     *
     * @param  array<string, mixed>  $attributes  column => value
     */
    public static function newFromEvent(array $attributes): static
    {
        $audit = new static();

        return $audit->forceFill($attributes);
    }

    /**
     * Casts the JSON columns to arrays on read and write. The round-trip is the
     * same on every driver because it relies on Laravel's ->json() grammar rather
     * than driver-specific SQL.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'changed_fields' => 'array',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Presentation helpers
    |--------------------------------------------------------------------------
    |
    | Every display consumer (list, detail, diff, raw JSON, the dashboard views
    | and the API resource) renders through these methods, so a hidden field is
    | missing from every view, not just escaped in the template. The raw columns
    | are still reachable through getRawAttributes() for in-package use (restore,
    | export re-sanitization); consumer code should not persist or echo them.
    */

    /**
     * Sanitized old_values for display. When $allowHiddenOverride is true, hidden
     * fields are still shown but masked; it is up to the caller to have checked
     * that the viewer is allowed to see them. Fields on the sensitive exclusion
     * floor never appear either way.
     *
     * @return array<array-key, mixed>
     */
    public function displayOldValues(bool $allowHiddenOverride = false): array
    {
        return $this->render($this->old_values, $allowHiddenOverride);
    }

    /**
     * Sanitized `new_values` for display (same override semantics as
     * {@see self::displayOldValues()}).
     *
     * @return array<array-key, mixed>
     */
    public function displayNewValues(bool $allowHiddenOverride = false): array
    {
        return $this->render($this->new_values, $allowHiddenOverride);
    }

    /**
     * Sanitized `metadata` for display (custom-event payloads included).
     *
     * @return array<array-key, mixed>
     */
    public function displayMetadata(bool $allowHiddenOverride = false): array
    {
        return $this->render($this->metadata, $allowHiddenOverride);
    }

    /**
     * Field-by-field diff for display: name => {old, new}, already filtered for
     * hidden and masked values.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function diffView(bool $allowHiddenOverride = false): array
    {
        $old = $this->displayOldValues($allowHiddenOverride);
        $new = $this->displayNewValues($allowHiddenOverride);
        $fields = $this->changedFieldsView($allowHiddenOverride);

        $diff = [];

        foreach ($fields as $field) {
            $diff[$field] = [
                'old' => $old[$field] ?? null,
                'new' => $new[$field] ?? null,
            ];
        }

        return $diff;
    }

    /**
     * Visible changed-field names: `changed_fields` as stored, minus any
     * hidden/excluded name (rows written before a name joined the floor).
     *
     * @return list<string>
     */
    public function changedFieldsView(bool $allowHiddenOverride = false): array
    {
        $policy = SensitiveFieldPolicy::for($this->auditableModel());
        $visible = [];

        foreach ((array) $this->changed_fields as $field) {
            $name = (string) $field;

            if ($policy->isExcluded($name) || (! $allowHiddenOverride && $policy->isHidden($name))) {
                continue;
            }

            $visible[] = $name;
        }

        return $visible;
    }

    /**
     * The raw-JSON view (detail page "view JSON", API payload): the full row with
     * hidden and excluded content stripped from the value columns. changed_fields
     * holds field names rather than values, and the sanitizer already removed
     * excluded names from it, so it survives as a summary of what changed.
     *
     * @return array<string, mixed>
     */
    public function rawJson(bool $allowHiddenOverride = false): array
    {
        return [
            ...$this->attributesToArray(),
            'old_values' => $this->render($this->old_values, $allowHiddenOverride),
            'new_values' => $this->render($this->new_values, $allowHiddenOverride),
            'metadata' => $this->render($this->metadata, $allowHiddenOverride),
        ];
    }

    /**
     * Model instance of the auditable subject for per-model policy lookup,
     * when the class still exists and is a Model (deleted/renamed classes
     * fall back to the global policy — fail-safe toward the defaults).
     */
    private function auditableModel(): ?Model
    {
        $class = $this->auditable_type;

        return is_string($class) && class_exists($class) && is_subclass_of($class, Model::class)
            ? new $class()
            : null;
    }

    /**
     * One display pass over a stored value set. By default hidden names are
     * removed; when the override is allowed they are masked instead.
     *
     * @param  array<array-key, mixed>|null  $data
     * @return array<array-key, mixed>
     */
    private function render(?array $data, bool $allowHiddenOverride): array
    {
        $sanitizer = new AuditValueSanitizer(SensitiveFieldPolicy::for($this->auditableModel()));

        return $allowHiddenOverride
            ? $sanitizer->displayWithHiddenMasked($data)
            : $sanitizer->display($data);
    }
}
