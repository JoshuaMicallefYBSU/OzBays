<?php

namespace App\Services\OzSystems;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;

/** Finds the signed-in member for Laravel. Signing in itself only ever happens through OzSystems. */
class MemberProvider implements UserProvider
{
    public function retrieveById($identifier): ?Authenticatable
    {
        $user = app(Members::class)->find((int) $identifier);

        return $user?->active ? $user : null;
    }

    public function retrieveByToken($identifier, $token): ?Authenticatable
    {
        return null;
    }

    public function updateRememberToken(Authenticatable $user, $token): void {}

    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        return null;
    }

    public function validateCredentials(Authenticatable $user, array $credentials): bool
    {
        return false;
    }

    public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false): void {}
}
