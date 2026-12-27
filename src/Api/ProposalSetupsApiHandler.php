<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Crm\DealViewer;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\ProposalDelivery;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Proposals\SetupLinks;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * A template's questions sent to customers (WHIT-1488, design section 44 §12
 * P6), under `/api/proposals/setups`: those still waiting, sending one, a new
 * link and withdrawing it. Gated in the router: reading with
 * `proposals:read`, the rest with `proposals:write`. The customer's side is
 * {@see PublicProposalsApiHandler}.
 */
final class ProposalSetupsApiHandler
{
    /** @param \Closure(int, ?int): DealViewer $viewer which deals a person sees */
    public function __construct(
        private readonly SetupLinks $setups,
        private readonly ProposalDelivery $delivery,
        private readonly \Closure $viewer,
    ) {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor): Response {
            $viewer = ($this->viewer)($tenantId, $actor);

            return Response::json(['data' => array_map(fn (array $setup): array => $this->setups->seenBy($tenantId, $setup, $viewer), $this->setups->open($tenantId))]);
        });
    }

    public function create(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            $body = JsonBody::parsed($request);

            return $this->sent($tenantId, $actor, $this->setups->create($tenantId, $actor, $body, ($this->viewer)($tenantId, $actor)), ($body['email'] ?? true) === true, 201);
        });
    }

    /** @param array<string, string> $params */
    public function link(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => $this->sent(
            $tenantId, $actor, $this->setups->newLink($tenantId, (int) $params['id']), (JsonBody::parsed($request)['email'] ?? false) === true, 200
        ));
    }

    /** @param array<string, string> $params */
    public function withdraw(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($params): Response {
            $this->setups->withdraw($tenantId, (int) $params['id']);

            return Response::json(['data' => $this->setups->seenBy($tenantId, $this->setups->get($tenantId, (int) $params['id']), ($this->viewer)($tenantId, $actor))]);
        });
    }

    /** @param array{setup: array<string, mixed>, token: string} $made */
    private function sent(int $tenantId, ?int $actor, array $made, bool $email, int $status): Response
    {
        return Response::json(['data' => $this->setups->seenBy($tenantId, $made['setup'], ($this->viewer)($tenantId, $actor))] + $this->delivery->questions($tenantId, $made['setup'], $made['token'], $email), $status)
            ->withHeaders(['Cache-Control' => 'no-store']);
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

            return $work($tenantId, is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null);
        } catch (ProposalsRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ProposalSetupsApiHandler] failed', $e);

            return Response::error('Something went wrong with the questions. Try again.', 500);
        }
    }
}
