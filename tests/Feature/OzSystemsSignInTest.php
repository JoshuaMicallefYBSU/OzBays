<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OzSystems\Members;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OzSystemsSignInTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];

    private array $accounts = [];

    private ?array $me = null;

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ozsystems.url' => 'https://ozsystems.test', 'ozsystems.client_id' => 'id', 'ozsystems.client_secret' => 'secret',
            'ozsystems.redirect' => 'http://localhost/auth/ozsystems/callback',
        ]);
        Http::fake(fn (Request $request) => match (true) {
            $this->down => Http::response('', 503),
            str_ends_with($request->url(), '/oauth/token') => Http::response(['access_token' => 'token']),
            $request->method() === 'PATCH' => Http::response(['account' => ['settings' => $request['settings']] + $this->account()]),
            str_contains($request->url(), '/api/v1/me') => Http::response(['account' => $this->me, 'server_time' => now()->toIso8601ZuluString()]),
            default => Http::response(['accounts' => $this->accounts, 'next' => null]),
        });

        app(Members::class)->refresh();
    }

    public function test_log_in_goes_to_ozsystems_and_returns_signed_in_to_the_same_page(): void
    {
        $this->me = $this->account(['roles' => ['Developer', 'VATSIM Member'], 'attributes' => ['view feedback'], 'settings' => ['hoppie_usage' => 0]]);

        $response = $this->from('http://localhost/changelog')->get('/auth/sso/login');
        $query = $this->params($response);
        $this->assertStringStartsWith('https://ozsystems.test/oauth/authorize?', $response->headers->get('Location'));
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertArrayNotHasKey('prompt', $query);

        $this->get("/auth/ozsystems/callback?code=abc&state={$query['state']}")->assertRedirect('http://localhost/changelog');

        $user = User::find(1234567);
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Jane P - 1234567', $user->fullName('FLC'));
        $this->assertTrue($user->hasRole('Developer'));
        $this->assertTrue($user->can('view feedback'));
        $this->assertFalse($user->can('manage news'));
        $this->assertSame(0, $user->setting('hoppie_usage', 1));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oauth/token')
            && ($request->data()['code'] ?? null) === 'abc'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);
    }

    public function test_a_page_that_needs_an_account_is_returned_to(): void
    {
        $this->me = $this->account();
        $this->get('/dashboard')->assertRedirect(route('auth.sso.login'));
        $state = $this->params($this->get('/auth/sso/login'))['state'];

        $this->get("/auth/ozsystems/callback?code=abc&state={$state}")->assertRedirect('http://localhost/dashboard');
        $this->get('/dashboard')->assertOk()->assertSee('Jane P - 1234567');
    }

    public function test_the_old_login_address_still_works(): void
    {
        $this->get('/auth/connect/login')->assertRedirectContains('https://ozsystems.test/oauth/authorize');
    }

    public function test_a_callback_nobody_started_is_refused(): void
    {
        $this->me = $this->account();

        $this->get('/auth/ozsystems/callback?code=abc&state=forged')->assertRedirectContains('sso=expired');
        $this->get('/auth/ozsystems/callback?code=abc')->assertRedirectContains('sso=expired');

        $state = $this->params($this->get('/auth/sso/login'))['state'];
        $this->get("/auth/ozsystems/callback?code=abc&state={$state}");
        $this->get('/auth/logout');
        $this->get("/auth/ozsystems/callback?code=abc&state={$state}")->assertRedirectContains('sso=expired');
        $this->assertGuest();
    }

    public function test_nobody_is_sent_to_another_site_afterwards(): void
    {
        $this->me = $this->account();

        foreach (['https://evil.test/x', 'http://localhost.evil.test/x', 'http://localhost/auth/logout'] as $from) {
            $state = $this->params($this->from($from)->get('/auth/sso/login'))['state'];
            $this->get("/auth/ozsystems/callback?code=abc&state={$state}")->assertRedirect('http://localhost');
            $this->get('/auth/logout');
        }
    }

    public function test_guests_are_checked_silently_once(): void
    {
        $query = $this->params($this->get('/changelog?page=2', self::BROWSER));
        $this->assertSame('none', $query['prompt']);

        $this->get("/auth/ozsystems/callback?error=login_required&state={$query['state']}")
            ->assertRedirect('http://localhost/changelog?page=2')->assertSessionMissing('error');
        $this->get('/changelog', self::BROWSER)->assertOk();
    }

    public function test_the_silent_check_signs_in_someone_already_signed_in_to_ozsystems(): void
    {
        $this->me = $this->account();
        $state = $this->params($this->get('/changelog', self::BROWSER))['state'];

        $this->get("/auth/ozsystems/callback?code=abc&state={$state}")
            ->assertRedirect('http://localhost/changelog')->assertSessionMissing('success');

        $this->assertAuthenticated();
    }

    public function test_the_silent_check_leaves_everything_else_alone(): void
    {
        $this->get('/changelog')->assertOk();
        $this->get('/changelog', ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'iframe'])->assertOk();
        $this->get('/changelog?sso=expired', self::BROWSER)->assertOk();
        $this->get('/developers/api')->assertOk();

        $this->travel(13)->minutes();
        $this->get('/changelog', self::BROWSER)->assertOk();
    }

    public function test_the_account_menu_links_to_the_ozsystems_profile(): void
    {
        $this->signIn();

        $this->get('/changelog', self::BROWSER)->assertOk()
            ->assertSee('href="https://ozsystems.test/profile">OzSystems Profile</a>', false);
    }

    public function test_logging_out_is_not_undone_by_the_silent_check(): void
    {
        $this->signIn();

        $this->get('/auth/logout')->assertRedirect('http://localhost')->assertCookie('ozbays_signed_out');
        $this->assertGuest();
        $this->withCookie('ozbays_signed_out', '1')->get('/changelog', self::BROWSER)->assertOk();
    }

    public function test_a_suspended_account_cannot_sign_in(): void
    {
        $this->me = $this->account(['active' => false]);
        $state = $this->params($this->get('/auth/sso/login'))['state'];

        $this->get("/auth/ozsystems/callback?code=abc&state={$state}")->assertSessionHas('error');

        $this->assertGuest();
    }

    public function test_an_outage_while_signing_in_is_explained(): void
    {
        $state = $this->params($this->get('/auth/sso/login'))['state'];
        $this->down = true;

        $this->get("/auth/ozsystems/callback?code=abc&state={$state}")->assertSessionHas('error');

        $this->assertGuest();
    }

    public function test_the_sync_changes_roles_attributes_names_and_settings(): void
    {
        $user = $this->signIn(['roles' => ['OzBays: PAC Maintainer', 'VATSIM Member'], 'attributes' => ['update status'], 'divisions' => ['PAC' => ['update status']]]);
        $this->assertTrue($user->can('update status'));

        $this->travel(1)->minutes();
        $this->accounts = [$this->account([
            'roles' => ['Event Staff', 'VATSIM Member'], 'attributes' => ['manage news'], 'settings' => ['news_general' => 0],
            'name' => ['first' => '1234567', 'short' => '1234567', 'full' => '1234567'],
        ])];
        $this->artisan('ozsystems:sync')->assertSuccessful();

        $user = User::find(1234567);
        $this->assertSame(['Event Staff', 'VATSIM Member'], $user->roleNames());
        $this->assertSame('Event Staff', $user->highestRole()->name);
        $this->assertTrue($user->can('manage news'));
        $this->assertFalse($user->can('update status'));
        $this->assertSame('1234567', $user->fullName('FLC'));
        $this->assertSame(0, $user->setting('news_general', 1));
    }

    public function test_nothing_about_a_person_is_stored_in_the_database(): void
    {
        $this->accounts = [$this->account(['roles' => ['Lead Developer', 'VATSIM Member'], 'attributes' => ['manage news']])];
        $this->signIn();
        $this->get('/dashboard')->assertOk();
        $this->artisan('ozsystems:sync')->assertSuccessful();

        foreach (['users', 'user_preferences', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }

    public function test_the_old_tables_are_neither_read_nor_changed(): void
    {
        DB::table('users')->insert(['id' => 7654321, 'fname' => 'Old', 'lname' => 'Account', 'email' => 'old@example.com']);
        DB::table('model_has_roles')->insert(['role_id' => Role::findOrCreate('Lead Developer')->id, 'model_type' => User::class, 'model_id' => 7654321]);
        $before = DB::table('role_has_permissions')->count();

        $this->accounts = [$this->account()];
        $this->artisan('ozsystems:sync')->assertSuccessful();

        $this->assertNull(User::find(7654321));
        $this->assertSame('old@example.com', DB::table('users')->where('id', 7654321)->value('email'));
        $this->assertSame(1, DB::table('model_has_roles')->count());
        $this->assertSame($before, DB::table('role_has_permissions')->count());
    }

    public function test_accounts_cannot_be_queried_or_changed_here(): void
    {
        $user = $this->signIn();

        $this->assertThrows(fn () => $user->save(), LogicException::class);
        $this->assertThrows(fn () => User::where('id', 1)->get(), LogicException::class);
    }

    public function test_the_copy_is_encrypted_and_expires(): void
    {
        $this->accounts = [$this->account()];
        $this->artisan('ozsystems:sync')->assertSuccessful();

        $this->assertIsString(Cache::get('ozsystems:members'));
        $this->assertStringNotContainsString('Jane', Cache::get('ozsystems:members'));

        $this->down = true;
        $this->travel(23)->hours();
        $this->freshMembers();
        $this->assertNotNull(User::find(1234567));

        $this->travel(61)->minutes();
        $this->freshMembers();
        $this->assertNull(User::find(1234567));
        $this->assertFalse(app(Members::class)->available());
    }

    public function test_a_lost_copy_is_fetched_again_by_itself(): void
    {
        $this->accounts = [$this->account()];
        Cache::flush();
        $this->freshMembers();

        $this->assertSame('Jane P', User::find(1234567)?->fullName('FL'));
    }

    public function test_an_unreadable_copy_is_ignored(): void
    {
        Cache::put('ozsystems:members', 'tampered');
        $this->down = true;
        $this->freshMembers();

        $this->assertNull(User::find(1234567));
        $this->get('/changelog')->assertOk();
    }

    public function test_an_outage_is_only_tried_once_a_minute(): void
    {
        Cache::flush();
        $this->down = true;

        foreach (range(1, 3) as $page) {
            $this->freshMembers();
            $this->get('/changelog')->assertOk();
        }

        Http::assertSentCount(3); // two from setUp's sync, then one attempt
    }

    public function test_the_copy_is_refreshed_after_a_page_if_the_scheduler_is_behind(): void
    {
        $this->travel(6)->minutes();
        $this->accounts = [$this->account()];

        $this->get('/changelog')->assertOk();

        $this->assertNotNull(User::find(1234567));
    }

    public function test_someone_who_signs_in_during_a_sync_is_not_lost(): void
    {
        $this->signIn();
        $this->accounts = [];

        app(Members::class)->refresh(); // read before they existed

        $this->assertNotNull(User::find(1234567));
    }

    public function test_suspended_and_removed_accounts_are_signed_out(): void
    {
        foreach ([[$this->account(['active' => false, 'attributes' => []])], []] as $accounts) {
            $this->travel(1)->minutes();
            $this->signIn(['attributes' => ['manage news']]);
            $this->get('/dashboard')->assertOk();
            $this->travel(1)->minutes();
            $this->accounts = $accounts;
            $this->artisan('ozsystems:sync')->assertSuccessful();

            auth()->forgetGuards();
            $this->get('/dashboard')->assertRedirect(route('auth.sso.login'));
            $this->get('/auth/sso/login')->assertRedirect('http://localhost')->assertSessionHas('error');
            $this->assertGuest();
            $this->assertFalse((bool) User::find(1234567)?->can('manage news'));
        }
    }

    public function test_sign_out_everywhere_ends_the_session(): void
    {
        $this->signIn();
        $this->travel(1)->minutes();
        $this->accounts = [$this->account(['sessions_valid_from' => now()->toIso8601ZuluString()])];
        $this->artisan('ozsystems:sync');

        auth()->forgetGuards();
        $this->get('/dashboard')->assertRedirect('http://localhost');
        $this->assertGuest();
    }

    public function test_sessions_from_before_ozsystems_have_to_sign_in_again(): void
    {
        $user = $this->signIn();

        $this->withSession(['ozsystems_signed_in_at' => null])->actingAs($user)->get('/dashboard')->assertRedirect('http://localhost');
    }

    public function test_a_sync_that_would_remove_too_many_people_stops(): void
    {
        $this->accounts = array_map(fn ($cid) => $this->account(['cid' => $cid]), range(1, 11));
        $this->artisan('ozsystems:sync')->assertSuccessful();
        $this->accounts = [];

        $this->artisan('ozsystems:sync')->assertFailed();
        $this->assertCount(11, app(Members::class)->active());

        $this->artisan('ozsystems:sync', ['--force' => true])->assertSuccessful();
        $this->assertCount(0, app(Members::class)->active());
    }

    public function test_staff_attributes_stop_when_the_sync_has_not_worked_for_half_an_hour(): void
    {
        $user = $this->signIn(['attributes' => ['manage news']]);
        $this->assertTrue($user->can('manage news'));

        $this->down = true;
        $this->travel(31)->minutes();
        $this->artisan('ozsystems:sync')->assertFailed();

        $this->assertFalse(User::find(1234567)->can('manage news'));
        $this->get('/dashboard')->assertOk();

        $this->down = false;
        $this->accounts = [$this->account(['attributes' => ['manage news']])];
        $this->artisan('ozsystems:sync')->assertSuccessful();
        $this->assertTrue(User::find(1234567)->can('manage news'));
    }

    public function test_ozbays_settings_are_saved_in_ozsystems_and_count_straight_away(): void
    {
        $this->signIn(['settings' => ['hoppie_usage' => 1]]);
        $this->get('/dashboard/my-settings')->assertOk()->assertSee('Hoppie')->assertSee('https://ozsystems.test/profile');

        $this->put('/dashboard/my-settings', ['hoppie_usage' => 0])->assertRedirect('/dashboard/my-settings')->assertSessionHas('success');

        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && $request->url() === 'https://ozsystems.test/api/v1/accounts/1234567/settings'
            && $request->data() === ['settings' => ['hoppie_usage' => 0]]);
        $this->assertSame(0, User::find(1234567)->setting('hoppie_usage', 1));
    }

    public function test_settings_are_not_changed_when_ozsystems_is_down(): void
    {
        $this->signIn(['settings' => ['hoppie_usage' => 1]]);
        $this->down = true;

        $this->from('/dashboard/my-settings')->put('/dashboard/my-settings', ['hoppie_usage' => 0])->assertRedirect('/dashboard/my-settings')->assertSessionHas('error');

        $this->assertSame(1, User::find(1234567)->setting('hoppie_usage', 1));
    }

    public function test_discord_is_managed_in_ozsystems(): void
    {
        $this->signIn();

        $this->get('/dashboard/discord')->assertRedirect('https://ozsystems.test/profile#discord');
    }

    public function test_the_privacy_policy_is_on_ozsystems(): void
    {
        $this->get('/policy/privacy')->assertRedirect('https://ozsystems.test/policy/privacy');
    }

    /** As a new request or job would see it. */
    private function freshMembers(): void
    {
        app()->forgetScopedInstances();
    }

    private function signIn(array $changes = []): User
    {
        $this->me = $this->account($changes);
        $state = $this->params($this->get('/auth/sso/login'))['state'];
        $this->get("/auth/ozsystems/callback?code=abc&state={$state}");

        return User::find(1234567);
    }

    private function account(array $changes = []): array
    {
        return array_merge([
            'cid' => 1234567, 'active' => true,
            'name' => ['first' => 'Jane', 'short' => 'Jane P', 'full' => 'Jane P - 1234567'],
            'avatar_url' => null, 'roles' => ['VATSIM Member'], 'attributes' => [], 'settings' => [], 'sessions_valid_from' => null,
        ], $changes);
    }

    private function params($response): array
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query;
    }
}
