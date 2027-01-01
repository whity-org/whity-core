<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Delegation\StandInNotice;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * "I'm away" (OR.1):
 *
 *   GET    /api/me/away        the caller's open away period, or null
 *   PUT    /api/me/away        hand over: dates, who decides, what goes to them, a message
 *   DELETE /api/me/away        back early: ends it at once
 *   GET    /api/away-periods   everyone's, for the Delegations list (delegation:manage)
 *
 * The /api/me routes are session-gated and self-scoped: a person sets only
 * their own, from their own account. Nobody can make someone else away.
 */
final class AwayApiHandler
{
    private ?StandInNotice $notice = null;

    public function __construct(
        private readonly AwayService $away,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /** Whoever is chosen hears of it (WHIT-2134). Set later: the notifier is built after this. */
    public function notifyWith(StandInNotice $notice): void
    {
        $this->notice = $notice;
    }

    public function show(Request $request): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }

        $open = $this->away->mayHandOver($caller[0], $caller[1]) ? $this->away->current($caller[0], $caller[1]) : null;

        return Response::json(['data' => $open], 200);
    }

    public function set(Request $request): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        if (!$this->away->mayHandOver($tenantId, $profileId)) {
            return Response::error('Handing over is for the people who work here.', 403, ['code' => 'away_staff_only']);
        }

        $body = JsonBody::parsed($request);
        $delegate = isset($body['delegateProfileId']) && is_numeric($body['delegateProfileId']) ? (int) $body['delegateProfileId'] : 0;
        $covers = is_array($body['covers'] ?? null) ? array_values(array_filter($body['covers'], 'is_string')) : [];

        $before = $this->away->current($tenantId, $profileId);
        $result = $this->away->start(
            $tenantId,
            $profileId,
            $delegate,
            is_string($body['startsOn'] ?? null) ? $body['startsOn'] : '',
            is_string($body['backOn'] ?? null) ? $body['backOn'] : '',
            $covers,
            is_string($body['message'] ?? null) ? $body['message'] : null,
        );

        if (is_string($result)) {
            return Response::error(match ($result) {
                'self'     => 'Choose someone else to decide for you.',
                'delegate' => 'That person isn\'t in this workspace.',
                'covers'   => 'Choose at least one thing to hand over.',
                default    => 'Choose a start day and a later day you\'re back, within a year.',
            }, 422, ['code' => 'away_' . (in_array($result, ['self', 'delegate', 'covers'], true) ? $result : 'dates'), 'reason' => $result]);
        }

        $this->audit?->record('away.started', [
            'tenant_id'   => $tenantId,
            'target_type' => 'away_period',
            'target_id'   => $result['id'],
            'metadata'    => [
                'delegate_profile_id' => $delegate,
                'starts_on'           => $result['startsOn'],
                'back_on'             => $result['backOn'],
                'covers'              => $result['covers'],
            ],
        ]);
        try {
            $this->notice?->named($tenantId, $result, $before);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[away] telling a stand-in they were chosen failed', $e);
        }

        return Response::json(['data' => $result], 200);
    }

    public function end(Request $request): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;

        $before = $this->away->current($tenantId, $profileId);
        if (!$this->away->end($tenantId, $profileId)) {
            return Response::error('You aren\'t away', 404);
        }
        $this->audit?->record('away.ended', [
            'tenant_id'   => $tenantId,
            'target_type' => 'profile',
            'target_id'   => $profileId,
        ]);
        try {
            if ($before !== null) {
                $this->notice?->over($tenantId, $before);
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[away] telling a stand-in that it is over failed', $e);
        }

        return Response::json(['data' => null], 200);
    }

    public function list(Request $request): Response
    {
        $caller = $this->caller($request);
        if ($caller instanceof Response) {
            return $caller;
        }

        return Response::json(['data' => $this->away->listForTenant($caller[0])], 200);
    }

    /** @return array{0: int, 1: int}|Response */
    private function caller(Request $request): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor    = $request->user;
        $profile  = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $profile === null) {
            return Response::error('Unauthenticated', 401);
        }

        return [$tenantId, $profile];
    }
}
