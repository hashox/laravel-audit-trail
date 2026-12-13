<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Filament\Pages;

use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;
use Hashox\AuditTrail\Filament\Resources\AuditLogResource;

/**
 * Filament list page for the audit-log resource.
 *
 * Authorization, tenant scoping and masking are inherited from the Resource's
 * query/ability seams — this page adds no independent data path.
 */
class AuditLogs extends ListRecords
{
    protected static string $resource = AuditLogResource::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    public function getTitle(): string
    {
        return __('audit-trail::messages.audit_log');
    }
}

/**
 * Filament detail/diff page for a single audit-log record.
 *
 * Bounded decision: defined alongside AuditLogs in one file because the
 * Filament page-resolution flow always loads this class through
 * AuditLogResource::getPages() AFTER AuditLogs is autoloaded (left-to-right
 * array evaluation), so PSR-4 independent discovery is never needed.
 */
class ViewAuditLog extends ViewRecord
{
    protected static string $resource = AuditLogResource::class;
}
