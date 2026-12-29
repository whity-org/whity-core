<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\InvoiceSending;
use Whity\Core\Accounting\Print\InvoiceDocuments;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\DocumentIssueRefused;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * A sales invoice's paper (WHIT-1542, design section 32 §9.3): printing it
 * or a credit note as a PDF, sending an issued invoice to its customer by
 * email, and when it was sent.
 *
 * PERMISSIONS
 * Printing and reading the sends on `invoices:read`; sending on
 * `invoices:write`. Ids from another workspace answer 404, never 403, and
 * supplier bills are not printed here.
 *
 * AGENTS
 * The routes are MCP tools in `core.accounting`. Sending declares no undo, so
 * an agent's send is a proposal its person approves before any email goes.
 */
final class AccountingInvoicePapersApiHandler
{
    public function __construct(
        private readonly InvoiceDocuments $documents,
        private readonly InvoiceSending $sending,
        private readonly SettingsService $settings,
        private readonly Invoices $invoices,
        private readonly BranchAccess $branches,
        private readonly ?RoleChecker $roleChecker = null,
    ) {
    }

    /**
     * `POST /api/accounting/invoices/{id}/print`, `{lang: "en" | "ar" | "both"}`:
     * the PDF. The id of the document is in `X-Document-Id`; when this
     * instance can't make PDFs the answer is JSON naming it, with 202.
     *
     * @param array<string, string> $params
     */
    public function print(Request $request, array $params): Response
    {
        return $this->run($request, 'print invoice', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            if ($actor === null) {
                return Response::error('Printing needs a person signed in', 403);
            }
            $this->theirs($tenantId, $actor, (int) $params['id'], CorePermissions::INVOICES_READ);
            $body = JsonBody::parsed($request);
            $lang = $body['lang'] ?? $this->workspaceLanguage($tenantId);
            if (!is_string($lang) || !in_array($lang, InvoiceDocuments::LANGUAGES, true)) {
                throw AccountingRejectedException::field('lang', 'lang is "en", "ar" or "both"');
            }
            try {
                $printed = $this->documents->print($this->actingAs($tenantId, $actor), (int) $params['id'], $lang);
            } catch (DocumentIssueRefused $e) {
                return Response::error($e->clientMessage, $e->status, ['code' => $e->reason] + $e->details);
            }
            if ($printed['pdf'] === null) {
                return Response::json(['data' => [
                    'document_id' => $printed['document_id'],
                    'number' => $printed['number'],
                    'title' => $printed['title'],
                    'pdf' => false,
                ]], 202);
            }

            return self::pdf($printed['pdf'], $printed['number'] ?? $printed['title'], ['X-Document-Id' => (string) $printed['document_id']]);
        });
    }

    /**
     * `GET /api/accounting/invoices/{id}/sends`: when it was sent, and the
     * address a new send starts with.
     *
     * @param array<string, string> $params
     */
    public function sends(Request $request, array $params): Response
    {
        return $this->run($request, 'invoice sends', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->theirs($tenantId, $actor, (int) $params['id'], CorePermissions::INVOICES_READ);

            return Response::json(['data' => [
                'suggested_to' => $this->sending->suggestedAddress($tenantId, (int) $params['id']),
                'language' => $this->workspaceLanguage($tenantId),
                'sends' => $this->sending->sends($tenantId, (int) $params['id']),
            ]]);
        });
    }

    /**
     * `POST /api/accounting/invoices/{id}/send`, `{to, lang}`.
     *
     * @param array<string, string> $params
     */
    public function send(Request $request, array $params): Response
    {
        return $this->run($request, 'send invoice', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            if ($actor === null) {
                return Response::error('Sending needs a person signed in', 403);
            }
            $this->theirs($tenantId, $actor, (int) $params['id'], CorePermissions::INVOICES_WRITE);
            $body = JsonBody::parsed($request);
            $to = $body['to'] ?? null;
            if (!is_string($to)) {
                throw AccountingRejectedException::field('to', 'Type the email address to send it to.');
            }
            $lang = $body['lang'] ?? $this->workspaceLanguage($tenantId);
            if (!is_string($lang) || !in_array($lang, InvoiceDocuments::LANGUAGES, true)) {
                throw AccountingRejectedException::field('lang', 'lang is "en", "ar" or "both"');
            }
            $user = $request->user;
            $agent = is_object($user) && is_string($user->agent_principal_id ?? null) ? $user->agent_principal_id : null;
            $sent = $this->sending->send($this->actingAs($tenantId, $actor), (int) $params['id'], $to, $lang, $agent);

            return Response::json(['data' => $sent['send'], 'document_id' => $sent['document_id'], 'emailed' => $sent['emailed']]);
        });
    }

    /**
     * @param array{bytes: string, content_type: string} $pdf
     * @param array<string, string> $headers
     */
    public static function pdf(array $pdf, string $name, array $headers = []): Response
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-');

        return new Response(200, $pdf['bytes'], [
            'Content-Type' => $pdf['content_type'],
            'Content-Disposition' => 'inline; filename="' . ($name !== '' ? $name : 'invoice') . '.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ] + $headers);
    }

    /** Another branch's invoice is not found (WHIT-2184). */
    private function theirs(int $tenantId, ?int $actor, int $id, string $permission): void
    {
        $scope = $this->branches->scope($tenantId, $actor, $permission);
        if ($scope->isLimited() && $this->invoices->row($tenantId, $id, $scope) === null) {
            throw AccountingRejectedException::notFound('Invoice');
        }
    }

    private function workspaceLanguage(int $tenantId): string
    {
        $locale = (string) ($this->settings->effective($tenantId)[SettingsRegistry::LOCALE] ?? 'en');

        return str_starts_with(strtolower(trim($locale)), 'ar') ? 'ar' : 'en';
    }

    private function actingAs(int $tenantId, int $profileId): ActingAs
    {
        $checker = $this->roleChecker;
        $mcpUser = \Whity\Mcp\Auth\McpCallerScope::active();

        return new ActingAs(
            $tenantId,
            $profileId,
            static fn (string $permission): bool => $checker !== null
                && $checker->hasPermissionForProfile($profileId, $permission, $tenantId)
                && \Whity\Mcp\Auth\McpCallerScope::permits($mcpUser, $permission, str_ends_with($permission, ':read')),
        );
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, string $area, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for invoices', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (AccountingRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[AccountingInvoicePapersApiHandler] ' . $area . ' failed', $e);

            return Response::error('Something went wrong with the invoice. Try again.', 500);
        }
    }
}
