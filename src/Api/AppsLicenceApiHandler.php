<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\TokenValidator;
use Whity\Core\Apps\AppsLicence;
use Whity\Core\Plugin\PluginOperatorGate;
use Whity\Core\Request;
use Whity\Core\Response;

/**
 * The Whity Apps licence for this core's desktops and phones (whity-desktop ADR 0005; WHIT-1602).
 *
 * GET /api/v1/apps/licence: any signed-in person. Answers the statement Whity ID signed (the app
 * verifies it against the key it pins and trusts nothing else here), with the staff count and,
 * for showing, what the statement says.
 *
 * POST and DELETE /api/v1/apps/licence-file: the operator uploads or removes the licence file of
 * an air-gapped installation (a yearly licence). It is one file for every workspace, so it is
 * gated like the store connection: the route's permission, and the operator only.
 */
final class AppsLicenceApiHandler
{
    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly AppsLicence $licence,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $tenantId = $this->activeTenant($request);
        if ($tenantId === null) {
            return Response::error('Unauthenticated', 401);
        }

        return Response::json(['data' => $this->licence->forWorkspace($tenantId)], 200);
    }

    /** @param array<string, string> $params */
    public function uploadFile(Request $request, array $params = []): Response
    {
        if (!PluginOperatorGate::isOperator()) {
            return self::operatorOnly();
        }
        if ($this->licence->isCloud()) {
            return Response::error('Whity Cloud fetches each workspace\'s licence itself.', 409);
        }
        $body = json_decode($request->getBody(), true);
        $jws = is_array($body) && is_string($body['licence'] ?? null) ? $body['licence'] : '';

        try {
            $stored = $this->licence->storeFile($jws);
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getCode() === AppsLicence::FILE_EXPIRED
                ? 'That licence file has expired.'
                : 'That is not a Whity Apps licence file.', 422);
        }

        return Response::json(['data' => $stored], 200);
    }

    /** @param array<string, string> $params */
    public function removeFile(Request $request, array $params = []): Response
    {
        if (!PluginOperatorGate::isOperator()) {
            return self::operatorOnly();
        }
        $this->licence->removeFile();

        return new Response(204);
    }

    private static function operatorOnly(): Response
    {
        return Response::error('The licence file is kept by the platform operator.', 403);
    }

    private function activeTenant(Request $request): ?int
    {
        $claims = $this->tokenValidator->validateAccessToken();
        if ($claims === null) {
            $header = $request->getHeader('Authorization') ?? '';
            if (stripos($header, 'Bearer ') === 0 && trim(substr($header, 7)) !== '') {
                $claims = $this->tokenValidator->validateAccessTokenFromBearer(trim(substr($header, 7)));
            }
        }
        $profileId = $claims['profile_id'] ?? null;
        $tenantId = $claims['active_tenant_id'] ?? null;

        return is_int($profileId) && $profileId > 0 && is_int($tenantId) && $tenantId >= 0 ? $tenantId : null;
    }
}
