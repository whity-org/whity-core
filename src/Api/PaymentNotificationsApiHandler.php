<?php

declare(strict_types=1);

namespace Whity\Api;

use Throwable;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Payments\Gateways;
use Whity\Core\Payments\PaymentIntents;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\CredentialRefusal;
use Whity\Sdk\Payments\PaymentGatewayException;

/**
 * A provider tells a workspace about a payment (WHIT-1518, design section 45
 * §7.6): `POST /api/webhooks/payments/{gateway}?key=…`.
 *
 * Nobody is signed in. The key only says which workspace it is for; what is
 * trusted is the provider's signature over the raw body, which the gateway
 * checks with that workspace's own secret before anything is read. An answer of
 * 200 says "don't send it again", so it is also given to what we have already,
 * and to what isn't about a payment here. Anything else is sent again.
 */
final class PaymentNotificationsApiHandler
{
    public function __construct(
        private readonly PaymentIntents $payments,
        private readonly Gateways $gateways,
    ) {
    }

    /** @param array<string, string> $params */
    public function receive(Request $request, array $params): Response
    {
        $gateway = (string) ($params['gateway'] ?? '');
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $key = $query['key'] ?? $_GET['key'] ?? null;
        $tenantId = is_string($key) ? $this->gateways->workspaceFor($gateway, $key) : null;
        if ($tenantId === null || $this->gateways->get($gateway) === null) {
            return Response::error('Not found', 404);
        }
        try {
            return Response::json(['data' => ['received' => $this->payments->receive($tenantId, $gateway, $request->getBody(), $request->getHeaders())]]);
        } catch (PaymentGatewayException $e) {
            ScrubbedErrorLog::failure('[payments] a notification from ' . $gateway . ' was not taken', $e);

            // Never why: that would help someone who is guessing.
            return $e->reason === PaymentGatewayException::UNVERIFIED
                ? CredentialRefusal::error('This notification could not be verified')
                : Response::error('Send it again in a moment', 409);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[payments] a notification from ' . $gateway . ' could not be applied', $e);

            return Response::error('Send it again in a moment', 500);
        }
    }
}
