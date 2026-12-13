<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Fixtures\Models;

use Hashox\AuditTrail\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Soft-deleting harness fixture (owner decision 2026-12-12, deletion
 * rollback).
 *
 * {@see Article} deliberately does NOT use SoftDeletes, which is exactly why
 * this second fixture exists: the rollback surface has to distinguish a
 * deletion that can be undone from one that cannot, and the frozen
 * guard (`test_entries_without_a_captured_version_are_refused`) depends on
 * Article staying hard-deleting. Both shapes must therefore be testable side
 * by side.
 *
 * Uses the {@see Auditable} trait so `initializeAuditable()` self-registers
 * the class with the package registry: a real soft delete then produces a
 * genuine `deleted` entry through the observer, rather than a hand-seeded one,
 * and the per-instance `disableAuditing()` switch the rollback relies on is
 * present (it is trait-only).
 *
 * Table comes from tests/Fixtures/database/migrations.
 */
class SoftNote extends Model
{
    use Auditable;
    use SoftDeletes;

    /** @var string */
    protected $table = 'soft_notes';

    /** @var list<string> */
    protected $fillable = [
        'title',
        'body',
    ];
}
