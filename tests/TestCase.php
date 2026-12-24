<?php

namespace Tests;

use App\Models\User;
use App\Services\OzSystems\Members;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** What each role can do in OzBays, as OzSystems would send it. */
    private const ROLE_ATTRIBUTES = [
        'Lead Developer' => [
            'approve changes', 'update status', 'view data', 'import airports', 'delete airports', 'review applications',
            'view feedback', 'view assignment logs', 'view page access', 'manage news', 'send notifications',
        ],
        'Developer' => ['import airports', 'view feedback', 'view assignment logs', 'view page access', 'manage news', 'send notifications'],
        'Maintainer' => ['approve changes', 'update status', 'view data', 'review applications'],
        'Contributor' => ['view data'],
    ];

    /** Someone with an OzSystems account. */
    protected function member(int $cid, string $role = 'VATSIM Member', array $settings = [], ?array $attributes = null): User
    {
        return app(Members::class)->signedIn([
            'cid' => $cid,
            'active' => true,
            'name' => ['first' => 'Test', 'short' => "Test User{$cid}", 'full' => "Test User{$cid} - {$cid}"],
            'avatar_url' => null,
            'roles' => array_values(array_unique([$role, 'VATSIM Member'])),
            'attributes' => $attributes ?? self::ROLE_ATTRIBUTES[$role] ?? [],
            'settings' => $settings + ['hoppie_usage' => 1, 'news_notifications' => 1],
            'sessions_valid_from' => null,
        ]);
    }
}
