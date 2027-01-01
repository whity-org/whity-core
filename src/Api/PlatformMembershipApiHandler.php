<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Platform\PlatformInput;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformRejectedException;
use Whity\Core\Platform\PlatformSignup;
use Whity\Core\Platform\VendorBilling;
use Whity\Core\Platform\VendorLifecycle;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\UploadedFilePart;
use Whity\Http\UploadedFilePartException;

/**
 * A workspace's own place on a platform (WHIT-1519, design section 45 §4.2, MK.4),
 * under `/api/platform/membership` and `/api/platform/signup`: where it stands,
 * applying, accepting or declining an invitation, and leaving.
 *
 * Gated by `platform:membership` in the router. The workspace is the one the
 * person has open, never one they send, and only a PERSON does these things: they
 * agree to terms on behalf of their workspace, so an agent or an API key can't.
 * The platform is named by its owner's @handle, as its public page is.
 */
final class PlatformMembershipApiHandler
{
    public function __construct(
        private readonly PlatformMembership $membership,
        private readonly VendorLifecycle $lifecycle,
        private readonly PlatformSignup $signup,
        private readonly TenantHostRepository $tenants,
        private readonly SharedStoreInterface $store,
        private readonly ?VendorBilling $billing = null,
    ) {
    }

    public function show(Request $request): Response
    {
        return $this->run(fn (int $tenantId): array => $this->now($tenantId));
    }

    /** @param array<string, string> $params */
    public function accept(Request $request, array $params): Response
    {
        return $this->asPerson($request, function (int $tenantId, int $profileId) use ($request, $params): array {
            $terms = JsonBody::parsed($request)['terms'] ?? null;
            $this->lifecycle->accept($tenantId, (int) $params['id'], is_string($terms) ? $terms : '', $profileId);

            return $this->now($tenantId);
        });
    }

    /** @param array<string, string> $params */
    public function decline(Request $request, array $params): Response
    {
        return $this->asPerson($request, function (int $tenantId, int $profileId) use ($params): array {
            $this->lifecycle->decline($tenantId, (int) $params['id'], $profileId);

            return $this->now($tenantId);
        });
    }

    public function leave(Request $request): Response
    {
        return $this->asPerson($request, function (int $tenantId, int $profileId): array {
            $this->lifecycle->leave($tenantId, $profileId);

            return $this->now($tenantId);
        });
    }

    /** Where a person of the vendor pays for its plan: the payment provider's page. */
    public function pay(Request $request): Response
    {
        return $this->payment($request, fn (int $tenantId, int $profileId): array => [
            'url' => $this->billing?->checkout($tenantId, $profileId) ?? throw PlatformRejectedException::conflict('nothing_to_pay', 'There is nothing to pay for now.'),
        ]);
    }

    /** Ask the payment provider again, after paying or when something looks wrong. */
    public function refreshPayment(Request $request): Response
    {
        return $this->payment($request, function (int $tenantId): array {
            $this->billing?->refresh($tenantId);

            return $this->now($tenantId);
        });
    }

    /** @param array<string, string> $params */
    public function signup(Request $request, array $params): Response
    {
        return $this->run(fn (int $tenantId): array => $this->signup->view($this->owner($params), $tenantId));
    }

    /** @param array<string, string> $params */
    public function apply(Request $request, array $params): Response
    {
        return $this->asPerson($request, function (int $tenantId, int $profileId) use ($request, $params): array|Response {
            $limited = RateLimits::platformApplyPerPerson()->take($this->store, 'platform:apply:' . $profileId);
            if ($limited !== null) {
                return $limited;
            }
            $owner = $this->owner($params);
            $this->signup->apply($owner, $tenantId, $profileId, JsonBody::parsed($request));

            return $this->now($tenantId);
        }, 201);
    }

    /** @param array<string, string> $params */
    public function upload(Request $request, array $params): Response
    {
        return $this->asPerson($request, function (int $tenantId, int $profileId) use ($request, $params): array|Response {
            $owner = $this->owner($params);
            $asked = $this->signup->filesAsked($owner);
            $limited = RateLimits::platformUploadPerPerson($asked)->take($this->store, 'platform:upload:' . $profileId);
            if ($limited !== null) {
                return $limited;
            }
            $limited = RateLimits::publicFormUploadPerForm($asked)->take($this->store, 'platform:upload:to:' . $owner);
            if ($limited !== null) {
                return $limited;
            }
            try {
                $file = UploadedFilePart::read($request, 'file');
            } catch (UploadedFilePartException $e) {
                return Response::error($e->clientMessage, $e->status, $e->status === 422 ? ['code' => 'upload_big'] : []);
            }

            return $this->signup->upload($owner, $tenantId, $profileId, $file);
        }, 201);
    }

    // ---- helpers ----

    /** @return array<string, mixed> */
    private function now(int $tenantId): array
    {
        return $this->membership->of($tenantId) + ($this->billing?->ofWorkspace($tenantId) ?? ['payment' => null, 'still_charged' => []]);
    }

    /** @param \Closure(int, int): array<string, mixed> $work */
    private function payment(Request $request, \Closure $work): Response
    {
        return $this->asPerson($request, fn (int $tenantId, int $profileId): array|Response => RateLimits::platformPaymentPerPerson()->take($this->store, 'platform:payment:' . $profileId)
            ?? $work($tenantId, $profileId));
    }

    /** @param array<string, string> $params */
    private function owner(array $params): int
    {
        $id = $this->tenants->findIdBySlug(strtolower($params['handle'] ?? ''));

        return $id !== null && $id > 0 ? $id : throw PlatformRejectedException::notFound('Platform');
    }

    /** @param \Closure(int, int): (array<string, mixed>|Response) $work */
    private function asPerson(Request $request, \Closure $work, int $status = 200): Response
    {
        $profileId = $request->user->profile_id ?? null;
        if (!is_int($profileId)) {
            return Response::error('A person has to do this for their workspace.', 403);
        }

        return $this->run(static fn (int $tenantId): array|Response => $work($tenantId, $profileId), $status);
    }

    /** @param \Closure(int): (array<string, mixed>|Response) $work */
    private function run(\Closure $work, int $status = 200): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('A workspace joins a platform. Open one first.', 403);
        }
        try {
            $done = $work($tenantId);

            return $done instanceof Response ? $done : Response::json(['data' => PlatformInput::answer($done)], $status);
        } catch (PlatformRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PlatformMembershipApiHandler] failed', $e);

            return Response::error('Something went wrong with the platform. Try again.', 500);
        }
    }
}
