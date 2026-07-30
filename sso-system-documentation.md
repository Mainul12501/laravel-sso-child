# Custom Laravel SSO System — Full Documentation

**Architecture:** One Identity Provider ("Parent"), many Service Providers ("Child sites")
**Auth model:** Custom Authorization-Code-style flow (OAuth2-inspired, self-hosted)
**Parent stack:** Laravel + Jetstream (Fortify/Livewire or Inertia)
**Child stack:** Laravel (no local auth package needed)
**Transport:** GuzzleHttp for server-to-server API calls

---

## Table of Contents

1. [Glossary of Terms](#1-glossary-of-terms)
2. [System Overview & Architecture](#2-system-overview--architecture)
3. [Full Authentication Flow (Sequence)](#3-full-authentication-flow-sequence)
4. [PARENT SITE — Full Plan](#4-parent-site--full-plan)
5. [CHILD SITE — Full Plan](#5-child-site--full-plan)
6. [Role & Permission Management](#6-role--permission-management)
7. [Single Logout (SLO)](#7-single-logout-slo)
8. [Security Checklist](#8-security-checklist)
9. [Build Order / Rollout Plan](#9-build-order--rollout-plan)
10. [Parent Site — Implementation Status](#10-parent-site--implementation-status)

---

## 1. Glossary of Terms

| Term | Meaning |
|---|---|
| **Parent site / IdP (Identity Provider)** | The single Laravel app holding real user accounts, passwords, and Jetstream auth UI. This is the *only* place a password ever exists. |
| **Child site / SP (Service Provider)** | Any Laravel app that wants users to log in *without* having its own password system. It trusts the parent to vouch for identity. |
| **client_id** | A public identifier for a registered child site, similar to an OAuth "app ID." Not secret — sent in browser redirect URLs. |
| **client_secret** | A private key known only to the parent and that specific child site's server. Used to authenticate server-to-server calls. Never exposed to the browser. |
| **redirect_uri** | The URL on the child site that the parent redirects back to after login. Must be pre-registered ("whitelisted") to prevent attackers from redirecting stolen codes to their own server. |
| **Authorization Code (auth code)** | A short-lived, single-use random string the parent generates after successful login. Passed via URL to the child site. It proves "this browser just authenticated as user X" without exposing any user data yet. |
| **Access Token** | A secret string issued *after* the code exchange, used for follow-up API calls (fetching fresh profile data, revoking session, etc.) without repeating the login flow. |
| **state parameter** | A random value the child site generates before redirecting to parent, and checks again when the parent redirects back. Prevents CSRF attacks on the login flow (an attacker tricking a victim into linking their attacker-controlled session). |
| **Shadow user record** | A local `users` row on the child site that mirrors basic identity info (`parent_user_id`, name, email) but holds **no password**. It exists so Laravel's normal `Auth::login()` / session / middleware machinery works unchanged. |
| **Token exchange** | The server-to-server API call where the child site trades a one-time auth code for actual user data + access token. This never happens in the browser — it's a direct HTTPS call from child server to parent server. |
| **Single Logout (SLO)** | Logging out of the parent also invalidates sessions on all child sites the user was active on, instead of leaving "ghost" logged-in sessions elsewhere. |
| **Global roles** | Roles/flags that are meaningful across *all* sites (e.g. `super_admin`, `subscription_tier`). Owned and issued by the parent. |
| **Local roles/permissions** | Roles meaningful only within one child site (e.g. `shop_manager` on Child A). Owned and fully managed by that child site alone. |

---

## 2. System Overview & Architecture

### 2.1 Why this pattern (not "just share the sessions table")

Sharing a database/session table across apps is fragile (tight coupling, same Laravel version/cookie domain requirements, no clear API boundary). Instead, this system treats the parent as a **mini identity API**, similar to "Login with Google," but self-hosted. Each child site stays fully independent — different codebase, different DB, potentially different servers/domains — connected only through:

- One redirect for login (browser-facing)
- One HTTPS POST for token exchange (server-facing)
- Optional periodic re-sync / logout webhook calls

### 2.2 High-level diagram

```
                       ┌─────────────────────────────┐
                       │         PARENT SITE          │
                       │  (Laravel + Jetstream)       │
                       │                              │
                       │  - users (real accounts)     │
                       │  - sso_clients               │
                       │  - sso_auth_codes            │
                       │  - sso_tokens                │
                       │  - sso_active_sessions        │
                       └───────────┬─────────────────┘
                                   │
                 (1) browser redirect for login
                 (2) auth code returned via redirect
                 (3) server-to-server token exchange (Guzzle)
                                   │
        ┌──────────────────────────┼──────────────────────────┐
        │                          │                          │
┌───────▼────────┐        ┌────────▼───────┐         ┌────────▼───────┐
│  CHILD SITE A   │        │  CHILD SITE B   │         │  CHILD SITE C   │
│  (Laravel)      │        │  (Laravel)      │         │  (Laravel)      │
│  - shadow users │        │  - shadow users │         │  - shadow users │
│  - local roles  │        │  - local roles  │         │  - local roles  │
└─────────────────┘        └─────────────────┘         └─────────────────┘
```

### 2.3 Division of responsibility

| Concern | Owner |
|---|---|
| Passwords, 2FA, email verification, password reset | **Parent only** (Jetstream) |
| Login UI | **Parent only** |
| Issuing/validating auth codes & tokens | **Parent** |
| Local session management on each site | **Each site individually** (Laravel default) |
| Role/permission logic | **Each child site individually** (except optional global flags) |
| User's canonical name/email | **Parent** (source of truth, synced down) |

---

## 3. Full Authentication Flow (Sequence)

```
User                Child Site               Parent Site
 │                       │                         │
 │ 1. Visit /dashboard   │                         │
 │──────────────────────>│                         │
 │                       │ 2. Not authenticated    │
 │                       │    → redirect to        │
 │                       │    parent /sso/authorize │
 │                       │    with client_id,       │
 │                       │    redirect_uri, state   │
 │<──────────────────────│                         │
 │ 3. Follows redirect                              │
 │──────────────────────────────────────────────────>│
 │                                                   │ 4. Not logged in?
 │                                                   │    Show Jetstream
 │                                                   │    login form
 │ 5. Enters credentials                             │
 │──────────────────────────────────────────────────>│
 │                                                   │ 6. Validates via
 │                                                   │    Jetstream/Fortify
 │                                                   │ 7. Generates one-time
 │                                                   │    auth code
 │                                                   │ 8. Redirect to
 │                                                   │    redirect_uri?code=..&state=..
 │<──────────────────────────────────────────────────│
 │ 9. Browser hits child's /sso/callback             │
 │──────────────────────>│                         │
 │                       │ 10. Verify state matches │
 │                       │ 11. POST /api/sso/token  │
 │                       │     (code, client_id,    │
 │                       │      client_secret)      │
 │                       │────────────────────────>│
 │                       │                         │ 12. Validate code:
 │                       │                         │     not expired, not used,
 │                       │                         │     matches client_id
 │                       │                         │ 13. Mark code used
 │                       │                         │ 14. Return user data
 │                       │                         │     + access_token
 │                       │<────────────────────────│
 │                       │ 15. Create/update local  │
 │                       │     shadow user          │
 │                       │ 16. Auth::login($user)   │
 │                       │ 17. Redirect to          │
 │                       │     /dashboard           │
 │<──────────────────────│                         │
 │ Logged in on Child Site                          │
```

**Key point:** Steps 1–9 happen entirely in the browser via redirects (nothing secret is exposed — the auth code alone is useless without the `client_secret`). Steps 10–14 happen strictly server-to-server, invisible to the browser and to the user.

---

## 4. PARENT SITE — Full Plan

### 4.1 Context & responsibilities

The parent is the **single source of truth for identity**. It:
- Owns the only real `users` table with passwords.
- Runs Jetstream for registration, login, password reset, 2FA, email verification.
- Maintains a registry of trusted child sites (`sso_clients`).
- Issues one-time auth codes after successful login.
- Exposes a small internal API for child sites to exchange codes for user data.
- Optionally issues/refreshes access tokens and handles logout fan-out.

### 4.2 Database schema

#### `users` (Jetstream default — extend as needed)
Standard Jetstream columns (`name`, `email`, `password`, `two_factor_secret`, etc.) plus any global fields you want to expose to child sites, e.g.:
```
subscription_tier   string, nullable
is_super_admin      boolean, default false
```

#### `sso_clients` — registered child sites
```php
Schema::create('sso_clients', function (Blueprint $table) {
    $table->id();
    $table->string('name');                  // e.g. "Shop Child Site"
    $table->string('client_id')->unique();    // public identifier
    $table->string('client_secret');          // hashed, never returned in plaintext after creation
    $table->json('redirect_uris');            // whitelist of allowed callback URLs
    $table->boolean('is_active')->default(true);
    $table->timestamps();
});
```
**Logic:** Every child site must have exactly one row here before it can use the system. `redirect_uris` is a JSON array because a child might have multiple valid callback URLs (e.g. staging + production, or multiple sub-paths).

#### `sso_auth_codes` — one-time login codes
```php
Schema::create('sso_auth_codes', function (Blueprint $table) {
    $table->id();
    $table->string('code', 64)->unique()->index();
    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
    $table->string('client_id');              // which child requested it
    $table->string('redirect_uri');           // must match at exchange time
    $table->timestamp('expires_at');
    $table->timestamp('used_at')->nullable(); // set once consumed — prevents replay
    $table->timestamps();
});
```
**Logic:** This is the most security-critical table. A code is valid only if: not expired (`expires_at > now()`), not already used (`used_at IS NULL`), and the `client_id` + `redirect_uri` presented at exchange time match what was originally requested.

#### `sso_tokens` — access tokens for follow-up API calls
```php
Schema::create('sso_tokens', function (Blueprint $table) {
    $table->id();
    $table->string('token', 80)->unique()->index(); // store hashed in production
    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
    $table->string('client_id');
    $table->timestamp('expires_at');
    $table->timestamp('revoked_at')->nullable();
    $table->timestamps();
});
```
**Logic:** Issued alongside the initial user payload during code exchange. Lets a child site later call `/api/sso/user` to re-verify a session or pull fresh profile data without forcing the user through the browser flow again.

#### `sso_active_sessions` — tracks where a user is logged in (for SLO)
```php
Schema::create('sso_active_sessions', function (Blueprint $table) {
    $table->id();
    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
    $table->string('client_id');
    $table->timestamps();
});
```
**Logic:** One row per (user, child site) the user has actively logged into. Used when the user logs out of the parent to know which child sites need a logout webhook call.

### 4.3 Models

```php
class SsoClient extends Model
{
    protected $fillable = ['name', 'client_id', 'client_secret', 'redirect_uris', 'is_active'];
    protected $casts = ['redirect_uris' => 'array', 'is_active' => 'boolean'];

    public function authCodes()
    {
        return $this->hasMany(SsoAuthCode::class, 'client_id', 'client_id');
    }
}
```

```php
class SsoAuthCode extends Model
{
    protected $fillable = ['code', 'user_id', 'client_id', 'redirect_uri', 'expires_at', 'used_at'];
    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime'];

    public function isValid(): bool
    {
        return is_null($this->used_at) && $this->expires_at->isFuture();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
```

```php
class SsoToken extends Model
{
    protected $fillable = ['token', 'user_id', 'client_id', 'expires_at', 'revoked_at'];
    protected $casts = ['expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function isValid(): bool
    {
        return is_null($this->revoked_at) && $this->expires_at->isFuture();
    }
}
```

### 4.4 Routes

```php
// routes/web.php — browser-facing
Route::middleware('auth')->get('/sso/authorize', [SsoAuthorizeController::class, 'authorize']);

// routes/api.php — server-to-server only, no session/cookie auth
Route::post('/api/sso/token', [SsoApiController::class, 'exchangeCode']);
Route::middleware('sso.token')->post('/api/sso/user', [SsoApiController::class, 'currentUser']);
Route::post('/api/sso/logout', [SsoApiController::class, 'logout']);
```

### 4.5 Controller logic — `SsoAuthorizeController`

**Purpose:** Handles the browser-facing `/sso/authorize` step (step 3–8 in the sequence diagram).

```php
class SsoAuthorizeController extends Controller
{
    public function authorize(Request $request)
    {
        $request->validate([
            'client_id' => 'required|string',
            'redirect_uri' => 'required|url',
            'state' => 'required|string',
        ]);

        $client = SsoClient::where('client_id', $request->client_id)
            ->where('is_active', true)
            ->firstOrFail();

        abort_unless(
            in_array($request->redirect_uri, $client->redirect_uris, true),
            403,
            'redirect_uri not whitelisted for this client'
        );

        // auth middleware already guarantees the user is logged in here
        $code = Str::random(64);

        SsoAuthCode::create([
            'code' => $code,
            'user_id' => auth()->id(),
            'client_id' => $client->client_id,
            'redirect_uri' => $request->redirect_uri,
            'expires_at' => now()->addSeconds(60),
        ]);

        // track for SLO
        SsoActiveSession::firstOrCreate([
            'user_id' => auth()->id(),
            'client_id' => $client->client_id,
        ]);

        return redirect()->away(
            $request->redirect_uri . '?' . http_build_query([
                'code' => $code,
                'state' => $request->state,
            ])
        );
    }
}
```

**Important nuance:** Because the route uses `auth` middleware, unauthenticated users hit Jetstream's login redirect automatically. You need to preserve the SSO intent across that redirect — do this via an event listener (see 4.6).

### 4.6 Preserving intent through Jetstream login

Since `/sso/authorize` requires `auth`, an unauthenticated visit triggers Laravel's normal "redirect to login" behavior, losing the query string. Fix with a session-based approach:

```php
// In a middleware or the authorize() method, BEFORE the auth-required check:
Route::get('/sso/authorize', function (Request $request) {
    if (!auth()->check()) {
        session(['sso_intent' => $request->only('client_id', 'redirect_uri', 'state')]);
        return redirect()->route('login');
    }
    return app(SsoAuthorizeController::class)->authorize($request);
});
```

Then listen for successful login:

```php
// app/Listeners/ResumeSsoIntent.php
class ResumeSsoIntent
{
    public function handle(Login $event)
    {
        if ($intent = session('sso_intent')) {
            session()->forget('sso_intent');
            session()->flash('resume_sso', $intent); // read by a redirect-after-login step
        }
    }
}
```
Register in `EventServiceProvider`:
```php
protected $listen = [
    Login::class => [ResumeSsoIntent::class],
];
```
Then in your post-login redirect logic (Fortify's `LoginResponse` override, or Jetstream's redirect-after-login hook), check for `resume_sso` in the flashed session data and redirect to `/sso/authorize` with those params re-attached instead of the default dashboard.

### 4.7 Controller logic — `SsoApiController`

**Purpose:** Server-to-server endpoints. These must **never** rely on cookies/sessions — only `client_id` + `client_secret` (or bearer token) authenticate the caller.

```php
class SsoApiController extends Controller
{
    public function exchangeCode(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'client_id' => 'required|string',
            'client_secret' => 'required|string',
        ]);

        $client = SsoClient::where('client_id', $request->client_id)
            ->where('is_active', true)
            ->firstOrFail();

        abort_unless(
            Hash::check($request->client_secret, $client->client_secret),
            401,
            'Invalid client credentials'
        );

        $authCode = SsoAuthCode::where('code', $request->code)
            ->where('client_id', $request->client_id)
            ->firstOrFail();

        abort_unless($authCode->isValid(), 401, 'Auth code invalid or expired');

        $authCode->update(['used_at' => now()]); // one-time use enforced here

        $user = $authCode->user;

        $accessToken = Str::random(80);
        SsoToken::create([
            'token' => hash('sha256', $accessToken), // store hash, return plaintext once
            'user_id' => $user->id,
            'client_id' => $client->client_id,
            'expires_at' => now()->addDays(30),
        ]);

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'global_roles' => $user->is_super_admin ? ['super_admin'] : [],
                'subscription_tier' => $user->subscription_tier,
            ],
            'access_token' => $accessToken,
        ]);
    }

    public function currentUser(Request $request)
    {
        // resolved by 'sso.token' middleware, see below
        $user = $request->attributes->get('sso_user');
        return response()->json(['user' => $user]);
    }

    public function logout(Request $request)
    {
        $request->validate(['access_token' => 'required|string']);

        $hashed = hash('sha256', $request->access_token);
        $token = SsoToken::where('token', $hashed)->firstOrFail();
        $token->update(['revoked_at' => now()]);

        return response()->json(['status' => 'revoked']);
    }
}
```

### 4.8 `sso.token` middleware (validates Bearer access tokens on API calls)

```php
class ValidateSsoToken
{
    public function handle($request, Closure $next)
    {
        $token = $request->bearerToken();
        abort_if(!$token, 401);

        $hashed = hash('sha256', $token);
        $record = SsoToken::where('token', $hashed)->first();

        abort_if(!$record || !$record->isValid(), 401, 'Invalid or expired token');

        $request->attributes->set('sso_user', $record->user);
        return $next($request);
    }
}
```

### 4.9 Provisioning a new child site (admin task)

Two ways to provision a client:

**A. Admin UI (primary)** — `/admin/sso-clients`

A full CRUD screen (`App\Http\Controllers\Admin\SsoClientController`) lets an operator:
- Create a client (name, `client_id`, one-or-more `redirect_uris`, active toggle)
- Edit name / redirect URIs / active status (`client_id` is immutable after creation)
- Regenerate the secret (the old secret stops working immediately)
- Delete a client

The plaintext secret is shown exactly once — in a persistent, non-auto-dismissing alert with a copy button — on both creation and regeneration. It cannot be retrieved again afterward.

**B. Artisan command (CLI / scripting)**

```bash
php artisan sso:client:create
```
Prompts for client name, `client_id`, and comma-separated redirect URIs; prints the plaintext secret once. Useful for scripted provisioning or environments without admin-panel access.

Both paths hash the secret the same way (`hash('sha256', $plainSecret)`), so a client created via either method behaves identically.

---

## 5. CHILD SITE — Full Plan

### 5.1 Context & responsibilities

The child site trusts the parent completely for identity but manages everything else locally:
- No password column, no Jetstream/Breeze — Laravel's native `Auth::login()` / session guard is used, just populated differently.
- Maintains a "shadow" `users` table keyed by `parent_user_id`.
- Fully owns its own roles/permissions (see Section 6).
- Talks to the parent only via the `SsoService` (Guzzle) class.

### 5.2 Database schema

```php
Schema::create('users', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('parent_user_id')->unique(); // maps to parent's users.id
    $table->string('name');
    $table->string('email')->index();
    $table->text('sso_access_token')->nullable();  // encrypted at rest
    $table->timestamp('token_expires_at')->nullable();
    $table->json('global_roles')->nullable();       // synced read-only from parent
    $table->string('subscription_tier')->nullable();
    $table->timestamp('last_synced_at')->nullable();
    $table->timestamps();
});
```
**Logic:** No `password` field at all — this table can never be used to log in via a local form, which is exactly the point. `global_roles`/`subscription_tier` are refreshed from the parent payload on every login (or periodic job) but never modified locally.

### 5.3 Model

```php
class User extends Authenticatable
{
    use HasRoles; // Spatie — see Section 6

    protected $fillable = [
        'parent_user_id', 'name', 'email',
        'sso_access_token', 'token_expires_at',
        'global_roles', 'subscription_tier', 'last_synced_at',
    ];

    protected $casts = [
        'global_roles' => 'array',
        'token_expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    protected $hidden = ['sso_access_token'];
}
```

### 5.4 Config

`config/services.php`:
```php
'sso' => [
    'url' => env('SSO_PARENT_URL'),
    'client_id' => env('SSO_CLIENT_ID'),
    'client_secret' => env('SSO_CLIENT_SECRET'),
    'redirect_uri' => env('SSO_REDIRECT_URI'),
],
```

`.env`:
```
SSO_PARENT_URL=https://parent.example.com
SSO_CLIENT_ID=shop_child
SSO_CLIENT_SECRET=xxxxx   # the plaintext secret shown once during provisioning
SSO_REDIRECT_URI=https://shop.example.com/sso/callback
```

### 5.5 `SsoService` — the only thing that talks to the parent

```php
class SsoService
{
    protected \GuzzleHttp\Client $client;

    public function __construct()
    {
        $this->client = new \GuzzleHttp\Client([
            'base_uri' => config('services.sso.url'),
            'timeout' => 5,
        ]);
    }

    public function loginUrl(string $state): string
    {
        return rtrim(config('services.sso.url'), '/') . '/sso/authorize?' . http_build_query([
            'client_id' => config('services.sso.client_id'),
            'redirect_uri' => config('services.sso.redirect_uri'),
            'state' => $state,
        ]);
    }

    public function exchangeCode(string $code): array
    {
        $response = $this->client->post('/api/sso/token', [
            'json' => [
                'code' => $code,
                'client_id' => config('services.sso.client_id'),
                'client_secret' => config('services.sso.client_secret'),
            ],
        ]);

        return json_decode($response->getBody()->getContents(), true);
    }

    public function fetchFreshUser(string $accessToken): array
    {
        $response = $this->client->post('/api/sso/user', [
            'headers' => ['Authorization' => "Bearer {$accessToken}"],
        ]);

        return json_decode($response->getBody()->getContents(), true);
    }

    public function revokeToken(string $accessToken): void
    {
        $this->client->post('/api/sso/logout', [
            'json' => ['access_token' => $accessToken],
        ]);
    }
}
```

### 5.6 Routes & controller

```php
// routes/web.php
Route::get('/login', [SsoLoginController::class, 'redirectToParent'])->name('login');
Route::get('/sso/callback', [SsoLoginController::class, 'handleCallback']);
Route::post('/logout', [SsoLoginController::class, 'logout'])->name('logout')->middleware('auth');
```

```php
class SsoLoginController extends Controller
{
    public function __construct(protected SsoService $sso) {}

    public function redirectToParent(Request $request)
    {
        $state = Str::random(40);
        session(['sso_state' => $state, 'sso_intended' => url()->previous()]);

        return redirect()->away($this->sso->loginUrl($state));
    }

    public function handleCallback(Request $request)
    {
        $request->validate(['code' => 'required', 'state' => 'required']);

        abort_unless(
            hash_equals(session('sso_state', ''), $request->state),
            403,
            'Invalid state — possible CSRF attempt'
        );
        session()->forget('sso_state');

        $data = $this->sso->exchangeCode($request->code);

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

        if (!$user->roles()->exists()) {
            $user->assignRole('member'); // local default role, first login only
        }

        Auth::login($user, remember: true);

        return redirect()->intended(session()->pull('sso_intended', '/dashboard'));
    }

    public function logout(Request $request)
    {
        if ($token = $request->user()->sso_access_token) {
            try {
                $this->sso->revokeToken(decrypt($token));
            } catch (\Throwable $e) {
                report($e); // don't block local logout if parent call fails
            }
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
```

### 5.7 Middleware

No custom middleware needed for basic auth — Laravel's built-in `auth` middleware works unchanged, since `Auth::login($user)` populates the standard session guard exactly as a normal login would:

```php
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', ...);
});
```

The only behavioral change: instead of redirecting unauthenticated users to a local login form, `route('login')` now points to `SsoLoginController::redirectToParent`, which immediately bounces to the parent.

### 5.8 Handling child-site downtime / token refresh (optional hardening)

- If `/api/sso/token` call fails (network error, parent down), show a clear "authentication service unavailable" page rather than a generic 500 — this endpoint is a single point of failure across all child sites.
- Use `last_synced_at` to periodically re-fetch fresh identity data via `fetchFreshUser()` (e.g. once every 24h during a request, via a scheduled job, or lazily on next login) so subscription/global-role changes propagate without waiting for a full re-login.

---

## 6. Role & Permission Management

### 6.1 Principle: identity is centralized, authorization is local

| Layer | Owner | Examples |
|---|---|---|
| Global roles/flags | Parent, synced read-only | `super_admin`, `subscription_tier` |
| Local roles/permissions | Each child, fully independent | `editor`, `shop_manager`, `content_reviewer` |

### 6.2 Local roles — Spatie `laravel-permission` per child site

Install independently on every child (each has its own DB, so this is fully decoupled):
```bash
composer require spatie/laravel-permission
php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider"
php artisan migrate
```

This adds (locally, per child site): `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions`.

`User` model uses `HasRoles` (shown in 5.3). Standard usage:
```php
Route::middleware(['auth', 'role:editor'])->group(function () {
    Route::get('/admin/posts', ...);
});
```

An admin on **that specific child site** manages who has which local role via a normal Laravel admin panel/seeder — completely independent of the parent and of any other child site.

### 6.3 Global roles/flags — issued by parent, consumed read-only by child

Parent stores these directly on its `users` table (or a dedicated pivot for more complex cases) and includes them in every token-exchange/user-sync payload:
```json
{
  "user": {
    "id": 1, "name": "...", "email": "...",
    "global_roles": ["super_admin"],
    "subscription_tier": "pro"
  }
}
```

Child site stores this as a **read-only synced field** (`global_roles` json column) — never edited locally, only overwritten by the next sync from the parent. Apply as an override layer on top of local roles:

```php
Gate::before(function ($user, $ability) {
    if (in_array('super_admin', $user->global_roles ?? [])) {
        return true; // bypasses all local permission checks
    }
});
```

### 6.4 Sync rules (avoid conflicts)

- **Never** let a sync operation touch Spatie's local `model_has_roles` table — only `global_roles`/`subscription_tier` columns get refreshed.
- Only re-sync `global_roles` on: login, explicit re-fetch (`fetchFreshUser()`), or a scheduled job — not on every single request (adds latency + load on parent).
- If instant propagation is required (e.g., a subscription cancellation must lock out access immediately), add a **webhook** from parent → child on that specific event, rather than polling.

---

## 7. Single Logout (SLO)

### 7.1 Why it's needed

Without it, logging out of the parent leaves the user still "logged in" on every child site (their local session cookie remains valid until it expires naturally). SLO closes that gap.

### 7.2 Flow

1. User clicks logout on the **parent** site (or on any child, which should also trigger parent-side logout).
2. Parent looks up `sso_active_sessions` for that `user_id` → gets list of `client_id`s the user is active on.
3. Parent calls a logout webhook on each child (`POST {child_redirect_base}/sso/webhook/logout` with a signed payload, or the child polls its own token validity).
4. Each child site invalidates its local session for that user and revokes the stored `sso_access_token`.
5. Parent clears its own session + the `sso_active_sessions` rows.

### 7.3 Simpler alternative (no webhooks)

If real-time cross-site logout isn't critical, rely on **short-lived local sessions** on each child site (e.g. re-validate against `/api/sso/user` once every N hours) — the child session naturally expires soon after the parent one does, without needing a webhook infrastructure. Choose this if child sites are low-security-sensitivity (e.g. blogs, marketing dashboards); use full webhook SLO for anything handling payments or sensitive data.

---

## 8. Security Checklist

- [ ] All traffic over HTTPS only — enforce via middleware (`URL::forceScheme('https')` or web-server-level redirect).
- [ ] `client_secret` stored **hashed** (bcrypt) in `sso_clients`; plaintext shown to the developer exactly once at provisioning time.
- [ ] Auth codes: single-use (`used_at` check), short expiry (30–60s), bound to both `client_id` and `redirect_uri`.
- [ ] `redirect_uri` strictly validated against a per-client whitelist — the single most important defense against code-theft/open-redirect attacks.
- [ ] `state` parameter generated by the child, verified on callback with `hash_equals()` (timing-safe comparison) — prevents CSRF on the login flow.
- [ ] Access tokens stored **hashed** (`sha256`) server-side on parent; plaintext only ever sent once during code exchange, over HTTPS, never logged.
- [ ] Rate-limit `/sso/authorize`, `/api/sso/token`, `/api/sso/logout` (Laravel's `throttle` middleware).
- [ ] `/api/sso/*` routes excluded from CSRF middleware (they're server-to-server, not browser-session-based) but must still validate `client_id` + `client_secret` on every call.
- [ ] Consider signing the user payload as a JWT (`firebase/php-jwt`) as a later optimization — lets child sites verify token authenticity offline without a DB round-trip, at the cost of harder instant revocation.
- [ ] Log all failed token-exchange attempts (wrong secret, expired code, reused code) for monitoring/alerting.
- [ ] Never expose `client_secret` or raw access tokens in logs, error pages, or API responses beyond their single intended use.

---

## 9. Build Order / Rollout Plan

1. **Parent:** Install Jetstream, run base migrations, log in with a test account.
2. **Parent:** Add `sso_clients`, `sso_auth_codes`, `sso_tokens`, `sso_active_sessions` migrations + models.
3. **Parent:** Provision one test client manually via `tinker` (per 4.9) — note the plaintext secret.
4. **Parent:** Build `/sso/authorize` route/controller + the login-intent-preservation listener (4.6).
5. **Parent:** Build `/api/sso/token` endpoint + `sso.token` middleware.
6. **Child:** Scaffold a fresh Laravel app, no auth starter kit. Add `users` migration (5.2) and `User` model (5.3).
7. **Child:** Add `SsoService`, `.env` config, `/login` + `/sso/callback` routes/controller.
8. **Test the full round trip** end-to-end with one child site: login → redirect → callback → session created.
9. **Add hardening:** `state` verification, `redirect_uri` whitelist enforcement, rate limiting, HTTPS enforcement.
10. **Add Spatie `laravel-permission`** to the child, assign default role on first login, build a local admin panel for role management.
11. **Add SLO** (webhook or short-session-expiry approach) and token refresh/re-sync logic.
12. **Repeat steps 6–10** for each additional child site — each is just a new `sso_clients` row on the parent + a fresh `.env` block on the new child, no changes to existing sites required.

---

## 10. Parent Site — Implementation Status

*(as of 2026-07-30, this repository)*

### Implemented
- All four SSO tables, models, controllers, and middleware described in Section 4.
- `GET /sso/authorize`, `POST /api/sso/token`, `POST /api/sso/user`, `POST /api/sso/logout` — all live.
- Login-intent preservation through Fortify (Section 4.6) via `SsoLoginResponse` bound to `LoginResponseContract`.
- Rate limiting (`throttle:sso`, 30/min/IP) on all three browser/API entry points, including `/api/sso/logout`.
- Failure logging on `/api/sso/token`: every rejected exchange is logged with `client_id`, IP, a reason category (`invalid_client`, `invalid_secret`, `unknown_code`, `reused_code`, `expired_code`, `redirect_uri_mismatch`), and a truncated code identifier — never the raw secret, token, or full code.
- **Admin CRUD for `sso_clients`** at `/admin/sso-clients` (`App\Http\Controllers\Admin\SsoClientController`) — create, edit (name / redirect_uris / active status), delete, and a dedicated "regenerate secret" action. `client_id` is immutable after creation.
- `php artisan sso:client:create` remains available as a CLI alternative; both provisioning paths are interchangeable (see 4.9).
- Feature test suite (`tests/Feature/Sso/`) covering the authorize flow, token exchange (including every rejection reason), bearer-token lookup, logout (including idempotent re-revoke), and the full login-resume round trip.

### Known deviations from this document (intentional, not yet resolved)
- `client_secret` and `sso_tokens.token` are hashed with `hash('sha256', ...)`, not `Hash::make()`/bcrypt as shown in the sample code in Sections 4.2/4.7. This is self-consistent (verification uses the same algorithm on both ends) but differs from the bcrypt example above.
- API responses are flat JSON (e.g. `{"user": {...}, "access_token": "..."}`, errors as `{"error": "..."}`) rather than a `{"data": {...}}` / `{"message": "..."}` envelope. Left alone deliberately for now — revisit before building a real child site against this API, since its `SsoService` must match whatever shape is final.

### Not yet built
- No child site exists in this workspace yet (Section 5 is still just a plan).
- No admin visibility into `sso_auth_codes` / `sso_tokens` / `sso_active_sessions` (debugging still requires direct DB/tinker access).
- Single Logout, webhook or otherwise (Section 7), is not implemented — matches the "simple mode" phase-1 decision.
