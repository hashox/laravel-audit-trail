<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Actions;

use DateTimeInterface;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Queries\AuditLogQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use JsonSerializable;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Filtered CSV/JSON export of the audit log
 *
 *
 * Reuse is the point of this class: it consumes an already-built
 * {@see AuditLogQuery} — the same object
 * {@see \Hashox\AuditTrail\Http\Requests\AuditListRequest} produces for the
 * dashboard list page — so search, the filters and the sort are
 * *literally* the same predicate. Nothing here writes a `where`,
 * so an export cannot drift from the table a user was just looking at.
 *
 * Guarantees bound by this class:
 * - **Formats.** Only `csv` and `json` are implemented. The
 * configured `export.formats` list is intersected with that set: a host
 * that writes `xlsx` into its config gets a rejection naming a format that
 * does not exist instead of an advertised-but-broken option. Queued/large
 * export handling is explicitly **not** claimed — this is a
 * synchronous, bounded download.
 * - **Privacy floor.** Every row is serialized through
 * {@see Audit::rawJson}, the presentation seam the detail
 * and diff pages use: `exclude_fields` names are absent, `hidden_fields`
 * names never appear unmasked, `masked_fields` values carry the package
 * mask. Raw columns are never read — a CSV cell has no Blade escaping to
 * protect it, so sanitization must already have happened.
 * - **Bounded work.** `export.max_rows` (default 5000) is the
 * requested ceiling; {@see self::HARD_MAX_ROWS} is the safe cap a host
 * cannot exceed by configuration. Rows are read in batches of {@see self::CHUNK_SIZE}
 * rows from the sorted predicate and each slice is serialized and
 * released before the next one is fetched, and the response streams
 * ({@see self::handle()}) rather than buffering the whole document, so peak
 * memory follows the chunk and not the result set.
 * - **Deterministic output.** One fixed content type per format (always
 * with charset), fixed column order, RFC 4180 line endings, fixed JSON
 * encode flags and key order, and a stable filename shape.
 *
 * Truncation is announced, never silent: when the filtered set exceeds the
 * effective row limit the payload says so (`meta.truncated` in JSON, a
 * `# truncated: true` comment line in CSV) and `X-Audit-Export-Truncated`
 * lets a client detect it without parsing the body.
 *
 * Bounded decisions (recorded in docs/export.md):
 * - Timestamps serialize in the package's canonical display form
 * (`Y-m-d H:i:s`, the value of the `datetime` cast in the app timezone)
 * rather than the presenter's localized strings or the framework's
 * JSON date shape: an export is a machine-readable artifact that gets
 * re-sorted, joined and re-imported, so it must not depend on the request
 * locale nor on a `Model::$_DATE_FORMAT` that has changed across supported
 * Laravel versions (the support decision). The hidden/masked filtering is identical
 * either way because both go through the same sanitizer.
 * - names no cap key for `max_rows`, so the ceiling is a frozen class
 * constant (the `MAX_PER_PAGE` precedent) rather than an invented
 * config surface.
 * - No UTF-8 BOM is prepended to CSV, keeping output byte-deterministic for
 * diffing and hashing; documented for hosts that need Excel's BOM path.
 *
 * @internal Implementation detail (src/Actions/*): the read seam
 * behind the routed surface. The observable contract
 * `export.*` keys, the {@see self::COLUMNS} list and the download
 * headers.
 */
final class ExportAuditLogs
{
    /**
     * The formats this release implements. XLSX is out of scope
     * and stays unreachable even when configured.
     */
    public const IMPLEMENTED_FORMATS = ['csv', 'json'];

    /** Content type per format — deterministic, charset always declared. */
    public const CONTENT_TYPES = [
        'csv' => 'text/csv; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
    ];

    /**
     * Safe ceiling for a configured `export.max_rows`. Frozen
     * constant; see the bounded-decision note in the class docblock.
     */
    public const HARD_MAX_ROWS = 50000;

    /** Rows per database slice; bounds memory independently of the cap. */
    public const CHUNK_SIZE = 500;

    /** RFC 4180 record separator for CSV. */
    public const CSV_EOL = "\r\n";

    /**
     * Column order for CSV output and for JSON row objects.
     * `tenant_id` joined the export with the API-and-tenant decision: it discharges
     * the "unwritten seam" note now that multi-tenancy writes it, and sits
     * after `metadata`/before `created_at` per the API resource order. It is
     * always the caller's own tenant — the export query is composed through
     * {@see \Hashox\AuditTrail\Http\Requests\AuditListRequest::auditQuery()}, so
     * the tenant predicate (the API-and-tenant decision) already bounds every exported row and
     * a cross-tenant value can never appear here.
     * `checksum` stays deliberately absent — still an unwritten seam in this
     * release (v1.0 sign-off), so exporting an always-empty column would
     * advertise behavior that does not exist.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'id',
        'entry_uuid',
        'event',
        'auditable_type',
        'auditable_id',
        'user_id',
        'user_type',
        'user_name',
        'user_email',
        'guard',
        'source',
        'method',
        'url',
        'ip_address',
        'user_agent',
        'request_id',
        'changed_fields',
        'old_values',
        'new_values',
        'metadata',
        'tenant_id',
        'created_at',
    ];

    /**
     * The authorized download response (land in the controller and
     * middleware; this only serializes). Content is emitted page by page when
     * the framework streams it, so a 50 000-row export never becomes a
     * 50 000-row string in memory.
     *
     * @param array<string, mixed> $filters validated filters, echoed into export meta only
     *
     * @throws RuntimeException  if `export.enabled` is off or no usable format is configured
     * @throws ValidationException for an unknown or disabled format
     */
    public function handle(AuditLogQuery $query, string $format, array $filters = [], ?int $requestedRows = null): StreamedResponse
    {
        $plan = $this->plan($query, $format, $filters, $requestedRows);

        $callback = function () use ($plan): void {
            $plan['emit'](static function (string $chunk): void {
                echo $chunk;
            });
        };

        return new StreamedResponse($callback, 200, [
            'Content-Type' => self::CONTENT_TYPES[$plan['format']],
            'Content-Disposition' => 'attachment; filename="' . $this->filename($plan['format']) . '"',
            'X-Audit-Export-Format' => $plan['format'],
            'X-Audit-Export-Rows' => (string) $plan['rows'],
            'X-Audit-Export-Truncated' => $plan['truncated'] ? 'true' : 'false',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * The whole document as a string — the non-HTTP consumption path (a host
     * writing an export to storage, an artisan command, a test). Same
     * serializer, so the bytes are identical to what {@see self::handle()}
     * streams.
     *
     * @param  array<string, mixed>  $filters
     */
    public function document(AuditLogQuery $query, string $format, array $filters = [], ?int $requestedRows = null): string
    {
        $plan = $this->plan($query, $format, $filters, $requestedRows);
        $document = '';

        $plan['emit'](static function (string $chunk) use (&$document): void {
            $document .= $chunk;
        });

        return $document;
    }

    /**
     * Everything the writers need, computed **before** any byte is emitted:
     * the format verdict, the row budget and the filtered total. Doing the
     * count and the validation up front means a bad request fails with a
     * clean 422/500 instead of a half-written download.
     *
     * @param  array<string, mixed>  $filters
     * @return array{format: string, limit: int, total: int, rows: int, truncated: bool, filters: array<string, mixed>, generated_at: string, base: Builder, emit: callable}
     */
    private function plan(AuditLogQuery $query, string $format, array $filters, ?int $requestedRows): array
    {
        $format = $this->resolveFormat($format);
        $limit = $this->resolveLimit($requestedRows);

        // One apply() on the shared seam. The builder already carries the
        // dashboard's filters and sort; getCountForPagination() clones it
        // without orders/limit/offset for a clean COUNT and leaves it intact.
        $base = $query->toBase();
        $total = (int) $base->toBase()->getCountForPagination();
        $rows = min($total, $limit);
        $truncated = $total > $limit;
        $generatedAt = gmdate('Y-m-d H:i:s');

        $emit = function (callable $out) use ($base, $format, $limit, $total, $rows, $truncated, $filters, $generatedAt): void {
            if ($format === 'csv') {
                $this->emitCsv($out, $base, $limit, $total, $rows, $truncated);

                return;
            }

            $this->emitJson($out, $base, $limit, $total, $rows, $truncated, $filters, $generatedAt);
        };

        return [
            'format' => $format,
            'limit' => $limit,
            'total' => $total,
            'rows' => $rows,
            'truncated' => $truncated,
            'filters' => $filters,
            'generated_at' => $generatedAt,
            'base' => $base,
            'emit' => $emit,
        ];
    }

    // ------------------------------------------------------------------
    // Writers
    // ------------------------------------------------------------------

    /**
     * @param  callable(string): void  $out
     */
    private function emitCsv(callable $out, Builder $base, int $limit, int $total, int $rows, bool $truncated): void
    {
        $out($this->csvLine(self::COLUMNS));

        $written = $this->walk($base, $rows, function (array $row) use ($out): void {
            $cells = array_map(
                fn (string $column): string => $this->cell($row[$column] ?? null),
                self::COLUMNS,
            );

            $out($this->csvLine($cells));
        });

        if ($truncated) {
            // A comment line rather than a fake data row: readers that skip
            // `#` lines still get a clean table, strict readers learn the
            // export is partial.
            $out($this->csvLine([
                '# truncated: true',
                'total matching: ' . $total,
                'exported: ' . $written,
                'max rows: ' . $limit,
            ]));
        }
    }

    /**
     * @param  callable(string): void  $out
     * @param  array<string, mixed>  $filters
     */
    private function emitJson(callable $out, Builder $base, int $limit, int $total, int $rows, bool $truncated, array $filters, string $generatedAt): void
    {
        $meta = $this->encode([
            'generated_at' => $generatedAt,
            'format' => 'json',
            'filters' => (object) $filters,
            'total_matching' => $total,
            'exported' => $rows,
            'max_rows' => $limit,
            'truncated' => $truncated,
        ], pretty: true);

        $out('{' . self::JSON_EOL);
        $out('    "meta": ' . $this->indent($meta) . ',' . self::JSON_EOL);
        $out('    "data": [' . self::JSON_EOL);

        $index = 0;

        $this->walk($base, $rows, static function (array $row) use ($out, &$index): void {
            $encoded = json_encode($row, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $out(($index > 0 ? ',' . self::JSON_EOL : '') . '        ' . str_replace("\n", "\n        ", (string) $encoded));

            ++$index;
        });

        $out($index > 0 ? self::JSON_EOL : '');
        $out('    ]' . self::JSON_EOL);
        $out('}' . self::JSON_EOL);
    }

    /**
     * Page the sorted predicate and hand each sanitized row to the writer.
     * `$rows` is already capped, so at most `max_rows` records are read, and
     * every slice starts where the previous one ended — a shrinking final
     * slice cannot re-read earlier rows.
     *
     * @param  callable(array<string, mixed>): void  $write
     */
    private function walk(Builder $base, int $rows, callable $write): int
    {
        $written = 0;

        while ($written < $rows) {
            $slice = (int) min(self::CHUNK_SIZE, $rows - $written);

            /** @var list<Audit> $batch */
            $batch = $base->offset($written)->limit($slice)->get()->all();

            foreach ($batch as $audit) {
                $write($this->row($audit));
            }

            $written += count($batch);

            // A short page means the predicate is exhausted; never issue an
            // empty trailing query.
            if (count($batch) < $slice) {
                break;
            }
        }

        return $written;
    }

    // ------------------------------------------------------------------
    // Config surface
    // ------------------------------------------------------------------

    /**
     * The `export.enabled` switch, read at call time so a stale route
     * cache cannot keep a disabled export reachable (the restore
     * precedent).
     */
    public function enabled(): bool
    {
        return (bool) config('audit-trail.export.enabled', true);
    }

    /**
     * Configured formats this build can actually produce: the
     * intersection of `export.formats` with {@see self::IMPLEMENTED_FORMATS},
     * in configured order, de-duplicated, lower-cased.
     *
     * @return list<string>
     */
    public function allowedFormats(): array
    {
        $configured = (array) config('audit-trail.export.formats', ['csv', 'json']);
        $allowed = [];

        foreach ($configured as $format) {
            if (! is_scalar($format)) {
                continue;
            }

            $format = strtolower(trim((string) $format));

            if (in_array($format, self::IMPLEMENTED_FORMATS, true) && ! in_array($format, $allowed, true)) {
                $allowed[] = $format;
            }
        }

        return $allowed;
    }

    /**
     * Effective row ceiling for this request: `export.max_rows` clamped into
     * `[1, HARD_MAX_ROWS]`, optionally *lowered* by a caller-supplied budget.
     * A request can never raise the configured limit.
     */
    public function resolveLimit(?int $requestedRows = null): int
    {
        $configured = (int) config('audit-trail.export.max_rows', 5000);
        $configured = max(1, min(self::HARD_MAX_ROWS, $configured));

        if ($requestedRows !== null) {
            return max(1, min($configured, $requestedRows));
        }

        return $configured;
    }

    /**
     * Deterministic download name: second-granularity UTC timestamp plus
     * format. Never derived from client input, so no header injection and no
     * caller-chosen filename.
     */
    public function filename(string $format): string
    {
        return 'audit-trail-' . gmdate('Ymd-His') . '.' . $format;
    }

    /**
     * The sanitized, column-ordered row shape for one entry — the exact unit
     * both writers emit, exposed so a host building its own delivery (or a
     * test) reads the export shape without re-implementing it.
     *
     * @return array<string, mixed>
     */
    public function row(Audit $audit): array
    {
        $row = self::orderedRow($audit->rawJson());
        $row['created_at'] = self::timestamp($audit);

        return $row;
    }

    /**
     * The one timestamp shape for both writers: the cast value rendered
     * explicitly, so the document never inherits a framework or locale
     * date-format default (determinism).
     */
    private static function timestamp(Audit $audit): ?string
    {
        $createdAt = $audit->created_at;

        return match (true) {
            $createdAt instanceof DateTimeInterface => $createdAt->format('Y-m-d H:i:s'),
            $createdAt === null => null,
            default => (string) $createdAt,
        };
    }

    // ------------------------------------------------------------------
    // Values
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function orderedRow(array $row): array
    {
        $ordered = [];

        foreach (self::COLUMNS as $column) {
            $ordered[$column] = $row[$column] ?? null;
        }

        return $ordered;
    }

    /**
     * One CSV cell from an already-sanitized value. Structures keep their JSON
     * shape (a CSV cell is flat by definition); scalars become plain strings;
     * formula injection and separator characters are neutralized.
     */
    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value) || $value instanceof JsonSerializable) {
            return $value === [] ? '' : $this->encode($value);
        }

        if (! is_scalar($value)) {
            $value = self::stringify($value);
        }

        return $this->guardCell((string) $value);
    }

    /**
     * Prefix a leading `=`, `+`, `-`, `@` or TAB with a single quote so a
     * stored value cannot execute as a spreadsheet formula, and strip line
     * separators + NUL that could forge extra CSV records.
     */
    private function guardCell(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\n", "\0"], ' ', $text);
        $first = substr($text, 0, 1);

        if ($first !== false && in_array($first, ['=', '+', '-', '@', "\t"], true)) {
            return "'" . $text;
        }

        return $text;
    }

    /**
     * RFC 4180 record: minimal quoting (only when the cell carries a comma,
     * quote, or leading/trailing space) and "" escaping, so Excel, LibreOffice
     * and fgetcsv all read the same value back.
     *
     * @param  list<string>  $cells
     */
    private function csvLine(array $cells): string
    {
        $fields = [];

        foreach ($cells as $cell) {
            $cell = (string) $cell;

            if ($cell !== '' && (strpbrk($cell, ',"') !== false || str_starts_with($cell, ' ') || str_ends_with($cell, ' '))) {
                $cell = '"' . str_replace('"', '""', $cell) . '"';
            }

            $fields[] = $cell;
        }

        return implode(',', $fields) . self::CSV_EOL;
    }

    /** JSON document line separator (LF keeps the payload byte-stable). */
    private const JSON_EOL = "\n";

    /**
     * The single JSON encoder for every export shape: pretty, unescaped
     * slashes and unicode, and it throws instead of silently emitting "null"
     * for an unencodable payload.
     */
    private function encode(mixed $value, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        try {
            return (string) json_encode($value, $flags);
        } catch (Throwable) {
            // A resource or non-stringable object inside a host-supplied
            // metadata blob must not kill a whole download: normalize and
            // retry once rather than aborting mid-stream.
            return (string) json_encode(self::stringify($value), $flags);
        }
    }

    /**
     * Re-indent an encoded block for nesting inside the pretty document.
     */
    private function indent(string $json, string $padding = '    '): string
    {
        return str_replace("\n", "\n" . $padding, $json);
    }

    /**
     * Validate the requested format against the configured allowlist:
     * a supported-but-disabled format and an unimplemented one get distinct,
     * honest messages.
     */
    private function resolveFormat(string $format): string
    {
        $format = strtolower(trim($format));

        if (! $this->enabled()) {
            throw new RuntimeException('Export is disabled.');
        }

        if ($this->allowedFormats() === []) {
            throw new RuntimeException('No supported export format is configured.');
        }

        if (! in_array($format, $this->allowedFormats(), true)) {
            throw ValidationException::withMessages([
                'format' => in_array($format, self::IMPLEMENTED_FORMATS, true)
                    ? 'The export format is not enabled in this application.'
                    : 'The requested export format is not supported.',
            ]);
        }

        return $format;
    }

    /**
     * Last-resort normalizer for values json_encode cannot handle: recurse and
     * reduce leaves to strings rather than failing the download.
     */
    private static function stringify(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];

            foreach ($value as $key => $item) {
                $out[$key] = self::stringify($item);
            }

            return $out;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof JsonSerializable) {
            return self::stringify($value->jsonSerialize());
        }

        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : get_class($value);
        }

        if (is_resource($value)) {
            return '[resource]';
        }

        return $value;
    }
}
