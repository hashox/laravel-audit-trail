<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Http\Resources;

use DateTimeInterface;
use Hashox\AuditTrail\Models\Audit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * The single audit-entry JSON resource (the API-and-tenant decision).
 *
 * One schema for all four JSON operations (list, detail, model history, user
 * activity). It is serialized **exclusively through the {@see Audit}
 * presentation methods** — `rawJson()` for the scalar columns and
 * `displayOldValues()`/`displayNewValues()`/`displayMetadata()`/
 * `changedFieldsView` for the value columns — so exclusion,
 * hidden-field removal and masking are literally the same pass the
 * web views and the export artifact take. There is no API-exclusive reveal path:
 * the hidden-override (`$allowHiddenOverride = true`) has no wire surface
 * (the API-and-tenant decision), so this resource always renders the default hidden-removed
 * shape and never accepts a "reveal" parameter.
 *
 * Field set is {@see \Hashox\AuditTrail\Actions\ExportAuditLogs::COLUMNS} — the
 * frozen order — and `checksum` is deliberately **absent**: the column is
 * an unwritten v1.0 seam (future), and exposing an always-null integrity
 * field would advertise tamper evidence that does not exist (the
 * precedent). `created_at` is emitted as ISO-8601 UTC (`YYYY-MM-DDTHH:mm:ssZ`)
 * on API reads so a machine client never depends on the host display timezone
 * or Laravel's model date format (the API-and-tenant decision); the export artifact keeps its
 * own frozen `Y-m-d H:i:s` shape and does not use this resource.
 *
 * @internal Concrete resource (src/Http/Resources/* — the class is public, but
 * the observable surface is the wire schema of the API-and-tenant
 * decision, not the class API).
 */
class AuditResource extends JsonResource
{
    /**
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        /** @var Audit $audit */
        $audit = $this->resource;

        // Scalar columns come from the sanitized raw-JSON presentation (hidden
        // and excluded names already stripped); value columns are re-read
        // through the display methods so the default hidden-removed pass is
        // explicit and never inherits an override.
        $row = $audit->rawJson();

        return [
            'id' => (int) $row['id'],
            'entry_uuid' => $row['entry_uuid'] ?? null,
            'event' => (string) $row['event'],
            'auditable_type' => (string) $row['auditable_type'],
            'auditable_id' => (string) $row['auditable_id'],
            'user_id' => isset($row['user_id']) && $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'user_type' => $row['user_type'] ?? null,
            'user_name' => $row['user_name'] ?? null,
            'user_email' => $row['user_email'] ?? null,
            'guard' => $row['guard'] ?? null,
            'source' => $row['source'] ?? null,
            'method' => $row['method'] ?? null,
            'url' => $row['url'] ?? null,
            'ip_address' => $row['ip_address'] ?? null,
            'user_agent' => $row['user_agent'] ?? null,
            'request_id' => $row['request_id'] ?? null,
            'changed_fields' => $audit->changedFieldsView(),
            'old_values' => $audit->displayOldValues(),
            'new_values' => $audit->displayNewValues(),
            'metadata' => $audit->displayMetadata(),
            'tenant_id' => $row['tenant_id'] ?? null,
            'created_at' => self::iso8601Utc($audit->created_at),
        ];
    }

    /**
     * The one API timestamp shape (the API-and-tenant decision): ISO-8601 UTC with a `Z`
     * suffix and second granularity, independent of the host timezone and of
     * any `Model::$_DATE_FORMAT` default that may differ across the supported
     * Laravel majors (the support decision).
     */
    private static function iso8601Utc(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
        }

        return $value === null ? null : (string) $value;
    }
}
