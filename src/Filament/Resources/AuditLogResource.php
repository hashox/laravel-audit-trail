<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Filament\Resources;

use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\Section;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Hashox\AuditTrail\Filament\Pages\AuditLogs;
use Hashox\AuditTrail\Filament\Pages\ViewAuditLog;
use Hashox\AuditTrail\Models\Audit;
use Hashox\AuditTrail\Support\AuditGate;
use Hashox\AuditTrail\Support\AuditPresenter;
use Hashox\AuditTrail\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament resource for audit-log detail and diff views.
 *
 * READ-ONLY by construction: create/update/delete are hard-denied through
 * AuditLogPolicy. The list table, detail infolist and diff section all
 * delegate to the same package seams the Blade dashboard uses:
 *
 * - Authorization: AuditGate (abilities)
 * - Tenant isolation: TenantContext::scope (the API-and-tenant decision)
 * - Masking: Audit::displayOldValues()/displayNewValues()/diffView()
 *
 * - Formatting: AuditPresenter statics
 *
 * No future restore, approval or analytics feature is implied.
 *
 * @internal Implementation detail (src/Filament/*): replaceable in
 * any release.
 */
class AuditLogResource extends Resource
{
    protected static ?string $model = Audit::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Audit Log';

    protected static ?string $recordTitleAttribute = 'event';

    protected static ?int $navigationSort = 100;

    // ------------------------------------------------------------------
    // Authorization (same seams as the Blade dashboard)
    // ------------------------------------------------------------------

    public static function canViewAny(): bool
    {
        return app(AuditGate::class)->permits('view', auth()->user());
    }

    public static function canView(Model $record): bool
    {
        $gate = app(AuditGate::class);
        $user = auth()->user();

        if (! $gate->permits('view', $user) || ! $gate->permits('view_detail', $user)) {
            return false;
        }

        // Tenant isolation: cross-tenant record is invisible (the API-and-tenant decision).
        return app(TenantContext::class)->recordVisible($record->tenant_id);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    // ------------------------------------------------------------------
    // Query (tenant-scoped)
    // ------------------------------------------------------------------

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        // Compose the tenant isolation predicate (the API-and-tenant decision "the one
        // rule"): no-op while tenancy is off, otherwise ANDs the scope.
        $tenants = app(TenantContext::class);

        if ($tenants->enabled()) {
            $tenant = $tenants->resolveCurrent();

            if ($tenant !== null) {
                $query->where(function (Builder $q) use ($tenant, $tenants): void {
                    $q->where($tenants->column(), $tenant);

                    if ($tenants->includeNull()) {
                        $q->orWhereNull($tenants->column());
                    }
                });
            } else {
                // Null-scope caller while isolation is on: fail closed.
                $query->whereRaw('1 = 0');
            }
        }

        return $query;
    }

    // ------------------------------------------------------------------
    // Table (list view)
    // ------------------------------------------------------------------

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label(__('audit-trail::messages.id'))
                    ->sortable(),

                TextColumn::make('event')
                    ->label(__('audit-trail::messages.action'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'created' => 'success',
                        'updated' => 'warning',
                        'deleted' => 'danger',
                        default => 'gray',
                    })
                    ->searchable(),

                TextColumn::make('auditable_type')
                    ->label(__('audit-trail::messages.model'))
                    ->formatStateUsing(fn (string $state): string => class_basename($state))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('auditable_id')
                    ->label(__('audit-trail::messages.record'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('user_name')
                    ->label(__('audit-trail::messages.user'))
                    ->searchable()
                    ->sortable()
                    ->placeholder(__('audit-trail::messages.guest')),

                TextColumn::make('ip_address')
                    ->label(__('audit-trail::messages.ip_address'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label(__('audit-trail::messages.date'))
                    ->dateTime()
                    ->sortable()
                    ->defaultSort('desc'),
            ])
            ->filters([
                SelectFilter::make('event')
                    ->label(__('audit-trail::messages.event'))
                    ->options([
                        'created' => __('audit-trail::messages.created'),
                        'updated' => __('audit-trail::messages.updated'),
                        'deleted' => __('audit-trail::messages.deleted'),
                    ]),

                Filter::make('created_at')
                    ->label(__('audit-trail::messages.date'))
                    ->form([
                        \Filament\Forms\Components\DatePicker::make('created_from')
                            ->label(__('audit-trail::messages.from_date')),
                        \Filament\Forms\Components\DatePicker::make('created_until')
                            ->label(__('audit-trail::messages.to_date')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['created_from'] ?? null, fn (Builder $q, $date) => $q->where('created_at', '>=', $date))
                            ->when($data['created_until'] ?? null, fn (Builder $q, $date) => $q->where('created_at', '<=', $date . ' 23:59:59'));
                    }),
            ])
            ->actions([
                \Filament\Tables\Actions\ViewAction::make(),
            ])
            ->defaultSort('created_at', 'desc')
            ->paginated([25, 50, 100]);
    }

    // ------------------------------------------------------------------
    // Infolist (detail + diff view)
    // ------------------------------------------------------------------

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Section::make(__('audit-trail::messages.event_summary'))
                    ->schema([
                        TextEntry::make('id')
                            ->label(__('audit-trail::messages.id')),
                        TextEntry::make('event')
                            ->label(__('audit-trail::messages.action'))
                            ->badge()
                            ->color(fn (string $state): string => match ($state) {
                                'created' => 'success',
                                'updated' => 'warning',
                                'deleted' => 'danger',
                                default => 'gray',
                            }),
                        TextEntry::make('auditable_type')
                            ->label(__('audit-trail::messages.model'))
                            ->formatStateUsing(fn (string $state): string => class_basename($state)),
                        TextEntry::make('auditable_id')
                            ->label(__('audit-trail::messages.record')),
                        TextEntry::make('created_at')
                            ->label(__('audit-trail::messages.date'))
                            ->dateTime(),
                    ])
                    ->columns(3),

                Section::make(__('audit-trail::messages.user_information'))
                    ->schema([
                        TextEntry::make('user_name')
                            ->label(__('audit-trail::messages.user'))
                            ->placeholder(__('audit-trail::messages.guest')),
                        TextEntry::make('user_email')
                            ->label(__('audit-trail::messages.email'))
                            ->placeholder(__('audit-trail::messages.unknown')),
                        TextEntry::make('user_type')
                            ->label(__('audit-trail::messages.user_type'))
                            ->formatStateUsing(fn (?string $state): string => $state ? class_basename($state) : __('audit-trail::messages.unknown')),
                        TextEntry::make('guard')
                            ->label(__('audit-trail::messages.guard'))
                            ->placeholder(__('audit-trail::messages.unknown')),
                    ])
                    ->columns(2),

                Section::make(__('audit-trail::messages.request_information'))
                    ->schema([
                        TextEntry::make('ip_address')
                            ->label(__('audit-trail::messages.ip_address'))
                            ->placeholder(__('audit-trail::messages.unknown')),
                        TextEntry::make('url')
                            ->label(__('audit-trail::messages.url'))
                            ->placeholder(__('audit-trail::messages.unknown'))
                            ->copyable(),
                        TextEntry::make('method')
                            ->label(__('audit-trail::messages.http_method'))
                            ->placeholder(__('audit-trail::messages.unknown')),
                        TextEntry::make('source')
                            ->label(__('audit-trail::messages.source'))
                            ->placeholder(__('audit-trail::messages.unknown')),
                        TextEntry::make('user_agent')
                            ->label(__('audit-trail::messages.user_agent'))
                            ->placeholder(__('audit-trail::messages.unknown'))
                            ->columnSpanFull(),
                    ])
                    ->columns(2),

                Section::make(__('audit-trail::messages.diff'))
                    ->schema([
                        KeyValueEntry::make('diff_data')
                            ->label(__('audit-trail::messages.changed_fields'))
                            ->getStateUsing(function (Audit $record): array {
                                $diff = $record->diffView();
                                $rows = [];

                                foreach ($diff as $field => $values) {
                                    $kind = AuditPresenter::classify($values['old'], $values['new']);
                                    $rows[$field] = sprintf(
                                        '%s → %s (%s)',
                                        AuditPresenter::format($values['old']),
                                        AuditPresenter::format($values['new']),
                                        __('audit-trail::messages.' . $kind),
                                    );
                                }

                                return $rows;
                            })
                            ->columnSpanFull(),
                    ])
                    ->visible(fn (Audit $record): bool => $record->changed_fields !== null && $record->changed_fields !== []),

                Section::make(__('audit-trail::messages.values'))
                    ->schema([
                        KeyValueEntry::make('old_values')
                            ->label(__('audit-trail::messages.old_value'))
                            ->getStateUsing(fn (Audit $record): array => $record->displayOldValues() ?? [])
                            ->columnSpanFull(),
                        KeyValueEntry::make('new_values')
                            ->label(__('audit-trail::messages.new_value'))
                            ->getStateUsing(fn (Audit $record): array => $record->displayNewValues() ?? [])
                            ->columnSpanFull(),
                    ])
                    ->visible(fn (Audit $record): bool => ($record->old_values !== null && $record->old_values !== []) || ($record->new_values !== null && $record->new_values !== [])),

                Section::make(__('audit-trail::messages.metadata'))
                    ->schema([
                        KeyValueEntry::make('metadata')
                            ->getStateUsing(fn (Audit $record): array => $record->displayMetadata() ?? [])
                            ->columnSpanFull(),
                    ])
                    ->visible(fn (Audit $record): bool => $record->metadata !== null && $record->metadata !== []),
            ]);
    }

    // ------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------

    public static function getPages(): array
    {
        return [
            'index' => AuditLogs::route('/'),
            'view' => ViewAuditLog::route('/{record}'),
        ];
    }
}
