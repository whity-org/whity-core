<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\RateLimit\ClientIp;
use Whity\Http\JsonBody;
use Whity\Core\Identity\OperatorSignIn;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;

/**
 * POST /api/auth/operator-link — open the one-time sign-in link that
 * `whity-cli auth operator-link <email>` printed (WHIT-1350).
 *
 * The link opens a page that posts the token here, so a chat app previewing
 * the link can't use it up or receive the session. The token is checked,
 * spent, and turned into a session in the system workspace for that operator
 * only. Every opening is audited, refused ones too. The answer sends the page
 * to Settings › Security, where the operator links Whity ID.
 *
 * Works whether or not password sign-in is on: it is the way back in when it
 * is off.
 */
final class OperatorLinkHandler
{
    /** Where the page goes after signing in. */
    public const NEXT = '/settings/security?link=whity_id';

    public function __construct(
        private readonly PDO $pdo,
        private readonly JwtParser $jwt,
        private readonly SharedStoreInterface $store,
        private readonly AuthHandler $auth,
        private readonly AuditLoggerInterface $audit,
    ) {
    }

    public function open(Request $request): Response
    {
        // #2685: throttle operator sign-in link attempts per client IP.
        $ip = ClientIp::fromRequest($request);
        if ($ip !== null && $ip !== '') {
            $bucket = 'oplink:ip:' . hash('sha256', (string) ClientIp::countingKey($ip)) . ':' . intdiv(time(), 60);
            if ($this->store->increment($bucket, 120) > 10) {
                return \Whity\Core\RateLimit\RateLimited::response(60);
            }
        }

        $token = JsonBody::parsed($request)['token'] ?? null;
        if (!is_string($token) || $token === '') {
            return $this->refused($request, 'invalid', null);
        }

        $result = OperatorSignIn::consumeLink($this->pdo, $this->jwt, $this->store, $token);
        if (isset($result['refused'])) {
            return $this->refused($request, $result['refused'], $result['profile_id'] ?? null);
        }
        $profileId = $result['profile_id'];

        $session = $this->auth->completeFederatedLogin($profileId, $this->emailOf($profileId), $request, 0, false);
        if ($session->getStatusCode() !== 200) {
            return $this->refused($request, 'not_operator', $profileId);
        }

        $this->audit->record(OperatorSignIn::AUDIT_USED, [
            'tenant_id' => 0,
            'actor_user_id' => $profileId,
            'target_type' => 'profile',
            'target_id' => $profileId,
        ]);

        $body = json_decode($session->getBody(), true);
        $data = is_array($body) ? $body : [];
        $data['next'] = self::NEXT;

        return new Response(200, (string) json_encode($data), $session->getHeaders());
    }

    private function refused(Request $request, string $reason, ?int $profileId): Response
    {
        // Whoever opens a refused link is not known: a session cookie that came
        // along belongs to someone else's sign-in, not to this link. So the row
        // names no person, like a failed password reset, and keeps the address.
        $this->audit->record(OperatorSignIn::AUDIT_REFUSED, [
            'tenant_id' => 0,
            'actor_user_id' => null,
            'ip_address' => ClientIp::fromRequest($request),
            'target_type' => 'profile',
            'target_id' => $profileId,
            'metadata' => ['reason' => $reason, 'stage' => 'open'],
        ]);

        // One answer for every refusal: the page says the link has expired or
        // was used, and how to get a new one. Never expose the internal reason
        // code to unauthenticated callers (#2685).
        return Response::error(
            'This sign-in link has expired or was already used. Ask for a new one from the server: whity-cli auth operator-link <email>.',
            410,
            ['code' => 'operator_link_invalid'],
        );
    }

    private function emailOf(int $profileId): string
    {
        $stmt = $this->pdo->prepare('SELECT email FROM profile_emails WHERE profile_id = ? ORDER BY is_primary DESC, id ASC LIMIT 1');
        $stmt->execute([$profileId]);
        $email = $stmt->fetchColumn();

        return is_string($email) ? $email : '';
    }
}
