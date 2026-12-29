# Signing in from a plugin's own app

A desktop or phone app that belongs to your plugin can let people sign in through the browser. The browser ends with a one-time code, the app receives it, and the app swaps it for a token. At that moment the app has no session, so the route that does the swap has to be reachable by somebody who isn't signed in.

Declare that one route with `'public' => 'token'`. Needs SDK 1.255.

If your app only needs an ordinary Whity session, you don't need this: use core's own sign-in for apps. Open `/api/v1/auth/app/start?port=&code_challenge=&state=` in the browser (add `&lang=ar` for Arabic) and swap the code at `/api/v1/auth/sso/native/exchange`. `app_sign_in` in `GET /api/v1/auth/sso/providers` says whether the server takes apps. To skip the page and go straight to one provider, open `/api/v1/auth/sso/{provider}/start?mode=native` with the same three values. The person confirms on a page of core's before the code reaches your app; Cancel comes back as `error=access_denied`, so wait for either: people have up to ten minutes to sign in and five to answer.

## Declare the route

```php
[
    'method'    => 'POST',
    'path'      => '/api/northwind/auth/token',   // served at /api/v1/northwind/auth/token
    'public'    => 'token',
    'rateLimit' => 20,                             // calls a minute from one address
    'handler'   => [$this, 'exchange'],
]
```

All of this must hold, or the route isn't registered and the reason is logged:

- The method is POST.
- The path is exactly `/api/<your slug>/auth/<name>`, with `<name>` matching `[a-z0-9][a-z0-9-]{0,62}` and no parameters.
- `rateLimit` is a whole number from 1 to 60. It is required here, and it is per visitor address (an IPv6 visitor is counted by network, a /64).
- There is no `requiredPermission`, `requiredRole`, `service` or `customer`.

If another route already answers that path, the first one keeps it and yours isn't opened.

## Working on older hosts too

A host with an SDK older than 1.255 doesn't know `'token'` and refuses the whole route. Add the key only where it is known:

```php
use Whity\Sdk\Sdk;

$exchange = [
    'method'    => 'POST',
    'path'      => '/api/northwind/auth/token',
    'rateLimit' => 20,
    'handler'   => [$this, 'exchange'],
];
if (version_compare(Sdk::VERSION, '1.255.0', '>=')) {
    $exchange['public'] = 'token';
}
```

Your SDK constraint can stay as it is. On a host older than 1.255 the route behaves as it did before you added the key. In most of them that means it asks for a session, so signing in from the app needs SDK 1.255. If the plugin is no use without it, require `^1.255` instead.

## Which plugins may use it

A route that gives out tokens is where a fake sign-in would be put, so the host asks where the code came from, on every call:

| Plugin | May it? |
|---|---|
| Shipped with the installation, or uploaded by the operator | Yes |
| Installed from a store | Only while it has a live Verified mark for the exact package installed |
| Named by the revocation list | No |
| No-code | No. It can't declare routes |

A refused plugin answers 403 with the reason `plugin_not_verified`, and the host logs it.

## What the host does

Before your handler, in this order:

| Check | Refusal |
|---|---|
| Removes `Cookie`, `Authorization` and `X-Tenant-Id`. There is no session, no workspace and no signed-in person | |
| Your `rateLimit` for this address | 429 with `Retry-After` |
| Nothing after `?` in the address, because addresses are logged | 400 |
| A body of at most 16 KiB | 413 |
| `Content-Type: application/json` only | 415 |
| `Origin`, when there is one: this site or the instance's `CORS_ALLOWED_ORIGINS`. A native app sends none | 403 |
| Whether your plugin may offer a sign-in here | 403 |

After it:

- The answer is sent with `Cache-Control: no-store`, and any `Set-Cookie` is dropped.
- The host doesn't write the body of the request or of the answer to a log, the audit log or the error list. If your handler throws, only the exception's class, file and line are logged. If it answers a 5xx, the text is replaced with a general sentence.
- A throw doesn't count towards switching your plugin off, so a stranger can't do that by sending junk.
- The route is never an MCP tool.

## Your checklist

The host can't tell a good code from a bad one. Your handler can, and these are its rules.

**The code**

- [ ] It is at least 128 random bits from `random_bytes()`. Never a short number, an id or a timestamp.
- [ ] Only its SHA-256 is stored, so a copy of the database holds no usable code.
- [ ] It lives for one minute or so. Check the time on the server when it is used.
- [ ] It works once. Spend it in one statement and act only on what that returns, such as `DELETE … WHERE code_hash = ? RETURNING …`. Reading it first and deleting it later lets two calls at the same moment both succeed.
- [ ] It is spent on the first try, also when the rest of the check fails.

**Bound to the app that asked**

- [ ] Use PKCE with `S256`. The app sends a challenge when it starts, you store it with the code, and the exchange must bring the matching verifier. Refuse a missing challenge or verifier, and refuse `plain`.
- [ ] Give the code only to a loopback address (`http://127.0.0.1:<port>`) or to a link your app has claimed. Compare the whole address with a list, never by its beginning.
- [ ] The app sends a random `state` and checks it when the browser comes back.

**The person and the workspace**

- [ ] Take both from what you stored with the code. Never from the body, a header or the Host.
- [ ] Check again at the exchange that the account is active, still belongs to the workspace, and that your plugin is on there.
- [ ] Don't let the exchange skip a rule the browser sign-in keeps, such as two-step verification.

**The answer**

- [ ] The same status and the same text for an unknown, expired, used or mismatched code: `400` with `invalid_grant`.
- [ ] Compare hashes with `hash_equals()`, and do the same work whether or not the code exists.
- [ ] Never throw on bad input.
- [ ] The token is short-lived and limited to what the app needs, and the person can revoke it.

**Logs**

- [ ] Never log the body, the code, the verifier or the token, and never put them in an exception message or an audit entry. The host keeps them out of its own logs, not out of yours.
- [ ] Never put any of them in an address.
