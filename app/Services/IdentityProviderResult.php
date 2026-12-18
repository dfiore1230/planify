<?php

namespace App\Services;

use App\Models\User;

final readonly class IdentityProviderResult
{
    public function __construct(
        public User $user,
        public bool $created
    ) {
    }
}
