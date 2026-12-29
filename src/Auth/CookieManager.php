<?php

declare(strict_types=1);

namespace Whity\Auth;

/**
 * Static helper class for secure cookie management
 *
 * Provides methods to set and clear JWT tokens in HTTP-only cookies. Cookies are
 * issued with HttpOnly and SameSite=Lax always, plus the Secure flag whenever
 * APP_ENV is not 'development' (WC-160). Development omits Secure so cookies
 * work over localhost HTTP; every other (or unset) environment is treated as
 * HTTPS-served and gets Secure — fail safe.
 *
 * Token cookies are stored separately with different expiration times:
 * - access_token: 15 minutes (Path=/api)
 * - refresh_token: 7 days (Path=/api)
 */
class CookieManager
{
    /** Flags every auth cookie always carries. */
    private const BASE_FLAGS = '; HttpOnly; SameSite=Lax';

    /**
     * Build a Set-Cookie header value with the environment-appropriate flags.
     *
     * Always emits HttpOnly and SameSite=Lax; appends Secure unless
     * APP_ENV === 'development' (an unset APP_ENV counts as non-development,
     * so misconfigured deployments still mark cookies Secure).
     *
     * @param string $name Cookie name.
     * @param string $value Cookie value (empty string when clearing).
     * @param int $maxAge Max-Age in seconds (0 clears the cookie).
     * @param string $path Cookie Path attribute.
     * @return string The full Set-Cookie header value.
     */
    public static function buildCookieHeader(string $name, string $value, int $maxAge, string $path): string
    {
        $header = sprintf('%s=%s; Max-Age=%d; Path=%s%s', $name, $value, $maxAge, $path, self::BASE_FLAGS);

        if (($_ENV['APP_ENV'] ?? 'production') !== 'development') {
            $header .= '; Secure';
        }

        return $header;
    }

    /**
     * Set access token cookie
     *
     * Stores the access token in an HTTP-only cookie with default 15-minute expiration.
     * Cookie path is /api to restrict to API endpoints.
     *
     * @param string $token JWT token value
     * @param int $expirySeconds Expiration time in seconds (default: 900 = 15 minutes)
     * @return void
     */
    public static function setAccessToken(string $token, int $expirySeconds = 900): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('access_token', $token, $expirySeconds, '/api'), false);
        self::clearTwoFactorEnrollmentToken();
    }

    /**
     * Set refresh token cookie
     *
     * Stores the refresh token in an HTTP-only cookie with default 7-day expiration.
     * Cookie path is /api/auth/refresh to restrict refresh endpoint.
     *
     * @param string $token JWT token value
     * @param int $expirySeconds Expiration time in seconds (default: 604800 = 7 days)
     * @return void
     */
    public static function setRefreshToken(string $token, int $expirySeconds = 604800): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('refresh_token', $token, $expirySeconds, '/api'), false);
    }

    /**
     * Clear access token cookie
     *
     * Removes the access token cookie by setting Max-Age to 0.
     * Must use same Path as setAccessToken.
     *
     * @return void
     */
    public static function clearAccessToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('access_token', '', 0, '/api'), false);
        self::clearTwoFactorEnrollmentToken();
    }

    /**
     * Clear refresh token cookie
     *
     * Removes the refresh token cookie by setting Max-Age to 0.
     * Must use same Path as setRefreshToken.
     *
     * @return void
     */
    public static function clearRefreshToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('refresh_token', '', 0, '/api'), false);
    }

    /**
     * Get access token from cookies
     *
     * Retrieves the access token from the $_COOKIE superglobal.
     *
     * @return ?string Access token value, or null if not set
     */
    public static function getAccessToken(): ?string
    {
        $value = $_COOKIE['access_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * Get refresh token from cookies
     *
     * Retrieves the refresh token from the $_COOKIE superglobal.
     *
     * @return ?string Refresh token value, or null if not set
     */
    public static function getRefreshToken(): ?string
    {
        $value = $_COOKIE['refresh_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * Set temporary authentication token cookie
     *
     * Stores a temporary token used during 2FA login flow.
     * Token has a short expiration (default: 5 minutes).
     * Cookie path is /api to restrict to API endpoints.
     *
     * @param string $token JWT token value
     * @param int $expiresIn Expiration time in seconds (default: 300 = 5 minutes)
     * @return void
     */
    public static function setTempToken(string $token, int $expiresIn = 300): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('temp_auth_token', $token, $expiresIn, '/api'), false);
    }

    /**
     * Get temporary authentication token from cookies
     *
     * Retrieves the temporary token from the $_COOKIE superglobal.
     * Used during 2FA login flow.
     *
     * @return ?string Temporary token value, or null if not set
     */
    public static function getTempToken(): ?string
    {
        $value = $_COOKIE['temp_auth_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * Clear temporary authentication token cookie
     *
     * Removes the temporary token cookie by setting Max-Age to 0.
     * Must use same Path as setTempToken.
     *
     * @return void
     */
    public static function clearTempToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('temp_auth_token', '', 0, '/api'), false);
    }

    /**
     * Set the tenant-selection token cookie (ADR 0005 §6).
     *
     * Issued by login when a profile has MULTIPLE active memberships and the user
     * must choose a tenant. Short-lived (default 5 min) and path-restricted to
     * /api like the 2FA temp token; it binds the login and the subsequent
     * POST /api/auth/select-tenant so a caller can only complete the login they
     * started (and only into a tenant they belong to — re-validated server-side).
     *
     * @param string $token     JWT of type 'tenant_select'.
     * @param int    $expiresIn Expiration in seconds (default 300).
     */
    public static function setTenantSelectionToken(string $token, int $expiresIn = 300): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('tenant_select_token', $token, $expiresIn, '/api'), false);
    }

    /** Get the tenant-selection token from cookies, or null if absent. */
    public static function getTenantSelectionToken(): ?string
    {
        $value = $_COOKIE['tenant_select_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    /** Clear the tenant-selection token cookie (same Path as the setter). */
    public static function clearTenantSelectionToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('tenant_select_token', '', 0, '/api'), false);
    }

    /**
     * Set the "no workspace yet" cookie (WHIT-994).
     *
     * Issued by the SSO callback when the operator's own provider signed in
     * somebody who belongs to no workspace. It is NOT a session: it lets its
     * holder read GET /api/auth/sso/workspace (which screen to show, the
     * address they signed in with) and, when every gate still holds, POST it
     * once to create their own workspace. Short-lived, HttpOnly, Path=/api.
     *
     * @param string $token     JWT of type 'workspace_setup'.
     * @param int    $expiresIn Expiration in seconds (default 900).
     */
    public static function setWorkspaceSetupToken(string $token, int $expiresIn = 900): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('workspace_setup_token', $token, $expiresIn, '/api'), false);
    }

    /** Get the "no workspace yet" token from cookies, or null if absent. */
    public static function getWorkspaceSetupToken(): ?string
    {
        $value = $_COOKIE['workspace_setup_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    /** Clear the "no workspace yet" cookie (same Path as the setter). */
    public static function clearWorkspaceSetupToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('workspace_setup_token', '', 0, '/api'), false);
    }

    /**
     * Set the cookie that lets somebody set up the code app their workspace
     * requires, right after their provider signed them in (WHIT-2136).
     *
     * The callback answers with a redirect, so it cannot hand the login page the
     * enrollment token a password sign-in gets in its body. NOT a session: good
     * for setting up two-step sign-in only. Short-lived, HttpOnly, Path=/api.
     *
     * @param string $token     JWT of type 'two_factor_enrollment'.
     * @param int    $expiresIn Expiration in seconds (the token's own ten minutes).
     */
    public static function setTwoFactorEnrollmentToken(string $token, int $expiresIn = 600): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('two_factor_enrollment_token', $token, $expiresIn, '/api'), false);
    }

    /** Get the code app set-up token from cookies, or null if absent. */
    public static function getTwoFactorEnrollmentToken(): ?string
    {
        $value = $_COOKIE['two_factor_enrollment_token'] ?? null;
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Clear the code app set-up cookie (same Path as the setter), where the browser has one.
     *
     * Also on every sign-in and sign-out, and when another set-up begins: on a shared
     * computer the next person must not go on with the set-up somebody else left (WHIT-2136).
     */
    public static function clearTwoFactorEnrollmentToken(): void
    {
        if (self::getTwoFactorEnrollmentToken() === null) {
            return;
        }
        // Gone for the rest of this request too.
        unset($_COOKIE['two_factor_enrollment_token']);
        header('Set-Cookie: ' . self::buildCookieHeader('two_factor_enrollment_token', '', 0, '/api'), false);
    }

    /**
     * Set the SSO flow-state cookie (WC-ae16).
     *
     * A short-lived (default 10 min) signed JWT carrying the OIDC flow secrets
     * (state, nonce, PKCE verifier, resolved provider + tenant) between the
     * authorize redirect and the callback. HttpOnly + SameSite=Lax (Lax still
     * sends the cookie on the top-level GET redirect back from the provider) +
     * Secure outside development, like every other auth cookie. Path=/api so it
     * is scoped to the API surface. Binding the `state` inside the signed cookie
     * to the `state` echoed by the provider is the CSRF/replay defense.
     *
     * @param string $token     JWT of type 'oidc_flow'.
     * @param int    $expiresIn Expiration in seconds (default 600).
     */
    public static function setSsoFlowToken(string $token, int $expiresIn = 600): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('sso_flow_token', $token, $expiresIn, '/api'), false);
    }

    /** Get the SSO flow-state token from cookies, or null if absent. */
    public static function getSsoFlowToken(): ?string
    {
        $value = $_COOKIE['sso_flow_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    /** Clear the SSO flow-state cookie (same Path as the setter). */
    public static function clearSsoFlowToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('sso_flow_token', '', 0, '/api'), false);
    }

    /**
     * Set the cookie behind "An app wants to sign in as you" (WHIT-2117). NOT a
     * session: it opens that one page and takes one answer.
     */
    public static function setAppSignInToken(string $token, int $expiresIn): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('app_sign_in_token', $token, $expiresIn, '/api'), false);
    }

    public static function getAppSignInToken(): ?string
    {
        $value = $_COOKIE['app_sign_in_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    public static function clearAppSignInToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('app_sign_in_token', '', 0, '/api'), false);
    }

    /**
     * Set the cookie behind the page where an app's person signs in (WHIT-2175).
     * NOT a session: it says which app waits and which step comes next.
     */
    public static function setAppStartToken(string $token, int $expiresIn): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('app_start_token', $token, $expiresIn, '/api'), false);
    }

    public static function getAppStartToken(): ?string
    {
        $value = $_COOKIE['app_start_token'] ?? null;
        return is_string($value) ? $value : null;
    }

    public static function clearAppStartToken(): void
    {
        header('Set-Cookie: ' . self::buildCookieHeader('app_start_token', '', 0, '/api'), false);
    }
}
