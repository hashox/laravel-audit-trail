<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Fixture second authenticatable model for multi-guard actor resolution
 * (QA "same numeric user ID under web and admin
 * guards"). Backs the `admin` auth guard defined in AuditContextTest —
 * separate provider (`admin_users`) and table so a User and an Admin can
 * share numeric ids and stay distinguishable via user_type + guard.
 *
 * Password/remember-token fields exist so display-field capture (name/email
 * only) can be proven to skip secret attributes (adjacency); values
 * used in tests are placeholders only.
 */
class Admin extends Authenticatable
{
    /** @var list<string> */
    protected $table = 'admin_users';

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
}
