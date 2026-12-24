<?php

namespace App\Models;

use App\Services\OzSystems\Members;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use LogicException;

/**
 * Someone with an OzSystems account, as OzSystems describes them. Read only, and not in the database: see
 * App\Services\OzSystems\Members. It is a model only so that its notifications and flight can be related to it.
 */
class User extends Authenticatable
{
    use Notifiable;

    /** The id is the VATSIM CID. */
    public $incrementing = false;

    /** @param array<string, mixed> $account */
    public static function fromAccount(array $account): self
    {
        $user = new self;
        $user->exists = true;
        $user->setRawAttributes([
            'id' => (int) $account['cid'],
            'active' => (bool) $account['active'],
            'names' => $account['name'],
            'avatar_url' => $account['avatar_url'] ?? null,
            'role_list' => $account['roles'] ?? [],
            'ability_list' => $account['attributes'] ?? [],
            'setting_list' => $account['settings'] ?? [],
            'sessions_valid_from' => $account['sessions_valid_from'] ?? null,
        ], true);

        return $user;
    }

    public static function find($cid): ?self
    {
        return is_numeric($cid) ? app(Members::class)->find((int) $cid) : null;
    }

    public function fresh($with = []): ?self
    {
        return self::find($this->id);
    }

    /** Their name as they chose to show it: 'FLC' with their CID, 'FL' without, 'F' first name only. */
    public function fullName($format): ?string
    {
        return $this->names[['FLC' => 'full', 'FL' => 'short', 'F' => 'first'][$format] ?? ''] ?? null;
    }

    public function discordAvatarUrl(): ?string
    {
        return $this->avatar_url;
    }

    /** @return array<int, string> most senior first */
    public function roleNames(): array
    {
        return $this->role_list;
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->role_list, true);
    }

    /** @param array<int, string> $roles */
    public function hasAnyRole(array $roles): bool
    {
        return array_intersect($roles, $this->role_list) !== [];
    }

    public function highestRole(): object
    {
        return (object) ['name' => $this->role_list[0] ?? 'VATSIM Member'];
    }

    /** Attributes are only trusted while OzSystems can be read. Used by the gate - call can() instead. */
    public function holds(string $attribute): bool
    {
        return in_array($attribute, $this->ability_list, true) && ! app(Members::class)->isStale();
    }

    public function setting(string $name, int $default): int
    {
        return (int) ($this->setting_list[$name] ?? $default);
    }

    public function isFlying()
    {
        return $this->hasOne(Flights::class, 'cid', 'id')->withDefault();
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('Accounts are changed in OzSystems, not OzBays.');
    }

    protected function newBaseQueryBuilder()
    {
        throw new LogicException('Accounts are not in the OzBays database. Use App\Services\OzSystems\Members.');
    }
}
