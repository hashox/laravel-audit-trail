<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Contracts;

use Hashox\AuditTrail\Models\Audit;

/**
 * Public storage seam (the public-API decision —).
 *
 * v1.0 ships exactly one driver, {@see \Hashox\AuditTrail\Storage\DatabaseStorage}
 * (database-by-default); file/API/Elasticsearch/S3 drivers hook in later
 * without interface change (seam). All writes reach the database
 * through this contract — nothing bypasses it.
 *
 * Data reaching `write()`/`writeMany()` is already sanitized: sensitive-field
 * exclusion and masking are applied upstream inside the
 * manager; implementations must still never log row contents on
 * failure (safeguard — no secrets in exception messages or logs).
 *
 * Frozen signature set — additive changes only in minors (the public-API decision).
 */
interface AuditStorage
{
    /**
     * Persist one hydrated (unsaved) audit entry.
     */
    public function write(Audit $audit): void;

    /**
     * Persist a set of entries atomically where the driver supports it
     * (batch seam; v1.0 database driver inserts in one transaction).
     *
     * @param  iterable<Audit>  $audits
     */
    public function writeMany(iterable $audits): void;

    /**
     * Hard delete of a user's entries. Returns rows removed.
     */
    public function deleteByUser(int|string $userId, ?string $userType = null): int;

    /**
     * Null/mask identity columns, keep events. Returns rows updated.
     */
    public function anonymizeByUser(int|string $userId, ?string $userType = null): int;
}
