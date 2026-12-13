<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fixture authenticatable user for the harness.
 *
 * Backs the default `web` guard (tests/TestCase.php sets
 * auth.providers.users.model), so authenticated scenarios use
 * `actingAsUser()` / `actingAs()` and guest scenarios simply stay
 * unauthenticated (`asGuest()` guard). Password column exists so
 * hidden-field / secret-masking tests have a
 * realistic model surface; values used in tests are placeholders only.
 *
 * Table is Laravel's `users`, created by the Testbench framework
 * migrations loaded in the base TestCase.
 */
class User extends Authenticatable
{
    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    /** @return HasMany<Article, User> */
    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }
}
