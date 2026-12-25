<?php

namespace Tests;

use App\Models\User;
use App\Services\DiscordClient;
use App\Services\OzSystems\Members;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Concerns\FakeDiscordClient;

abstract class TestCase extends BaseTestCase
{
    /** What each role can do in OzBays, as OzSystems would send it. */
    private const ROLE_ATTRIBUTES = [
        'Lead Developer' => [
            'approve changes', 'update status', 'view data', 'import airports', 'delete airports', 'review applications',
            'view feedback', 'view assignment logs', 'view page access', 'manage news', 'send notifications',
            'listed as developer', 'listed as data team',
        ],
        'Developer' => [
            'view data', 'import airports', 'view feedback', 'view assignment logs', 'view page access', 'manage news',
            'send notifications', 'listed as developer',
        ],
        'OzBays: PAC Maintainer' => ['approve changes', 'update status', 'view data', 'import airports', 'review applications', 'listed as data team'],
        'OzBays: US Maintainer' => ['approve changes', 'update status', 'view data', 'import airports', 'review applications', 'listed as data team'],
        'OzBays: PAC Contributor' => ['view data', 'listed as data team'],
        'OzBays: US Contributor' => ['view data', 'listed as data team'],
    ];

    /** Where each role can do it. Any other role is everywhere. */
    private const ROLE_DIVISIONS = [
        'OzBays: PAC Maintainer' => ['PAC'],
        'OzBays: PAC Contributor' => ['PAC'],
        'OzBays: US Maintainer' => ['USA'],
        'OzBays: US Contributor' => ['USA'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Tests never post to the real Discord, and what they report isn't remembered between runs
        $this->app->instance(DiscordClient::class, new FakeDiscordClient);
        config(['cache.stores.file' => ['driver' => 'array']]);
    }

    /**
     * Someone with an OzSystems account.
     *
     * @param  array<int, string>  $alsoRoles
     */
    protected function member(int $cid, string $role = 'VATSIM Member', array $settings = [], ?array $attributes = null, array $alsoRoles = []): User
    {
        $all = [];
        $divisions = [];
        foreach ([$role, ...$alsoRoles] as $name) {
            $held = $attributes ?? self::ROLE_ATTRIBUTES[$name] ?? [];
            $all = array_values(array_unique([...$all, ...$held]));
            foreach (self::ROLE_DIVISIONS[$name] ?? array_keys(config('divisions.names')) as $division) {
                $divisions[$division] = [...$divisions[$division] ?? [], ...array_values(array_intersect($held, config('divisions.attributes')))];
            }
        }

        return app(Members::class)->signedIn([
            'cid' => $cid,
            'active' => true,
            'name' => ['first' => 'Test', 'short' => "Test User{$cid}", 'full' => "Test User{$cid} - {$cid}"],
            'avatar_url' => null,
            'roles' => array_values(array_unique([$role, ...$alsoRoles, 'VATSIM Member'])),
            'attributes' => $all,
            'divisions' => $divisions,
            'settings' => $settings + ['hoppie_usage' => 1, 'news_general' => 1],
            'sessions_valid_from' => null,
        ]);
    }
}
