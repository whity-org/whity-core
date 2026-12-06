<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * An issuer whose wallet calls back (SDK 1.201). A customer's phone fetches its
 * card and asks for the latest one, and it has no session to do that with.
 *
 * Core answers GET, POST and DELETE under
 * `<APP_URL>` + {@see PATH} + `<workspace id>/<issuer key>/<anything>`
 * by calling {@see answer()}. The address is public: whoever calls it is nobody
 * until the issuer has checked a secret of its own, in the path or a header.
 */
interface WalletPassServer extends WalletPassIssuer
{
    public const PATH = '/api/v1/public/wallet-cards/';

    /**
     * @param string $path what comes after the issuer's key, without a leading `/`
     * @param array<string, string> $query
     * @return Response the same 404 for a card that doesn't exist and for a wrong secret
     */
    public function answer(int $tenantId, string $path, array $query, Request $request): Response;
}
