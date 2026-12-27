<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Branding\BrandingService;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\ProposalAnswers;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\SetupLinks;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * The customer's proposal, by the link the business sent (WHIT-1480, design
 * section 44 §10, PQ.18-PQ.21): reading it, its PDF, and accepting or
 * declining each phase. No account is needed; the link is the key. The scope
 * link, from the PDF's QR, opens only what each option includes. The link to a
 * template's questions (WHIT-1488) opens them, and takes the answers once.
 *
 * Every read and answer counts against the caller's address.
 */
final class PublicProposalsApiHandler
{
    private const LINK_INVALID = 'This link is not valid any more. Ask the business that sent it for a new one.';

    /** @param \Closure(int): string $workspaceName */
    public function __construct(
        private readonly ProposalAnswers $answers,
        private readonly SharedStoreInterface $store,
        private readonly ?BrandingService $branding,
        private readonly \Closure $workspaceName,
        private readonly ?SetupLinks $setups = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->open($request, $params, 'page', RateLimits::publicQuoteViewPerAddress(), fn (int $tenantId, int $id): Response => $this->page($tenantId, $this->answers->page($tenantId, $id)));
    }

    /** @param array<string, string> $params */
    public function scope(Request $request, array $params): Response
    {
        return $this->open($request, $params, 'scope', RateLimits::publicQuoteViewPerAddress(), fn (int $tenantId, int $id): Response => $this->page($tenantId, $this->answers->scope($tenantId, $id)));
    }

    /** @param array<string, string> $params */
    public function pdf(Request $request, array $params): Response
    {
        return $this->open($request, $params, 'page', RateLimits::publicQuoteViewPerAddress(), fn (int $tenantId, int $id): Response => self::pdfResponse($this->answers->pdf($tenantId, $id)));
    }

    /** @param array{bytes: string, content_type: string, number: string} $pdf */
    public static function pdfResponse(array $pdf): Response
    {
        return new Response(200, $pdf['bytes'], [
            'Content-Type' => $pdf['content_type'],
            'Content-Disposition' => 'inline; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $pdf['number']) . '.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, string> $params */
    public function accept(Request $request, array $params): Response
    {
        return $this->open($request, $params, 'answer', RateLimits::publicQuoteAnswerPerAddress(), fn (int $tenantId, int $id): Response => $this->page(
            $tenantId, $this->answers->accept($tenantId, $id, (int) $params['phaseId'], JsonBody::parsed($request), ClientIp::fromRequest($request))
        ));
    }

    /** @param array<string, string> $params */
    public function decline(Request $request, array $params): Response
    {
        return $this->open($request, $params, 'answer', RateLimits::publicQuoteAnswerPerAddress(), function (int $tenantId, int $id) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $text = static fn (string $field, int $max): string => is_string($body[$field] ?? null) ? mb_substr(trim($body[$field]), 0, $max) : '';

            return $this->page($tenantId, $this->answers->decline($tenantId, $id, (int) $params['phaseId'], $text('name', 200), $text('reason', 1000)));
        });
    }

    /** @param array<string, string> $params */
    public function questions(Request $request, array $params): Response
    {
        return $this->open($request, $params, 'questions', RateLimits::publicQuoteViewPerAddress(), fn (int $tenantId, int $id): Response => $this->page(
            $tenantId, $this->setups?->page($tenantId, $id) ?? []
        ), true);
    }

    /** @param array<string, string> $params */
    public function answerQuestions(Request $request, array $params): Response
    {
        return $this->open($request, $params, 'answer', RateLimits::publicQuoteAnswerPerAddress(), fn (int $tenantId, int $id): Response => $this->page(
            $tenantId, $this->setups?->answer($tenantId, $id, JsonBody::parsed($request)) ?? []
        ), true);
    }

    /** @param array<string, mixed> $view */
    private function page(int $tenantId, array $view): Response
    {
        $name = ($this->workspaceName)($tenantId);
        $brand = null;
        try {
            $brand = $this->branding?->forPublicPage($tenantId, $name);
        } catch (\Throwable) {
            // The page opens without the colours.
        }

        return Response::json(['data' => $view + ['workspace' => ['name' => $name, 'brand' => $brand]]])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, string> $params
     * @param callable(int, int): Response $work workspace, and the proposal or the questions the link opens
     */
    private function open(Request $request, array $params, string $what, RateLimitRule $rule, callable $work, bool $questions = false): Response
    {
        try {
            $ip = ClientIp::fromRequest($request);
            $limited = $ip === null || $ip === '' ? null : $rule->take($this->store, 'proposal:' . $what . ':' . ClientIp::countingKey($ip));
            if ($limited !== null) {
                return $limited;
            }
            $token = (string) ($params['token'] ?? '');
            $found = $questions ? $this->setups?->byToken($token) : $this->answers->byToken($token, $what === 'scope');
            if ($found === null) {
                return Response::error(self::LINK_INVALID, 404);
            }
            if (TenantContext::getTenantId() !== $found['tenant_id']) {
                TenantContext::setTenantId($found['tenant_id']);
            }

            return $work($found['tenant_id'], $found['setup_id'] ?? $found['proposal_id']);
        } catch (ProposalsRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PublicProposalsApiHandler] failed', $e);

            return Response::error('Something went wrong. Please try again.', 500);
        }
    }
}
