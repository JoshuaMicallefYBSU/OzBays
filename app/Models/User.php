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
            'division_list' => $account['divisions'] ?? [],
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
        if (in_array($attribute, config('divisions.attributes'), true)) {
            return $this->divisionsFor($attribute) !== [];
        }

        return in_array($attribute, $this->ability_list, true) && ! app(Members::class)->isStale();
    }

    /** The same, for an airport (or anything else) in this division. */
    public function holdsIn(string $attribute, ?string $division): bool
    {
        return in_array($division, $this->divisionsFor($attribute), true);
    }

    /** @return array<int, string> where they have an attribute that is limited by division */
    public function divisionsFor(string $attribute): array
    {
        if (app(Members::class)->isStale()) {
            return [];
        }

        return array_values(array_filter(
            array_keys(config('divisions.names')),
            fn (string $division) => in_array($attribute, $this->division_list[$division] ?? [], true),
        ));
    }

    public function isDeveloper(): bool
    {
        return in_array('listed as developer', $this->ability_list, true);
    }

    /** On the team page, so has no need to apply to join. Says nothing about what they can do. */
    public function isOnTeam(): bool
    {
        return $this->isDeveloper() || in_array('listed as data team', $this->ability_list, true);
    }

    /** Their OzBays roles (named "OzBays: ..." in OzSystems), or their most senior role if they have none. */
    public function teamTitle(): string
    {
        $roles = array_filter($this->role_list, fn (string $role) => str_starts_with($role, 'OzBays: '));

        return $this->isDeveloper() || $roles === []
            ? $this->highestRole()->name
            : implode(', ', array_map(fn (string $role) => substr($role, strlen('OzBays: ')), $roles));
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
