<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Whity\Http\Middleware\EnforceTenantIsolation;

/**
 * No route skips tenant scope without a reason (WHIT-1586).
 *
 * Every API route runs with the caller's workspace resolved from the session
 * and locked in by {@see EnforceTenantIsolation}, except the paths that
 * middleware lets through untouched ({@see EnforceTenantIsolation::pathBypassesTenantResolution()}).
 * Those do their own scoping: from a long random token, a workspace @handle
 * checked against the person's membership, a signed webhook, or nothing at all
 * because they hold nothing of any workspace.
 *
 * This pins that set, operation by operation, against the route catalogue
 * (public/openapi.json, which CI regenerates from the router and fails on any
 * drift). A route that starts skipping tenant scope (a new public page, or a
 * path that happens to match a public prefix) fails here until it is added to
 * a family below, whose reason must cover it. The cross-tenant probe
 * (CrossTenantRouteProbeRealBootTest) then also sends it another workspace's
 * ids and handle.
 *
 * `/mcp` and `/odata/v1` are not in the catalogue: both take the workspace
 * from their own tokens and keys, and the probe covers `/mcp`.
 */
final class RoutesWithoutTenantScopeTest extends TestCase
{
    /**
     * family => [reason, operations].
     *
     * @return array<string, array{string, list<string>}>
     */
    private static function allowed(): array
    {
        return [
            'runtime' => [
                'Build, health and the route catalogue: about the installation, nothing of a workspace.',
                ['GET /api/build', 'GET /api/health', 'GET /api/openapi.json'],
            ],
            'signing in' => [
                'Before a workspace is chosen, the person is the only scope. Each handler resolves the workspace from the '
                . 'person\'s own memberships, a one-time code or an invitation token, never from the request.',
                [
                    'POST /api/v1/auth/2fa-recovery/confirm', 'POST /api/v1/auth/2fa-recovery/request', 'POST /api/v1/auth/email-code',
                    'POST /api/v1/auth/email-code/returned', 'POST /api/v1/auth/email-code/verify', 'POST /api/v1/auth/logout',
                    'POST /api/v1/auth/operator-link', 'POST /api/v1/auth/password/forgot', 'POST /api/v1/auth/password/reset',
                    'POST /api/v1/auth/refresh', 'GET /api/v1/auth/select-tenant', 'POST /api/v1/auth/select-tenant',
                    'POST /api/v1/auth/sso/native/exchange', 'GET /api/v1/auth/sso/providers', 'GET /api/v1/auth/sso/workspace',
                    'POST /api/v1/auth/sso/workspace', 'GET /api/v1/invitations/accept', 'POST /api/v1/invitations/accept', 'POST /api/v1/invitations/opened',
                    'POST /api/v1/login', 'POST /api/v1/login/2fa', 'GET /api/v1/oauth/workspaces',
                    'POST /api/v1/oauth/link', 'GET /api/v1/identity/people',
                    'GET /api/v1/public/signup/confirm', 'POST /api/v1/public/signup/confirm',
                    'GET /api/v1/public/signup/workspaces/{workspace}', 'POST /api/v1/public/signup/workspaces/{workspace}',
                ],
            ],
            'the person' => [
                'The signed-in person\'s own profile and display choices, which belong to the person in every workspace (ADR 0005).',
                ['GET /api/v1/me', 'PATCH /api/v1/me', 'GET /api/v1/navigation/hidden', 'GET /api/v1/ui/preferences'],
            ],
            'install-wide catalogues' => [
                'The same for every workspace: languages and translations, the public signing keys, the tiers on sale, '
                . 'the newest and minimum app versions. '
                . 'Changing languages needs a tenant and is refused before the handler without one.',
                [
                    'GET /api/v1/languages', 'POST /api/v1/languages', 'GET /api/v1/translations/{language_code}/{domain}',
                    'GET /api/v1/signing-keys', 'GET /api/v1/public/plans', 'GET /api/v1/billing/checkout-page',
                    'POST /api/v1/public/contact', 'POST /api/v1/public/licensing/redeem',
                    'GET /api/v1/app-versions',
                ],
            ],
            'reports about the installation' => [
                'Written to the operator\'s error list in a fixed shape, and nothing is read back. The error is in our own '
                . 'script, so it belongs to no workspace.',
                ['POST /api/v1/public/browser-errors'],
            ],
            'signed webhooks' => [
                'Called by a payment or chat provider. The signature (or the secret in the path) names the account, and the '
                . 'workspace comes from the stored record it matches, never from the request.',
                [
                    'POST /api/v1/billing/provider-webhook', 'POST /api/v1/billing/webhook', 'POST /api/v1/payments/webhook/{provider}',
                    'POST /api/v1/webhooks/payments/{gateway}', 'POST /api/v1/public/chat-webhooks/{secret}',
                ],
            ],
            'a computer that prints' => [
                'Whity Runner on a shop\'s computer (WHIT-2155). Its own credential names the computer and so the workspace; pairing takes '
                . 'a one-time code that works in the named workspace only. Every query is bound to that workspace and that computer.',
                [
                    'POST /api/v1/runner/pair', 'GET /api/v1/runner/me', 'PUT /api/v1/runner/printers', 'POST /api/v1/runner/jobs/next',
                    'GET /api/v1/runner/jobs/{id}/document', 'POST /api/v1/runner/jobs/{id}/result', 'GET /api/v1/runner/live',
                ],
            ],
            'branding' => [
                'A workspace\'s logo and colours are public by design: they are on its public pages and emails.',
                [
                    'GET /api/v1/branding', 'GET /api/v1/branding/asset/{tenantId}/{name}',
                    // WHIT-1605: in-app messages are public text the apps show before
                    // sign-in too; counting adds to an anonymous total on the message.
                    'GET /api/v1/app-messages', 'POST /api/v1/app-messages/{id}/shown', 'POST /api/v1/app-messages/{id}/tapped',
                ],
            ],
            'token links' => [
                'Whoever holds the long random token was sent the link: a document to verify, a quote, a proposal, a '
                . 'booking, a waitlist offer, a calendar feed, a reminder to stop. The token decides the workspace and the one record.',
                [
                    'GET /api/v1/document-verifications/{token}',
                    'GET /api/v1/public/bookings/{token}', 'POST /api/v1/public/bookings/{token}/accept',
                    'POST /api/v1/public/bookings/{token}/cancel', 'POST /api/v1/public/bookings/{token}/coming',
                    'GET /api/v1/public/bookings/{token}/ics', 'POST /api/v1/public/bookings/{token}/move',
                    'GET /api/v1/public/bookings/{token}/slots', 'GET /api/v1/public/calendar/feeds/{token}',
                    'POST /api/v1/public/form-reminders/{token}/stop',
                    'GET /api/v1/public/proposal-questions/{token}', 'POST /api/v1/public/proposal-questions/{token}',
                    'GET /api/v1/public/proposal-scopes/{token}', 'GET /api/v1/public/proposals/{token}',
                    'GET /api/v1/public/proposals/{token}/pdf', 'POST /api/v1/public/proposals/{token}/phases/{phaseId}/accept',
                    'POST /api/v1/public/proposals/{token}/phases/{phaseId}/decline', 'GET /api/v1/public/quotes/{token}',
                    'POST /api/v1/public/quotes/{token}/accept', 'POST /api/v1/public/quotes/{token}/decline',
                    'GET /api/v1/public/waitlist-offers/{token}', 'POST /api/v1/public/waitlist-offers/{token}/accept',
                ],
            ],
            'public pages of a workspace' => [
                'A workspace\'s own public pages (booking, chat, forms, menu, marketplace), found by its @handle or a '
                . 'form slug. They show only what the workspace published and write only into that workspace.',
                [
                    'GET /api/v1/public/booking/{workspace}', 'POST /api/v1/public/booking/{workspace}/bookings',
                    'GET /api/v1/public/booking/{workspace}/embed', 'GET /api/v1/public/booking/{workspace}/me',
                    'GET /api/v1/public/booking/{workspace}/slots', 'POST /api/v1/public/booking/{workspace}/waitlist',
                    'GET /api/v1/public/chat/{workspace}', 'POST /api/v1/public/chat/{workspace}/conversations',
                    'GET /api/v1/public/chat/{workspace}/messages', 'POST /api/v1/public/chat/{workspace}/messages',
                    'GET /api/v1/public/forms/{slug}', 'POST /api/v1/public/forms/{slug}/submissions',
                    'POST /api/v1/public/forms/{slug}/guided-test', 'POST /api/v1/public/forms/{slug}/uploads', 'GET /api/v1/public/menu/{workspace}',
                    'GET /api/v1/public/menu/{workspace}/photos/{id}', 'GET /api/v1/public/platforms/{handle}',
                    'GET /api/v1/public/plugin-forms/{key}',
                ],
            ],
            'problems on a public page' => [
                'A visitor saying that a workspace\'s public page went wrong (WHIT-2180). The workspace is found by the page\'s own '
                . 'key, token or @handle, or by the host, never from the body. It only adds a report there; nothing is read back.',
                ['POST /api/v1/public/problem-reports', 'POST /api/v1/public/problem-reports/{page}/{key}'],
            ],
            'customer area' => [
                'A customer\'s own records at /@handle. The handler checks an active membership in the handle\'s '
                . 'workspace and reads only through CustomerRecords, which binds the workspace and the person\'s own contacts.',
                [
                    'GET /api/v1/customer-area/{handle}', 'GET /api/v1/customer-area/{handle}/account',
                    'GET /api/v1/customer-area/{handle}/bills', 'GET /api/v1/customer-area/{handle}/bills/invoices/{id}',
                    'GET /api/v1/customer-area/{handle}/bills/invoices/{id}/pdf', 'GET /api/v1/customer-area/{handle}/bills/orders/{id}',
                    'GET /api/v1/customer-area/{handle}/bills/proposals/{id}',
                    'GET /api/v1/customer-area/{handle}/bills/proposals/{id}/pdf',
                    'POST /api/v1/customer-area/{handle}/bills/proposals/{id}/phases/{phaseId}/accept',
                    'POST /api/v1/customer-area/{handle}/bills/proposals/{id}/phases/{phaseId}/decline',
                    'GET /api/v1/customer-area/{handle}/bills/quotes/{id}', 'POST /api/v1/customer-area/{handle}/bills/quotes/{id}/accept',
                    'POST /api/v1/customer-area/{handle}/bills/quotes/{id}/decline', 'GET /api/v1/customer-area/{handle}/bills/receipts/{id}',
                    'GET /api/v1/customer-area/{handle}/bookings', 'GET /api/v1/customer-area/{handle}/bookings/{id}',
                    'POST /api/v1/customer-area/{handle}/bookings/{id}/cancel', 'POST /api/v1/customer-area/{handle}/bookings/{id}/move',
                    'GET /api/v1/customer-area/{handle}/bookings/{id}/slots', 'GET /api/v1/customer-area/{handle}/coupons',
                    'GET /api/v1/customer-area/{handle}/home', 'POST /api/v1/customer-area/{handle}/join',
                    'POST /api/v1/customer-area/{handle}/leave', 'GET /api/v1/customer-area/{handle}/loyalty',
                    'POST /api/v1/customer-area/{handle}/loyalty/code',
                    'POST /api/v1/customer-area/{handle}/loyalty/wallet', 'POST /api/v1/customer-area/{handle}/loyalty/{id}/join',
                    'GET /api/v1/customer-area/{handle}/messages', 'POST /api/v1/customer-area/{handle}/messages',
                    'GET /api/v1/customer-area/{handle}/messages/{id}', 'POST /api/v1/customer-area/{handle}/messages/{id}',
                    'GET /api/v1/customer-area/{handle}/private-chats', 'GET /api/v1/customer-area/{handle}/private-chats/{rest}',
                    'POST /api/v1/customer-area/{handle}/private-chats/{rest}',
                    'PATCH /api/v1/customer-area/{handle}/private-chats/{rest}', 'DELETE /api/v1/customer-area/{handle}/private-chats/{rest}',
                    'GET /api/v1/customer-area/{handle}/referral', 'POST /api/v1/customer-area/{handle}/referral/open',
                ],
            ],
        ];
    }

    public function testOnlyTheListedRoutesSkipTenantScope(): void
    {
        $listed = [];
        foreach (self::allowed() as $family => [$reason, $operations]) {
            self::assertNotSame('', trim($reason), "{$family} needs a reason.");
            foreach ($operations as $operation) {
                self::assertArrayNotHasKey($operation, $listed, "{$operation} is listed twice.");
                $listed[$operation] = $family;
            }
        }

        $skipping = self::operationsSkippingTenantScope();

        $unlisted = array_values(array_diff($skipping, array_keys($listed)));
        self::assertSame([], $unlisted, 'These routes run without the caller\'s workspace being resolved and are not on the '
            . 'reasoned list in ' . self::class . '. Either keep them behind tenant resolution, or add each to the family '
            . 'whose reason covers it (and make sure the handler scopes by that).');

        $stale = array_values(array_diff(array_keys($listed), $skipping));
        self::assertSame([], $stale, 'These listed routes no longer skip tenant scope (or no longer exist); remove them.');
    }

    public function testTheListStaysShort(): void
    {
        // Every entry is a route that scopes itself. Growth is a review.
        // 117: the apps' in-app messages and their two anonymous counters (WHIT-1605).
        // 119: asking for and using an emailed sign-in code, before anybody is signed in (WHIT-1617).
        // 120: which version of a public form a visitor is given while it is tested (WHIT-1707).
        // 121: stopping reminders about one form, from the link in the email (WHIT-1762).
        // 122: an error in somebody's browser, signed in or not (WHIT-1765).
        // 127: a customer's private chats, in the workspace of the handle as the rest of their area (WHIT-1745).
        // 128: a customer's sales order, which was left out when the other bills were let through (WHIT-1834).
        // 129: a customer getting new codes for their own loyalty cards (WHIT-1988).
        // 130: an invitation page saying it was opened; the invited person isn't signed in, and every token gets the same answer (WHIT-2025).
        // 137: a computer that prints: pairing with a one-time code, then its own jobs with its own credential (WHIT-2155).
        // 138: whether the email with a sign-in code came back, told only to the browser that asked for the code (WHIT-2260).
        // 140: reporting a problem on a workspace's public page, by the host or by the page's key (WHIT-2180).
        // 142: the sign-in provider linking a person who agreed there, and reading whom it may know; signed by its key (WHIT-2340).
        self::assertLessThanOrEqual(142, array_sum(array_map(static fn(array $f): int => count($f[1]), self::allowed())));
    }

    /** @return list<string> "METHOD /path" for every catalogued operation the middleware lets through untouched */
    private static function operationsSkippingTenantScope(): array
    {
        $spec = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/public/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($spec['paths'] ?? null);
        self::assertGreaterThan(500, count($spec['paths']), 'The route catalogue looks truncated.');

        $out = [];
        foreach ($spec['paths'] as $path => $operations) {
            // A path parameter stands for any one segment; '1' fits every constraint used.
            $sample = (string) preg_replace('/\{[^}]+\}/', '1', (string) $path);
            if (!EnforceTenantIsolation::pathBypassesTenantResolution($sample)) {
                continue;
            }
            foreach (array_keys($operations) as $method) {
                if (in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    $out[] = strtoupper($method) . ' ' . $path;
                }
            }
        }
        sort($out);

        return $out;
    }
}
