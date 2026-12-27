<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Loyalty\WalletIssuers;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\Loyalty\WalletPassServer;

/**
 * Where a customer's phone fetches its loyalty card and asks for the latest one
 * (WHIT-1525): `/api/public/wallet-cards/{workspace}/{issuer}/{path}`.
 *
 * Nobody is signed in. The workspace in the path only says whose issuer to ask;
 * the issuer checks the card's own secret before it answers anything
 * ({@see WalletPassServer}). What isn't there is the same 404 as what isn't set up.
 */
final class WalletCardsApiHandler
{
    /** A phone sends an identifier and a log line or two. */
    private const MAX_BODY_BYTES = 65_536;

    public function __construct(
        private readonly WalletIssuers $issuers,
        private readonly SharedStoreInterface $store,
    ) {
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params): \Whity\Sdk\Http\Response
    {
        $ip = ClientIp::fromRequest($request);
        $limited = $ip === null ? null : RateLimits::walletCardsPerAddress()->take($this->store, 'wallet-cards:ip:' . ClientIp::countingKey($ip));
        if ($limited !== null) {
            return $limited;
        }
        $tenantId = (int) ($params['workspace'] ?? 0);
        \Whity\Core\Tenant\TenantContext::assertOpen($tenantId);
        $key = (string) ($params['issuer'] ?? '');
        $issuer = $tenantId > 0 ? $this->issuers->on($tenantId)[$key] ?? null : null;
        if (!$issuer instanceof WalletPassServer || strlen($request->getBody()) > self::MAX_BODY_BYTES) {
            return Response::error('Not found', 404);
        }
        try {
            parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $given);
            $query = [];
            foreach ($given + $_GET as $name => $value) {
                if (is_string($value)) {
                    $query[(string) $name] = $value;
                }
            }

            return $issuer->answer($tenantId, (string) ($params['path'] ?? ''), $query, $request);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure("[loyalty] {$key} could not answer a phone", $e);

            return Response::error('Try again in a moment', 503);
        }
    }
}
