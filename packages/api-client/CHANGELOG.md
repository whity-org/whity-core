# @whity/api-client

## 0.15.0

### Minor Changes

- The typed client follows core's API as of 0.2.43.

## 0.14.0

### Minor Changes

- The typed client follows core's API as of 0.2.42.

## 0.13.0

### Minor Changes

- The typed client follows core's API as of 0.2.41.

## 0.12.0

### Minor Changes

- The typed client follows core's API as of 0.2.40.

## 0.11.0

### Minor Changes

- The typed client follows core's API as of 0.2.39.

## 0.10.0

### Minor Changes

- The typed client follows core's API as of 0.2.38.

## 0.9.0

### Minor Changes

- The typed client follows core's API as of 0.2.36.

## 0.8.0

### Minor Changes

- The typed client follows core's API as of 0.2.35.

## 0.7.0

### Minor Changes

- The typed client follows core's API as of 0.2.34.

## 0.6.0

### Minor Changes

- The typed client follows core's API as of 0.2.33.

## 0.5.0

### Minor Changes

- The typed client follows core's API as of 0.2.32.

## 0.4.1

### Patch Changes

- fd8e8ae: Token mode keeps the token pair `POST /api/v1/me/logout-others` re-issues, so
  signing out other devices no longer signs out this one on its next request
  (#2219).

## 0.4.0

### Minor Changes

- The typed client follows core's API as of 0.2.30.

## 0.3.0

### Minor Changes

- The typed client follows core's API as of 0.2.29.

## 0.2.0

### Minor Changes

- 1461492: `createApiClient` gains a token mode, so a frontend on another site (or a
  native app, or a server) can use the typed client. Until now it could only
  authenticate with cookies, and those are host-only and SameSite=Lax: a
  frontend at `portal.example.com` talking to `api.example.net` never got them
  back.
  
  `createApiClient({ baseUrl, auth: 'token', tokenStore })` sends
  `X-Auth-Mode: token` and `Authorization: Bearer …` instead of cookies. The
  tokens login, 2FA, tenant selection, tenant switching and refresh return are
  captured into the store; logout also revokes the refresh token and clears it.
  `tokenStore` is pluggable (`get` / `set`), defaulting to
  `createMemoryTokenStore()`. Cookie mode stays the default and is unchanged for
  callers.
  
  Both modes now share one refresh between requests that hit a 401 together,
  instead of each firing its own. With a rotating refresh token, parallel
  refreshes sign the user out: the second one presents a token the first just
  rotated away. A 401 from the sign-in endpoints themselves (a wrong password)
  no longer triggers a refresh either.
  
  The generated types now describe token mode as well: the token pair on the
  session responses, `temp_token` on the 2FA challenge and request, and
  `selection_token` on the tenant-selection prompt and request. Before this, the
  spec only described the cookie flow, so a typed token-mode caller could not
  reach any of them.
