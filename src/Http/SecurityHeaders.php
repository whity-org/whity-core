<?php

declare(strict_types=1);

namespace Whity\Http;

/**
 * Centralized security response-header policy (WC-187).
 *
 * Mirrors {@see Cors}: a single source of truth for the hardening headers that
 * are merged into EVERY API response in public/index.php (the worker loop, the
 * single-request fallback, the OPTIONS/204 preflight path and the 500 error
 * path), so a client can never receive a response without them.
 *
 * An answer with no `Cache-Control` of its own is sent `private, no-store`.
 *
 * Header rationale — each is chosen for a JSON API surface:
 *
 *  - X-Content-Type-Options: nosniff
 *      Stops a browser from MIME-sniffing a response away from its declared
 *      Content-Type, which neutralizes "JSON served as HTML/JS" sniffing
 *      attacks.
 *
 *  - X-Frame-Options: DENY
 *      Legacy clickjacking defense for older browsers that do not honor the
 *      CSP frame-ancestors directive. Paired with the CSP below. Also
 *      handler-overridable in the one case where a plugin genuinely wants its
 *      own response framed (WC-246, `screen: 'embed'`) — see
 *      {@see self::respectingHandlerCsp()}.
 *
 *  - Content-Security-Policy: default-src 'none'; frame-ancestors 'none'
 *      The modern clickjacking defense (frame-ancestors). Because this policy
 *      is calibrated for a JSON API response — never a rendered HTML document
 *      that loads scripts/styles/images — the strictest possible base of
 *      default-src 'none' is safe and adds defense in depth: even if a response
 *      were ever mis-rendered as a document it could load no subresources. The
 *      separate, app-aware frontend CSP lives in web/next.config.ts and is NOT
 *      this strict (see that file). A plugin CAN serve an actual HTML document
 *      (e.g. the `screen: 'custom'` fallback) that needs a different policy —
 *      see {@see self::respectingHandlerCsp()}, which lets a handler-set CSP
 *      survive the merge instead of being silently overwritten by this default.
 *
 *  - Referrer-Policy: no-referrer
 *      An API response carries no navigational context worth leaking; sending
 *      no Referer at all is the most conservative choice and prevents URL-borne
 *      tokens/identifiers in an API path from leaking cross-origin.
 *
 *  - Strict-Transport-Security: max-age=31536000; includeSubDomains
 *      Forces HTTPS for a year including subdomains. This is the ONLY
 *      environment-sensitive header: it is deliberately withheld in
 *      development, because a browser that sees HSTS once over local plaintext
 *      HTTP would then refuse future http:// connections to the host. Every
 *      non-development environment (staging, production, and — fail-secure —
 *      any unrecognized value) receives it.
 */
final class SecurityHeaders
{
    private const CSP_HEADER_NAME = 'Content-Security-Policy';
    private const CSP_HEADER_KEY = 'content-security-policy';
    private const FRAME_OPTIONS_HEADER_NAME = 'X-Frame-Options';

    /**
     * The sandbox every framable handler response runs in (WHIT-1217, finding 4
     * of docs/design/VERIFIED-PLUGINS-SECURITY.md). Scripts and forms, and
     * NOTHING that hands back an origin: no `allow-same-origin`, no
     * `allow-top-navigation`, no `allow-popups`.
     */
    private const FRAMED_SANDBOX = 'sandbox allow-scripts allow-forms';

    /**
     * The policy of a page the server writes itself, with a plain form and no
     * script at all (WHIT-2117). Sent as it is, without the sandbox: that would
     * take the page's origin, and with it the cookie its form needs. Nothing is
     * lost, since no script can run under it. No `form-action`, on purpose:
     * browsers hold every redirect after the form to it, and a phone app sends
     * the person on from 127.0.0.1 to its own link (scheme://signed-in), which
     * core can't know. The pages' forms are written by core and lead to
     * core; every name on them is escaped, so nobody adds another. The one
     * thing they load is the workspace's logo, from this server (WHIT-2175).
     */
    public const SCRIPTLESS_FORM_PAGE = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'";

    private const NOT_KEPT = 'private, no-store';
    private const NOSNIFF = 'nosniff';
    private const FRAME_OPTIONS = 'DENY';
    // JSON-only surface: lock everything down. frame-ancestors is the
    // clickjacking control; default-src 'none' is safe because no API response
    // is a document that needs to load subresources.
    private const CSP = "default-src 'none'; frame-ancestors 'none'";
    private const REFERRER_POLICY = 'no-referrer';
    // 1 year, applied to subdomains too. No 'preload' token: opting a host into
    // the browser preload list is an operational decision made out of band, not
    // something the app should assert unilaterally.
    private const HSTS = 'max-age=31536000; includeSubDomains';

    /**
     * Build the security headers to merge into a response for the given app env.
     *
     * The clickjacking/sniffing/referrer defenses are always present. HSTS is
     * added for every environment EXCEPT development (see class docblock).
     *
     * @param  string $appEnv The resolved APP_ENV (e.g. 'production', 'development').
     * @return array<string, string> Security headers to merge into the response.
     */
    public static function headers(string $appEnv): array
    {
        $headers = [
            'X-Content-Type-Options' => self::NOSNIFF,
            'X-Frame-Options' => self::FRAME_OPTIONS,
            'Content-Security-Policy' => self::CSP,
            'Referrer-Policy' => self::REFERRER_POLICY,
        ];

        // HSTS only outside development. Treat ONLY the explicit 'development'
        // value as dev — any other value (including an empty/misconfigured one)
        // is treated as a deployed environment and gets HSTS (fail-secure).
        if ($appEnv !== 'development') {
            $headers['Strict-Transport-Security'] = self::HSTS;
        }

        return $headers;
    }

    /**
     * Merge the hardening headers into a response's headers, but let a
     * HANDLER-SET Content-Security-Policy survive (WC-531).
     *
     * The strict `default-src 'none'` default above is calibrated for a JSON
     * API surface. A plugin can also serve a self-contained HTML document
     * (e.g. the sanctioned `screen: 'custom'` fallback) with its own inline
     * `<script>`/`<style>` — that response needs a policy that actually
     * permits its own content, which `default-src 'none'` would otherwise
     * silently overwrite: `Response::withHeaders()` lets the LATER array
     * (these hardening headers) win over anything already on the response.
     *
     * Every OTHER hardening header (nosniff, referrer-policy, HSTS) is still
     * enforced unconditionally regardless of what a handler sets — only CSP
     * (and, conditionally, X-Frame-Options — see below) are handler-
     * overridable, and only when the handler actually set a CSP of its own. A
     * response with no CSP of its own still gets the strict default (secure
     * by default).
     *
     * X-Frame-Options (WC-246): a plugin can also want ITS OWN response
     * embedded in an iframe inside the admin shell (a `screen: 'embed'`
     * feature) — the still-unconditional `X-Frame-Options: DENY` would block
     * that even after the CSP override above. Modern browsers already let
     * CSP's `frame-ancestors` supersede the legacy `X-Frame-Options` when
     * both are present, so X-Frame-Options is ALSO dropped, but ONLY when the
     * handler's own CSP declares an EXPLICIT `frame-ancestors` directive that
     * isn't `'none'` — `frame-ancestors` does not fall back to `default-src`
     * per the CSP spec, so a handler CSP with no `frame-ancestors` directive
     * at all leaves X-Frame-Options as the only clickjacking defense in
     * force, and dropping it there would be a real regression, not a feature.
     *
     * Sandbox (WHIT-1217, WHIT-1283): any response that brings its own CSP is
     * a page (a plugin's `screen: 'embed'` or `custom` page, a checkout page),
     * and it must never run as the app, framable or not. The iframe
     * already leaves out `allow-same-origin`, but the same URL can be opened
     * on its own in a tab, where no iframe attribute applies. So the handler's
     * CSP is sent with `sandbox allow-scripts allow-forms` added: the page gets
     * an opaque origin wherever it is loaded, cannot read the app's cookies or
     * storage, and its calls to the API arrive without the person's session.
     * A `sandbox` directive the handler wrote itself is replaced, so a handler
     * cannot ask for `allow-same-origin` back.
     *
     * @param array<string, string> $securityHeaders The output of {@see self::headers()}.
     * @param array<string, string> $responseHeaders The response's CURRENT
     *        headers (already normalized to lowercase-hyphenated keys by
     *        {@see \Whity\Sdk\Http\Response::getHeaders()}).
     * @param string $path The path that was asked for.
     * @return array<string, string> The hardening headers to merge, with CSP
     *         (and, conditionally, X-Frame-Options) dropped as described above.
     */
    public static function respectingHandlerCsp(array $securityHeaders, array $responseHeaders, string $path = ''): array
    {
        // An answer that says nothing about being kept is not kept: most of
        // them hold somebody's data, whatever their address ends in.
        if (!isset($responseHeaders['cache-control'])) {
            $securityHeaders['Cache-Control'] = self::NOT_KEPT;
        }

        $handlerCsp = $responseHeaders[self::CSP_HEADER_KEY] ?? null;
        if (!is_string($handlerCsp)) {
            return $securityHeaders;
        }

        // By where the page is, not by what it says: core answers those paths itself,
        // so no plugin's page gets out of the sandbox by sending the same words.
        if ($handlerCsp === self::SCRIPTLESS_FORM_PAGE && in_array(parse_url($path, PHP_URL_PATH), \Whity\Api\AppSignInPage::PATHS, true)) {
            unset($securityHeaders[self::CSP_HEADER_NAME]);

            return $securityHeaders;
        }

        if (self::cspAllowsFraming($handlerCsp)) {
            unset($securityHeaders[self::FRAME_OPTIONS_HEADER_NAME]);
        }
        // WHIT-1283 (#2228): every handler CSP is sent sandboxed, framable or
        // not. A page that refuses framing can still be opened in a tab, and
        // without the sandbox its scripts would run as the app. Merged after
        // the response's own headers, so this value is the one the browser
        // receives.
        $securityHeaders[self::CSP_HEADER_NAME] = self::sandboxed($handlerCsp);

        return $securityHeaders;
    }

    /**
     * A handler CSP with a sandbox no looser than {@see self::FRAMED_SANDBOX}.
     * With no `sandbox` directive of its own it gets that one. A handler that
     * wrote its own keeps only the flags that one allows, so it can be
     * stricter (a bare `sandbox` stays bare) but never asks for its origin,
     * top navigation or popups back (WHIT-1283).
     *
     * @param string $csp A Content-Security-Policy header value.
     */
    public static function sandboxed(string $csp): string
    {
        $allowed = array_slice(explode(' ', self::FRAMED_SANDBOX), 1);
        $directives = [];
        $own = null;
        foreach (explode(';', $csp) as $directive) {
            $directive = trim($directive);
            if ($directive === '') {
                continue;
            }
            if (preg_match('/^sandbox(\s|$)/i', $directive) === 1) {
                $flags = preg_split('/\s+/', strtolower(trim(substr($directive, 7)))) ?: [];
                $kept = array_values(array_intersect($allowed, $flags));
                // Several sandbox directives: the strictest wins.
                $own = $own === null ? $kept : array_values(array_intersect($own, $kept));
                continue;
            }
            $directives[] = $directive;
        }
        $directives[] = $own === null ? self::FRAMED_SANDBOX : trim('sandbox ' . implode(' ', $own));

        return implode('; ', $directives);
    }

    /**
     * True when a CSP string declares an explicit `frame-ancestors` directive
     * that permits at least some framing (anything other than `'none'`).
     *
     * @param string $csp A Content-Security-Policy header value.
     */
    private static function cspAllowsFraming(string $csp): bool
    {
        if (preg_match('/frame-ancestors\s+([^;]+)/i', $csp, $matches) !== 1) {
            return false;
        }

        return trim($matches[1]) !== "'none'";
    }
}
