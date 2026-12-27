<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Crm\DealViewer;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\DocumentIssueRefused;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Print\ProposalDocuments;
use Whity\Core\Proposals\ProposalAnswers;
use Whity\Core\Proposals\ProposalDelivery;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\Rates;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\UploadedFilePart;
use Whity\Http\UploadedFilePartException;

/**
 * Proposals and the hourly rate they are priced at (WHIT-1479, design section
 * 44 §5, §7, §10), under `/api/proposals`: drafting, picking options, sending
 * as one quote per phase, and recording what the customer said.
 *
 * Every route is gated in the router: reading with `proposals:read`, changing
 * and sending with `proposals:write`, approving a rate with
 * `proposals:rates`. An agent's change is a suggestion its person accepts (no
 * write declares an undo).
 */
final class ProposalsApiHandler
{
    /**
     * @param \Closure(int, ?int): DealViewer $viewer which deals a person sees, for putting a proposal on one
     * @param (\Closure(int, int): ActingAs)|null $actingAs workspace, person; for printing
     */
    public function __construct(
        private readonly Proposals $proposals,
        private readonly Rates $rates,
        private readonly \Closure $viewer,
        private readonly ProposalDelivery $delivery,
        private readonly ?ProposalAnswers $answers = null,
        private readonly ?ProposalDocuments $documents = null,
        private readonly ?\Closure $actingAs = null,
    ) {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, function (int $tenantId) use ($request): Response {
            $q = self::query($request);
            $id = static fn (string $name): ?int => ctype_digit($q[$name] ?? '') ? (int) $q[$name] : null;

            return Response::json($this->proposals->list($tenantId, [
                'status' => ($q['status'] ?? '') === '' ? null : $q['status'], 'contact_id' => $id('contact_id'), 'deal_id' => $id('deal_id'), 'q' => $q['q'] ?? null,
            ], $id('limit') ?? 50, $id('offset') ?? 0));
        });
    }

    public function create(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);
            $key = $body['idempotency_key'] ?? null;
            $made = $this->proposals->create($tenantId, $actor, $body, ['idempotency_key' => is_string($key) && $key !== '' ? $key : null], ($this->viewer)($tenantId, $actor));

            return Response::json(['data' => $this->seen($tenantId, $actor, $made['proposal']), 'skipped' => $made['skipped']], $made['repeated'] ? 200 : 201);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->seen($tenantId, $actor, $this->proposals->get($tenantId, (int) $params['id']))]));
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->seen($tenantId, $actor, $this->proposals->update($tenantId, (int) $params['id'], JsonBody::parsed($request), ($this->viewer)($tenantId, $actor))),
        ]));
    }

    /** @param array<string, string> $params */
    public function addItem(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => $this->picked($tenantId, $actor, $this->proposals->addItem($tenantId, (int) $params['id'], JsonBody::parsed($request))));
    }

    /** @param array<string, string> $params */
    public function changeItem(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->seen($tenantId, $actor, $this->proposals->changeItem($tenantId, (int) $params['id'], (int) $params['optionId'], JsonBody::parsed($request))),
        ]));
    }

    /** @param array<string, string> $params */
    public function removeItem(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => $this->picked($tenantId, $actor, $this->proposals->removeItem(
            $tenantId, (int) $params['id'], (int) $params['optionId'], (self::query($request)['with_dependents'] ?? '') === 'true'
        )));
    }

    /** @param array<string, string> $params */
    public function refresh(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->seen($tenantId, $actor, $this->proposals->refresh($tenantId, (int) $params['id'], self::flag($body, 'rate', true), self::flag($body, 'versions', true)))]);
        });
    }

    /** @param array<string, string> $params */
    public function send(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $sent = $this->delivery->send($tenantId, (int) $params['id'], $actor, self::flag($body, 'confirm_stale', false), self::flag($body, 'email', true));

            return Response::json(['data' => $this->seen($tenantId, $actor, $sent['proposal']), 'sent' => $sent['sent'], 'link' => $sent['link'], 'document_id' => $sent['document_id'], 'emailed' => $sent['emailed']]);
        });
    }

    /** @param array<string, string> $params */
    public function reopen(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->seen($tenantId, $actor, $this->proposals->reopen($tenantId, (int) $params['id'], $actor))]));
    }

    /** @param array<string, string> $params */
    public function cancel(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->seen($tenantId, $actor, $this->proposals->cancel($tenantId, (int) $params['id'], $actor))]));
    }

    /** @param array<string, string> $params */
    public function newLink(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => ['link' => $this->delivery->newLink($tenantId, (int) $params['id'])]]));
    }

    /** @param array<string, string> $params */
    public function decide(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (!is_bool($body['accepted'] ?? null)) {
                throw ProposalsRejectedException::field('accepted', 'accepted is true or false');
            }
            $text = static fn (string $field): string => is_string($body[$field] ?? null) ? $body[$field] : '';

            return Response::json(['data' => $this->seen($tenantId, $actor, $this->proposals->decide(
                $tenantId, (int) $params['id'], (int) $params['phaseId'], $body['accepted'], $text('name'), $text('reason'), $actor, false
            ))]);
        });
    }

    /**
     * A phase signed on paper, with the scan: a multipart form with `file` and `name`.
     *
     * @param array<string, string> $params
     */
    public function acceptOnPaper(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            if ($actor === null || $this->answers === null) {
                return Response::error('Sign in to record a signed copy', 403);
            }
            try {
                $part = UploadedFilePart::read($request, 'file');
            } catch (UploadedFilePartException $e) {
                return Response::error($e->clientMessage, $e->status);
            }
            return Response::json(['data' => $this->seen($tenantId, $actor, $this->answers->acceptOnPaper(
                $tenantId, (int) $params['id'], (int) $params['phaseId'], UploadedFilePart::text($request, 'name'), ['bytes' => $part['bytes'], 'filename' => $part['filename']], $actor
            ))]);
        });
    }

    /** @param array<string, string> $params */
    public function evidence(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => $this->answers === null
            ? Response::error('Not kept here', 404)
            : Response::json(['data' => $this->answers->evidence($tenantId, (int) $params['id'], (int) $params['phaseId'])]));
    }

    /** @param array<string, string> $params */
    public function scan(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($params): Response {
            if ($this->answers === null) {
                return Response::error('Not kept here', 404);
            }
            $file = $this->answers->scan($tenantId, (int) $params['id'], (int) $params['phaseId']);
            $name = preg_replace('/[^\x20-\x7e]/', '_', str_replace(['"', '\\', "\r", "\n"], '', $file['filename'])) ?? 'scan';

            return new Response(200, $file['bytes'], [
                'Content-Type' => $file['content_type'], 'Content-Disposition' => 'attachment; filename="' . $name . '"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }

    /**
     * The proposal's PDF: the copy it went out as, or a working copy of a
     * draft. JSON naming the document, with 202, where this instance can't
     * make PDFs.
     *
     * @param array<string, string> $params
     */
    public function print(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params): Response {
            if ($actor === null || $this->documents === null || $this->actingAs === null) {
                return Response::error('Printing needs a person signed in', 403);
            }
            try {
                $printed = $this->documents->print(($this->actingAs)($tenantId, $actor), (int) $params['id']);
            } catch (DocumentIssueRefused $e) {
                return Response::error($e->clientMessage, $e->status, ['code' => $e->reason] + $e->details);
            }
            if ($printed['pdf'] === null) {
                return Response::json(['data' => ['document_id' => $printed['document_id'], 'pdf' => false]], 202);
            }

            return new Response(200, $printed['pdf']['bytes'], [
                'Content-Type' => $printed['pdf']['content_type'], 'Content-Disposition' => 'inline; filename="proposal-' . (int) $params['id'] . '.pdf"',
                'X-Document-Id' => (string) $printed['document_id'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }

    /** @param array<string, string> $params */
    public function rate(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => [
            'current' => $this->rates->current($tenantId, (int) $params['id']), 'proposed' => $this->rates->proposed($tenantId, (int) $params['id']), 'history' => $this->rates->history($tenantId, (int) $params['id']),
        ]]));
    }

    /** @param array<string, string> $params */
    public function approveRate(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->rates->approve($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor)], 201));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $proposal
     * @return array<string, mixed>
     */
    private function seen(int $tenantId, ?int $actor, array $proposal): array
    {
        return $this->proposals->seenBy($tenantId, $proposal, ($this->viewer)($tenantId, $actor));
    }

    /** @param array{proposal: array<string, mixed>, added: list<string>, removed: list<string>} $result */
    private function picked(int $tenantId, ?int $actor, array $result): Response
    {
        return Response::json(['data' => $this->seen($tenantId, $actor, $result['proposal']), 'added' => $result['added'], 'removed' => $result['removed']]);
    }

    /** @param array<string, mixed> $body */
    private static function flag(array $body, string $field, bool $default): bool
    {
        $value = $body[$field] ?? $default;
        if (!is_bool($value)) {
            throw ProposalsRejectedException::field($field, $field . ' is true or false');
        }

        return $value;
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for proposals', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (ProposalsRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ProposalsApiHandler] failed', $e);

            return Response::error('Something went wrong with the proposal. Try again.', 500);
        }
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }
}
