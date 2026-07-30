# Agentic Implementation Spec: Child Site

## 1. Purpose

This file converts `sso-system-documentation.md` into an implementation-ready specification for each **child** Laravel application, which acts as a Service Provider (SP).

This spec is written so an AI coding agent can implement a child site with minimal ambiguity.

---

## 2. Fixed Decisions

- Framework: Laravel child app without Jetstream/Breeze local login.
- Identity source of truth: parent site only.
- Local auth mechanism: normal Laravel session guard via `Auth::login($user)`.
- Child local users: shadow users only, keyed by `parent_user_id`.
- Parent communication layer: one `SsoService` using Guzzle.
- Child login route: `/login`
- Child callback route: `/sso/callback`
- Child logout route: `POST /logout`
- Child initial local role assignment: assign `member` on first login if no local role exists.
- Child sync strategy for phase 1: sync parent data on login only.
- Child SLO strategy for phase 1: no webhook listener, no remote fan-out logic.

---

## 3. Scope

Each child site must implement:

- shadow user storage
- redirect-to-parent login flow
- callback state verification
- server-to-server code exchange with parent
- shadow user create or update
- standard Laravel session login
- local logout with parent token revocation attempt
- optional local authorization using Spatie permissions

This spec does **not** require, in phase 1:

- local password login
- local registration
- webhook-based cross-site logout
- periodic background re-sync jobs

---

## 4. Required Configuration

Add to `config/services.php`:

```php
'sso' => [
    'url' => env('SSO_PARENT_URL'),
    'client_id' => env('SSO_CLIENT_ID'),
    'client_secret' => env('SSO_CLIENT_SECRET'),
    'redirect_uri' => env('SSO_REDIRECT_URI'),
],
```

Required `.env` keys:

```dotenv
SSO_PARENT_URL=https://parent.example.com
SSO_CLIENT_ID=shop_child
SSO_CLIENT_SECRET=plain_text_secret_from_parent
SSO_REDIRECT_URI=https://child.example.com/sso/callback
```

Rules:

- `SSO_REDIRECT_URI` must exactly match one of the URIs provisioned on the parent.
- child code must not derive callback URL dynamically in phase 1.
- child code must always send `redirect_uri` during token exchange.

---

## 5. Required Database Objects

## 5.1 `users` Table Contract

The child site uses a local `users` table without password-based auth.

Required columns:

- `id`
- `parent_user_id` unsigned big integer unique
- `name` string
- `email` string indexed
- `sso_access_token` nullable text
- `token_expires_at` nullable timestamp
- `global_roles` nullable json
- `subscription_tier` nullable string
- `last_synced_at` nullable timestamp
- timestamps

Rules:

- no local password-based login path should be used
- `sso_access_token` stores encrypted plaintext token returned by parent
- `global_roles` is read-only from parent sync

If the existing Laravel migration already created a password column, one of these approaches must be chosen explicitly:

- keep the column nullable and unused
- or remove it in a follow-up migration

For phase 1, either is acceptable as long as no local password login is exposed.

---

## 6. Required Files

An agent implementing this spec should create or update these child-side files:

- `config/services.php`
- `database/migrations/*_create_or_update_users_table_for_sso.php`
- `app/Models/User.php`
- `app/Services/SsoService.php`
- `app/Http/Controllers/SsoLoginController.php`
- `routes/web.php`

If local roles are required:

- Spatie permission package setup files
- any child-specific admin/seeder logic for default roles

---

## 7. Route Contracts

## 7.1 `GET /login`

Purpose:

- begin SSO flow by redirecting browser to parent authorize endpoint

Behavior:

1. generate random `state`
2. store it in session as `sso_state`
3. store intended URL in session as `sso_intended`
4. redirect to parent `GET /sso/authorize`

Important rule:

- do not render a local login form in phase 1

## 7.2 `GET /sso/callback`

Purpose:

- validate callback
- exchange auth code with parent
- create or update local shadow user
- start local Laravel session

Required query params:

- `code`
- `state`

Behavior:

1. validate both query params exist
2. compare callback `state` against session `sso_state` using `hash_equals`
3. if mismatch, reject with `403`
4. clear `sso_state`
5. call parent `/api/sso/token`
6. pass:
- `code`
- `client_id`
- `client_secret`
- `redirect_uri`
7. receive user payload and access token
8. `updateOrCreate()` local user by `parent_user_id`
9. store encrypted access token locally
10. set `last_synced_at`
11. assign local `member` role only if user has no local role records yet
12. call `Auth::login($user, remember: true)`
13. redirect to stored intended URL or fallback `/dashboard`

## 7.3 `POST /logout`

Purpose:

- revoke parent-issued token if possible
- clear child local session

Behavior:

1. if logged-in user has stored encrypted access token:
2. decrypt token
3. call parent `POST /api/sso/logout`
4. ignore remote failure after logging/reporting it
5. call `Auth::logout()`
6. invalidate session
7. regenerate CSRF token
8. redirect to `/`

---

## 8. Parent API Contracts the Child Must Assume

The child implementation must expect the parent to support these exact contracts.

## 8.1 Token Exchange

Endpoint:

```text
POST {SSO_PARENT_URL}/api/sso/token
```

Request JSON:

```json
{
  "code": "string",
  "client_id": "string",
  "client_secret": "string",
  "redirect_uri": "https://child.example.com/sso/callback"
}
```

Success response:

```json
{
  "data": {
    "user": {
      "id": 123,
      "name": "Jane Example",
      "email": "jane@example.com",
      "global_roles": ["super_admin"],
      "subscription_tier": "pro"
    },
    "access_token": "plain_text_token_here",
    "token_type": "Bearer",
    "expires_at": "2026-08-28T12:00:00Z"
  }
}
```

Child parsing rule:

- the child should parse from `data.user` and `data.access_token`

## 8.2 Current User Lookup

Endpoint:

```text
POST {SSO_PARENT_URL}/api/sso/user
```

Headers:

```text
Authorization: Bearer {plain_text_access_token}
```

Success response:

```json
{
  "data": {
    "user": {
      "id": 123,
      "name": "Jane Example",
      "email": "jane@example.com",
      "global_roles": ["super_admin"],
      "subscription_tier": "pro"
    }
  }
}
```

## 8.3 Token Revocation

Endpoint:

```text
POST {SSO_PARENT_URL}/api/sso/logout
```

Request JSON:

```json
{
  "access_token": "plain_text_token_here"
}
```

Success response:

```json
{
  "data": {
    "status": "revoked"
  }
}
```

---

## 9. `SsoService` Contract

The child must concentrate all parent communication in one service class.

Required methods:

- `loginUrl(string $state): string`
- `exchangeCode(string $code): array`
- `fetchFreshUser(string $accessToken): array`
- `revokeToken(string $accessToken): void`

Required behavior:

- set a reasonable timeout, for example 5 seconds
- send JSON requests
- throw exceptions for non-2xx parent responses
- include configured `redirect_uri` in the code exchange request

Expected `exchangeCode()` implementation contract:

- call `POST /api/sso/token`
- send `code`, `client_id`, `client_secret`, `redirect_uri`
- return decoded response array

Expected `fetchFreshUser()` contract:

- call `POST /api/sso/user` with bearer token

Expected `revokeToken()` contract:

- call `POST /api/sso/logout` with plaintext access token

---

## 10. Shadow User Sync Contract

On successful login, the child must map parent data as follows:

- parent `id` -> child `parent_user_id`
- parent `name` -> child `name`
- parent `email` -> child `email`
- parent `global_roles` -> child `global_roles`
- parent `subscription_tier` -> child `subscription_tier`
- access token -> encrypted `sso_access_token`
- parent token expiry -> `token_expires_at`
- current time -> `last_synced_at`

Explicit rule:

- do not overwrite local Spatie role assignments during sync

---

## 11. Authorization Contract

Identity is centralized, authorization is local.

Required rules:

- child app may use Laravel `auth` middleware normally
- child app may use Spatie local roles independently
- parent-derived `global_roles` are read-only

If implementing a global super-admin override, preferred pattern:

```php
Gate::before(function ($user, $ability) {
    if (in_array('super_admin', $user->global_roles ?? [], true)) {
        return true;
    }

    return null;
});
```

Agents must not:

- sync parent global roles into Spatie pivot tables
- let child admins edit `global_roles` locally

---

## 12. Error Handling Contract

If parent calls fail during `GET /sso/callback` token exchange:

- catch the exception
- report it
- render a controlled error response

Preferred response:

- HTTP `503`
- user-facing message: authentication service unavailable

Agents should not leave this as an uncaught generic `500` if avoidable.

If parent logout revocation fails during child logout:

- report the exception
- continue local logout anyway

---

## 13. Security Constraints

Agents implementing the child must:

- verify `state` with `hash_equals`
- clear `sso_state` after callback handling
- never expose the client secret to browser-side code
- never store raw access token unencrypted in the child database
- send server-to-server requests over HTTPS in deployed environments
- avoid adding any local password login route in phase 1

Agents must not:

- skip `redirect_uri` in token exchange
- trust callback user data without calling the parent token endpoint
- add a local registration flow
- implement child-side token minting

---

## 14. Optional Hardening Deferred from Phase 1

These are intentionally deferred unless separately requested:

- scheduled periodic `fetchFreshUser()` sync
- webhook-based logout listener
- active session invalidation across browser sessions
- parent health prechecks
- offline JWT verification

---

## 15. Test Matrix

The implementing agent should add feature tests for at least these cases.

### Login redirect

- visiting protected page while logged out redirects to child `/login`
- child `/login` redirects to parent `/sso/authorize` with `client_id`, `redirect_uri`, and `state`

### Callback validation

- valid `state` allows exchange flow
- invalid `state` returns `403`
- missing `code` returns `422`
- missing `state` returns `422`

### Shadow user sync

- first successful callback creates local user
- repeat successful callback updates existing local user instead of creating duplicate
- local Spatie role assignments are preserved

### Local session

- successful callback authenticates the user with Laravel session guard
- authenticated user can access `auth`-protected routes

### Logout

- logout clears session locally
- logout attempts parent revocation when token exists
- parent revocation failure does not block local logout

### Parent failure

- parent token endpoint failure returns controlled authentication-unavailable response

---

## 16. Done Criteria

The child-side implementation is complete only when:

- local login route redirects to parent
- callback verifies `state`
- token exchange includes `redirect_uri`
- shadow user is created or updated correctly
- encrypted access token is stored locally
- local session login works through standard Laravel auth middleware
- core feature tests pass

