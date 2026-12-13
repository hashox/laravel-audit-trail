<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fixture model for the harness.
 *
 * Stands in for a consumer's auditable business model (spec examples use
 * posts/articles). Intentionally NOT using an `Auditable` trait yet — capture
 * wiring is a later; the harness only needs persisted, relatable,
 * diff-able attributes (title/body change on update for old/new value tests).
 *
 * Table comes from tests/Fixtures/database/migrations.
 */
class Article extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'title',
        'body',
        'status',
    ];

    /** @return BelongsTo<User, Article> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
