<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SsoService;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class SsoLoginController extends Controller
{
    public function __construct(protected SsoService $sso) {}

    /**
     * Begin the SSO flow by redirecting the browser to the parent's authorize endpoint.
     */
    public function redirectToParent(Request $request)
    {
        $state = Str::random(40);

        session([
            'sso_state' => $state,
            'sso_intended' => url()->previous(),
        ]);

        return redirect()->away($this->sso->loginUrl($state));
    }

    /**
     * Handle the parent's redirect back with an auth code, exchange it, and log the user in.
     */
    public function handleCallback(Request $request)
    {
        // This is an external browser redirect from the parent, not a form post,
        // so validate manually and always respond 422 rather than the framework's
        // default "redirect back" behavior for non-JSON requests.
        abort_if(! $request->filled('code') || ! $request->filled('state'), 422);

        abort_unless(
            hash_equals(session('sso_state', ''), $request->string('state')->toString()),
            403,
            'Invalid state — possible CSRF attempt.'
        );

        session()->forget('sso_state');

        try {
            $data = $this->sso->exchangeCode($request->string('code')->toString());
        } catch (GuzzleException $e) {
            report($e);

            return response()->view('errors.sso-unavailable', status: 503);
        }

        $user = User::updateOrCreate(
            ['parent_user_id' => $data['user']['id']],
            [
                'name' => $data['user']['name'],
                'email' => $data['user']['email'],
                'global_roles' => $data['user']['global_roles'] ?? [],
                'subscription_tier' => $data['user']['subscription_tier'] ?? null,
                'sso_access_token' => encrypt($data['access_token']),
                'token_expires_at' => now()->addDays(30),
                'last_synced_at' => now(),
            ]
        );

        if (! $user->roles()->exists()) {
            $user->assignRole('member');
        }

        Auth::login($user, remember: true);

        $request->session()->regenerate();

        return redirect()->to(session()->pull('sso_intended') ?: '/dashboard');
    }

    /**
     * Revoke the parent-issued token (best effort) and clear the local session.
     */
    public function logout(Request $request)
    {
        if ($token = $request->user()->sso_access_token) {
            try {
                $this->sso->revokeToken(decrypt($token));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
