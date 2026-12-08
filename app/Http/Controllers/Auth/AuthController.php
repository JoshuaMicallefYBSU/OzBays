<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureOzSystemsSession;
use App\Http\Middleware\SilentSignIn;
use App\Services\OzSystems\Members;
use App\Services\OzSystems\OzSystemsClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Signing in through OzSystems. Anyone not signed in there is taken on to VATSIM by OzSystems, then sent back here.
 */
class AuthController extends Controller
{
    private const PENDING = 'ozsystems_pending';

    public function __construct(private OzSystemsClient $ozsystems) {}

    /** The Log in button, and anyone opening a page that needs an account. */
    public function login(Request $request): RedirectResponse
    {
        $return = $request->session()->pull('url.intended') ?? url()->previous(route('home'));

        return $this->redirectToOzSystems($request, $return);
    }

    public function redirectToOzSystems(Request $request, string $return, bool $silent = false): RedirectResponse
    {
        if (! OzSystemsClient::connected()) {
            return redirect()->route('home')->with('error', 'Logging in is not available right now.');
        }

        $state = Str::random(40);
        $verifier = Str::random(64);

        // A few at once, for people with several tabs open
        $pending = array_slice($request->session()->get(self::PENDING, []), -4, null, true);
        $pending[$state] = ['verifier' => $verifier, 'return' => $this->safeReturn($request, $return), 'silent' => $silent];
        $request->session()->put(self::PENDING, $pending);

        return redirect()->away($this->ozsystems->authorizeUrl($state, $verifier, $silent));
    }

    public function callback(Request $request, Members $members): RedirectResponse
    {
        $state = (string) $request->query('state');
        $pending = $request->session()->get(self::PENDING, []);
        $started = $pending[$state] ?? null;

        if ($started === null) {
            return redirect()->route('home', ['sso' => 'expired']);
        }

        unset($pending[$state]);
        $request->session()->put(self::PENDING, $pending);

        if (! $request->filled('code')) {
            $response = redirect()->to($started['return']);

            return $started['silent'] ? $response : $response->with('error', 'Logging in was cancelled. Please try again.');
        }

        try {
            $signIn = $this->ozsystems->signIn((string) $request->query('code'), $started['verifier']);
        } catch (RuntimeException $e) {
            report($e->getPrevious() ?? $e);

            return redirect()->to($started['return'])->with('error', $e->getMessage());
        }

        $user = $members->signedIn($signIn['account']);

        if (! $user->active) {
            return redirect()->route('home')->with('error', 'Your account has been suspended.');
        }

        // Not remembered: OzSystems does that, and signs them back in here on their next visit
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(EnsureOzSystemsSession::SIGNED_IN_AT, Carbon::parse($signIn['server_time'])->getTimestamp());

        $response = redirect()->to($started['return'])->withCookie(Cookie::forget(SilentSignIn::SIGNED_OUT_COOKIE));

        return $started['silent'] ? $response : $response->with('success', "Welcome back, {$user->fullName('F')}!");
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')
            ->withCookie(cookie(SilentSignIn::SIGNED_OUT_COOKIE, '1', 60 * 24 * 30))
            ->with('success', 'You have been signed out of OzBays.');
    }

    /** Only ever back to OzBays itself, and never to the login pages. */
    private function safeReturn(Request $request, string $return): string
    {
        $here = $request->getSchemeAndHttpHost();
        $same = $return === $here || str_starts_with($return, $here.'/');

        return $same && ! str_starts_with($return, $here.'/auth/') ? $return : route('home');
    }
}
