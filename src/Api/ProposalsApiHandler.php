<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Crm\DealViewer;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Proposals;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\Rates;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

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
     * @param string $appBase where the customer's page is
     */
    public function __construct(
        private readonly Proposals $proposals,
        private readonly Rates $rates,
        private readonly \Closure $viewer,
        private readonly string $appBase,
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

            return Response::json(['data' => $made['proposal'], 'skipped' => $made['skipped']], $made['repeated'] ? 200 : 201);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->proposals->get($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->proposals->update($tenantId, (int) $params['id'], JsonBody::parsed($request), ($this->viewer)($tenantId, $actor)),
        ]));
    }

    /** @param array<string, string> $params */
    public function addItem(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => self::picked($this->proposals->addItem($tenantId, (int) $params['id'], JsonBody::parsed($request))));
    }

    /** @param array<string, string> $params */
    public function changeItem(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json([
            'data' => $this->proposals->changeItem($tenantId, (int) $params['id'], (int) $params['optionId'], JsonBody::parsed($request)),
        ]));
    }

    /** @param array<string, string> $params */
    public function removeItem(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => self::picked($this->proposals->removeItem(
            $tenantId, (int) $params['id'], (int) $params['optionId'], (self::query($request)['with_dependents'] ?? '') === 'true'
        )));
    }

    /** @param array<string, string> $params */
    public function refresh(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->proposals->refresh($tenantId, (int) $params['id'], self::flag($body, 'rate', true), self::flag($body, 'versions', true))]);
        });
    }

    /** @param array<string, string> $params */
    public function send(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $sent = $this->proposals->send($tenantId, (int) $params['id'], $actor, self::flag(JsonBody::parsed($request), 'confirm_stale', false));

            return Response::json(['data' => $sent['proposal'], 'sent' => $sent['sent'], 'link' => $sent['token'] === null ? null : $this->link($sent['token'])]);
        });
    }

    /** @param array<string, string> $params */
    public function reopen(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->proposals->reopen($tenantId, (int) $params['id'], $actor)]));
    }

    /** @param array<string, string> $params */
    public function cancel(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->proposals->cancel($tenantId, (int) $params['id'], $actor)]));
    }

    /** @param array<string, string> $params */
    public function newLink(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => ['link' => $this->link($this->proposals->newLink($tenantId, (int) $params['id']))]]));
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

            return Response::json(['data' => $this->proposals->decide(
                $tenantId, (int) $params['id'], (int) $params['phaseId'], $body['accepted'], $text('name'), $text('reason'), $actor, false
            )]);
        });
    }

    /** @param array<string, string> $params */
    public function rate(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => [
            'current' => $this->rates->current($tenantId, (int) $params['id']), 'history' => $this->rates->history($tenantId, (int) $params['id']),
        ]]));
    }

    /** @param array<string, string> $params */
    public function approveRate(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->rates->approve($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor)], 201));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function link(string $token): string
    {
        return rtrim($this->appBase, '/') . '/proposal/' . $token;
    }

    /** @param array{proposal: array<string, mixed>, added: list<string>, removed: list<string>} $result */
    private static function picked(array $result): Response
    {
        return Response::json(['data' => $result['proposal'], 'added' => $result['added'], 'removed' => $result['removed']]);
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
