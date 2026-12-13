<?php

declare(strict_types=1);

namespace Hashox\AuditTrail\Data;

/**
 * Immutable actor snapshot returned by {@see \Hashox\AuditTrail\Contracts\UserResolver}
 * (Public; the public-API decision: the DTO gains nullable fields only).
 *
 * Scalars by construction (the queue decision): safe to carry into queue payloads and
 * straight into the `user_*`/`guard` columns without ever serializing
 * an Eloquent model. Only the fields the configuration allows are populated —
 * name/email stay null unless `user.display_fields` names them;
 * no secret-bearing attribute (password hashes, tokens) is ever carried here.
 *
 * Guest and system actors have NO AuditUser: their explicit
 * labels are attached separately by the context resolver and never invent a
 * user record (`user_id`/`user_type` stay null).
 */
final readonly class AuditUser
{
    public function __construct(
        public int|string $id,
        public string $type,          // morph class name
        public ?string $name = null,  // null unless display tracking enabled
        public ?string $email = null, // subject to masking rules
        // Additive minor: guard the actor was resolved from
        // (`guard` column) — null for custom resolvers that do
        // not report one.
        public ?string $guard = null,
    ) {}
}
