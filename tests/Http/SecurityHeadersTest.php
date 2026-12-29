<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Whity\Http\SecurityHeaders;

/**
 * Tests for the centralized security response-header policy (WC-187).
 *
 * The non-HSTS hardening headers are emitted unconditionally on every API
 * response; HSTS is the only environment-sensitive header — it must NEVER be
 * sent over plaintext dev/local HTTP (a browser that sees it once would refuse
 * future http:// connections to the host), so it is gated on a non-development
 * APP_ENV.
 */
class SecurityHeadersTest extends TestCase
{
    /**
     * The clickjacking / sniffing / referrer-leak defenses are environment
     * independent and must be present for every environment.
     *
     * @return list<string>
     */
    private static function alwaysOnEnvironments(): array
    {
        return ['development', 'staging', 'production', '', 'anything-else'];
    }

    public function testNosniffIsAlwaysPresent(): void
    {
        foreach (self::alwaysOnEnvironments() as $env) {
            $headers = SecurityHeaders::headers($env);
            $this->assertSame(
                'nosniff',
                $headers['X-Content-Type-Options'] ?? null,
                "X-Content-Type-Options must be nosniff for APP_ENV='{$env}'"
            );
        }
    }

    public function testFrameOptionsDenyIsAlwaysPresent(): void
    {
        foreach (self::alwaysOnEnvironments() as $env) {
            $headers = SecurityHeaders::headers($env);
            $this->assertSame(
                'DENY',
                $headers['X-Frame-Options'] ?? null,
                "X-Frame-Options must be DENY for APP_ENV='{$env}'"
            );
        }
    }

    public function testCspFrameAncestorsIsAlwaysPresent(): void
    {
        foreach (self::alwaysOnEnvironments() as $env) {
            $headers = SecurityHeaders::headers($env);
            $csp = $headers['Content-Security-Policy'] ?? '';
            $this->assertStringContainsString(
                "frame-ancestors 'none'",
                $csp,
                "CSP must forbid framing for APP_ENV='{$env}'"
            );
        }
    }

    public function testReferrerPolicyIsAlwaysPresent(): void
    {
        foreach (self::alwaysOnEnvironments() as $env) {
            $headers = SecurityHeaders::headers($env);
            $this->assertSame(
                'no-referrer',
                $headers['Referrer-Policy'] ?? null,
                "Referrer-Policy must be no-referrer for APP_ENV='{$env}'"
            );
        }
    }

    public function testHstsIsAbsentInDevelopment(): void
    {
        $headers = SecurityHeaders::headers('development');

        $this->assertArrayNotHasKey(
            'Strict-Transport-Security',
            $headers,
            'HSTS must never be emitted in development (plaintext HTTP).'
        );
    }

    public function testHstsIsPresentInProduction(): void
    {
        $headers = SecurityHeaders::headers('production');

        $this->assertSame(
            'max-age=31536000; includeSubDomains',
            $headers['Strict-Transport-Security'] ?? null,
            'HSTS must be emitted in production.'
        );
    }

    public function testHstsIsPresentInStaging(): void
    {
        $headers = SecurityHeaders::headers('staging');

        $this->assertArrayHasKey(
            'Strict-Transport-Security',
            $headers,
            'HSTS must be emitted in any non-development environment (e.g. staging).'
        );
    }

    public function testHstsIsPresentForUnknownEnvironment(): void
    {
        // Fail-secure: an unrecognized/empty APP_ENV is treated as non-development
        // so a misconfigured production host still gets HSTS.
        $headers = SecurityHeaders::headers('');

        $this->assertArrayHasKey(
            'Strict-Transport-Security',
            $headers,
            'Only the explicit "development" value disables HSTS; everything else gets it.'
        );
    }

    public function testNoWildcardOrUnexpectedValues(): void
    {
        $headers = SecurityHeaders::headers('production');

        // Defense against an accidentally permissive CSP for a JSON API.
        $this->assertStringNotContainsString(
            '*',
            $headers['Content-Security-Policy'] ?? '',
            'The API CSP must not contain a wildcard source.'
        );
    }

    /**
     * WC-531: a handler (e.g. a plugin serving a self-contained HTML screen)
     * that already set its own Content-Security-Policy must have that policy
     * survive the hardening-header merge, instead of being silently
     * overwritten by the strict JSON-API default.
     */
    public function testRespectingHandlerCspDropsTheDefaultWhenResponseAlreadyHasOne(): void
    {
        $securityHeaders = SecurityHeaders::headers('production');
        $responseHeaders = [
            'content-type' => 'text/html',
            'content-security-policy' => "default-src 'self'; script-src 'unsafe-inline'",
        ];

        $merged = SecurityHeaders::respectingHandlerCsp($securityHeaders, $responseHeaders);

        $this->assertSame(
            "default-src 'self'; script-src 'unsafe-inline'; sandbox allow-scripts allow-forms",
            $merged['Content-Security-Policy'] ?? null,
            'The strict default CSP is replaced by the handler-set one, sent sandboxed (WHIT-1283).'
        );
    }

    /** WHIT-2117: only that exact policy goes without the sandbox; one letter more and it is any other handler's. */
    public function testTheScriptlessFormPageKeepsItsOriginAndNothingElseDoes(): void
    {
        $page = SecurityHeaders::SCRIPTLESS_FORM_PAGE;
        $this->assertStringContainsString("default-src 'none'", $page);
        $this->assertStringContainsString("frame-ancestors 'none'", $page);
        $this->assertStringContainsString("base-uri 'none'", $page);
        $this->assertStringNotContainsString('script-src', $page);
        // A phone app answers on 127.0.0.1 with a redirect to its own link. A browser
        // holds that to form-action too, and the person would stay on the page.
        $this->assertStringNotContainsString('form-action', $page);

        foreach (\Whity\Api\AppSignInPage::PATHS as $path) {
            $own = SecurityHeaders::respectingHandlerCsp(SecurityHeaders::headers('production'), ['content-security-policy' => $page], $path);
            $this->assertArrayNotHasKey('Content-Security-Policy', $own, 'the page\'s own policy is the one sent');
            $this->assertSame('DENY', $own['X-Frame-Options'] ?? null);
        }

        $other = SecurityHeaders::respectingHandlerCsp(SecurityHeaders::headers('production'), ['content-security-policy' => $page . "; script-src 'self'"], \Whity\Api\AppSignInHandler::PAGE);
        $this->assertStringContainsString('sandbox', $other['Content-Security-Policy'] ?? '');

        foreach (['', '/api/v1/plugins/shop/page', \Whity\Api\AppSignInHandler::PAGE . '/x'] as $elsewhere) {
            $same = SecurityHeaders::respectingHandlerCsp(SecurityHeaders::headers('production'), ['content-security-policy' => $page], $elsewhere);
            $this->assertStringContainsString('sandbox', $same['Content-Security-Policy'] ?? '', 'the same words from another page: ' . $elsewhere);
        }
    }

    public function testAnAnswerThatSaysNothingAboutBeingKeptIsNotKept(): void
    {
        $headers = SecurityHeaders::headers('production');

        $this->assertSame('private, no-store', SecurityHeaders::respectingHandlerCsp($headers, ['content-type' => 'application/pdf'])['Cache-Control'] ?? null);
        $this->assertArrayNotHasKey('Cache-Control', SecurityHeaders::respectingHandlerCsp($headers, ['cache-control' => 'public, max-age=300']));
    }

    public function testRespectingHandlerCspKeepsTheDefaultWhenResponseHasNone(): void
    {
        $securityHeaders = SecurityHeaders::headers('production');
        $responseHeaders = ['content-type' => 'application/json'];

        $merged = SecurityHeaders::respectingHandlerCsp($securityHeaders, $responseHeaders);

        $this->assertSame(
            $securityHeaders['Content-Security-Policy'],
            $merged['Content-Security-Policy'] ?? null,
            'A response with no CSP of its own must still get the strict default (secure by default).'
        );
    }

    public function testRespectingHandlerCspLeavesOtherHardeningHeadersUntouched(): void
    {
        $securityHeaders = SecurityHeaders::headers('production');
        $responseHeaders = ['content-security-policy' => "default-src 'self'"];

        $merged = SecurityHeaders::respectingHandlerCsp($securityHeaders, $responseHeaders);

        $this->assertSame('nosniff', $merged['X-Content-Type-Options'] ?? null);
        // No frame-ancestors directive at all in the handler's CSP: X-Frame-Options
        // is the ONLY clickjacking defense in force, so it must NOT be dropped.
        $this->assertSame('DENY', $merged['X-Frame-Options'] ?? null);
        $this->assertSame('no-referrer', $merged['Referrer-Policy'] ?? null);
        $this->assertSame(
            'max-age=31536000; includeSubDomains',
            $merged['Strict-Transport-Security'] ?? null
        );
    }

    /**
     * WC-246: a plugin serving a `screen: 'embed'` feature wants its OWN
     * response framed by the admin shell. When its CSP explicitly declares a
     * frame-ancestors directive that isn't 'none', the legacy X-Frame-Options:
     * DENY must also be dropped — otherwise it would silently re-block the
     * exact framing the handler's own CSP just opted into.
     */
    public function testRespectingHandlerCspDropsXFrameOptionsWhenCspExplicitlyAllowsFraming(): void
    {
        $securityHeaders = SecurityHeaders::headers('production');
        $responseHeaders = [
            'content-security-policy' => "default-src 'self'; frame-ancestors 'self'",
        ];

        $merged = SecurityHeaders::respectingHandlerCsp($securityHeaders, $responseHeaders);

        $this->assertArrayNotHasKey(
            'X-Frame-Options',
            $merged,
            "A CSP with an explicit non-'none' frame-ancestors must drop the legacy X-Frame-Options."
        );
    }

    /**
     * A handler CSP that explicitly declares `frame-ancestors 'none'` must
     * keep X-Frame-Options: DENY (both agree — no framing, no regression).
     */
    public function testRespectingHandlerCspKeepsXFrameOptionsWhenCspFrameAncestorsIsExplicitlyNone(): void
    {
        $securityHeaders = SecurityHeaders::headers('production');
        $responseHeaders = [
            'content-security-policy' => "default-src 'self'; frame-ancestors 'none'",
        ];

        $merged = SecurityHeaders::respectingHandlerCsp($securityHeaders, $responseHeaders);

        $this->assertSame('DENY', $merged['X-Frame-Options'] ?? null);
    }
    /**
     * WHIT-1217: a framable handler response (a plugin's embed page) is sent
     * sandboxed, so it has an opaque origin even when opened on its own.
     */
    public function testAFramableHandlerCspIsSentSandboxed(): void
    {
        $merged = SecurityHeaders::respectingHandlerCsp(
            SecurityHeaders::headers('production'),
            ['content-security-policy' => "default-src 'self'; script-src 'unsafe-inline'; frame-ancestors 'self'"]
        );

        $this->assertSame(
            "default-src 'self'; script-src 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-scripts allow-forms",
            $merged['Content-Security-Policy'] ?? null
        );
    }

    public function testAHandlerCannotAskForItsOriginBackThroughItsOwnSandbox(): void
    {
        $merged = SecurityHeaders::respectingHandlerCsp(
            SecurityHeaders::headers('production'),
            ['content-security-policy' => "sandbox allow-scripts allow-same-origin allow-top-navigation; frame-ancestors 'self'"]
        );

        $csp = $merged['Content-Security-Policy'] ?? '';
        $this->assertStringNotContainsString('allow-same-origin', $csp);
        $this->assertStringNotContainsString('allow-top-navigation', $csp);
        $this->assertStringEndsWith('sandbox allow-scripts', $csp, 'only the flags the app allows are kept');
    }

    /**
     * WHIT-1283 (#2228): a page that refuses framing, or says nothing about
     * it, can still be opened on its own in a tab. Its CSP is sent sandboxed
     * too, so its scripts never run in the app's origin.
     */
    public function testAHandlerCspThatRefusesFramingIsSentSandboxedAndStaysUnframable(): void
    {
        foreach (["default-src 'self'; script-src 'unsafe-inline'; frame-ancestors 'none'", "default-src 'self'; script-src 'unsafe-inline'"] as $handlerCsp) {
            $merged = SecurityHeaders::respectingHandlerCsp(
                SecurityHeaders::headers('production'),
                ['content-security-policy' => $handlerCsp]
            );

            $this->assertSame($handlerCsp . '; sandbox allow-scripts allow-forms', $merged['Content-Security-Policy'] ?? null);
            $this->assertSame('DENY', $merged['X-Frame-Options'] ?? null, $handlerCsp);
        }
    }

    public function testAStricterSandboxOfTheHandlersOwnIsKept(): void
    {
        $merged = SecurityHeaders::respectingHandlerCsp(
            SecurityHeaders::headers('production'),
            ['content-security-policy' => "default-src 'none'; sandbox"]
        );
        $this->assertSame("default-src 'none'; sandbox", $merged['Content-Security-Policy'] ?? null, 'a bare sandbox stays bare');

        $merged = SecurityHeaders::respectingHandlerCsp(
            SecurityHeaders::headers('production'),
            ['content-security-policy' => "default-src 'self'; SANDBOX allow-forms allow-popups; sandbox allow-forms allow-scripts"]
        );
        $this->assertSame("default-src 'self'; sandbox allow-forms", $merged['Content-Security-Policy'] ?? null, 'two sandboxes: the strictest');
    }
}
