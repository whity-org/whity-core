<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Http\RequestHost;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\ProblemReports\ProblemReportNotices;
use Whity\Core\ProblemReports\ProblemReports;
use Whity\Core\ProblemReports\PublicPageWorkspace;
use Whity\Core\ProblemReports\ReportFacts;
use Whity\Core\ProblemReports\ReportPicture;
use Whity\Core\ProblemReports\ReportRefused;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;

/**
 * "Report a problem" on a workspace's public page, without signing in
 * (WHIT-2180).
 *
 * WHOSE REPORT IT IS comes from the page in the address of the request
 * ({@see PublicPageWorkspace}), never from the body.
 *
 * ABUSE. 10 an hour from one address, counted before anything is looked up, so
 * it also bounds guessing at keys; 200 a day for one workspace, counted only
 * for reports that are kept. The hidden `website` field and the bot check are
 * the ones the other public pages use.
 *
 * NO MAIL GOES TO THE TYPED ADDRESS from here. Only an admin's answer does.
 */
final class PublicProblemReportsApiHandler
{
    public function __construct(
        private readonly PublicPageWorkspace $pages,
        private readonly ProblemReports $reports,
        private readonly ReportFacts $facts,
        private readonly ProblemReportNotices $notices,
        private readonly BotCheck $bot,
        private readonly SharedStoreInterface $store,
    ) {
    }

    /** @param array<string, string> $params */
    public function send(Request $request, array $params = []): Response
    {
        $limited = $this->limit(RateLimits::publicProblemReportsPerAddress(), 'problem-reports:ip:', ClientIp::limitKey($request) ?? RateLimitRule::IP_UNKNOWN);
        if ($limited !== null) {
            return $limited;
        }
        try {
            [$given, $picture] = ProblemReportsApiHandler::sent($request);
            // The trap: answer like a kept report and keep nothing.
            if (trim(is_string($given['website'] ?? null) ? $given['website'] : '') !== '') {
                return self::received(random_int(1001, 1999), is_string($given['email'] ?? null) && trim($given['email']) !== '');
            }
            $tenantId = $this->pages->find($params['page'] ?? null, $params['key'] ?? '', RequestHost::fromRequest($request));
            if ($tenantId === null) {
                throw new ReportRefused('This page belongs to no workspace, so nobody would read the report.', 422, 'no_workspace');
            }
            if (TenantContext::getTenantId() !== $tenantId) {
                TenantContext::setTenantId($tenantId);
            }
            $email = ReportFacts::email($given['email'] ?? null);
            $facts = $this->facts->from($given, $request->getHeader('User-Agent'), $request->getLanguage());
            $this->checkPerson($request, $given['bot_token'] ?? null);

            $limited = $this->limit(RateLimits::publicProblemReportsPerWorkspaceDay(), 'problem-reports:workspace:', (string) $tenantId);
            if ($limited !== null) {
                return $limited;
            }
            try {
                $report = $this->reports->add($tenantId, null, $email, $facts, $picture === null ? null : ReportPicture::redraw($picture));
            } catch (\Throwable $e) {
                $this->store->decrement(self::key('problem-reports:workspace:', (string) $tenantId));
                throw $e;
            }
        } catch (ReportRefused $e) {
            return ProblemReportsApiHandler::refused($e);
        }
        $this->notices->received($tenantId, $report['number'], null);

        return self::received($report['number'], $email !== null);
    }

    /** @throws ReportRefused */
    private function checkPerson(Request $request, mixed $token): void
    {
        $away = new ReportRefused('Reports can\'t be sent from here right now. Try again later.', 503, 'bot_check_unavailable');
        if (!$this->bot->isReady()) {
            throw $away;
        }
        if (!$this->bot->isRequired()) {
            return;
        }
        if (!is_string($token) || $token === '') {
            // What the page needs to show the check.
            throw new ReportRefused('Confirm that you are a person.', 422, 'bot_check_needed', ['provider' => (string) $this->bot->provider(), 'site_key' => $this->bot->siteKey()]);
        }
        $verdict = $this->bot->verify($token, ClientIp::fromRequest($request));
        if ($verdict === BotCheck::UNREACHABLE) {
            throw $away;
        }
        if ($verdict !== BotCheck::PASSED) {
            throw new ReportRefused('We couldn\'t confirm you are a person. Try again.', 422, 'bot_check_failed');
        }
    }

    private function limit(RateLimitRule $rule, string $prefix, string $subject): ?Response
    {
        return $rule->take($this->store, self::key($prefix, $subject));
    }

    private static function key(string $prefix, string $subject): string
    {
        return $prefix . hash('sha256', $subject);
    }

    /** The number to quote, and no copy: a visitor can't open the report later. */
    private static function received(int $number, bool $answerByEmail): Response
    {
        return Response::json(['data' => ['number' => $number, 'label' => ProblemReports::label($number), 'answer_by_email' => $answerByEmail]], 201)->withHeaders(['Cache-Control' => 'no-store']);
    }
}
