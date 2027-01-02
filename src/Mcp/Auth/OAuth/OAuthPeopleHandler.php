<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use PDO;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\AiAppMatch;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\WhityIdConnector;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;

/**
 * The two things the sign-in provider may ask when the operator lets it match
 * people by email for their AI apps (WHIT-2340, {@see AiAppMatch}):
 *
 *  - POST /api/v1/oauth/link: the person pressed Allow there; link their account
 *    here. Everything {@see OAuthWorkspacesHandler} was asked about before is
 *    checked again, in the transaction that saves the link, with the person's
 *    row locked. `{"linked": false}` never says why.
 *  - GET /api/v1/identity/people: who the provider may know, a page at a time.
 *
 * Trust is the issuer's published key ({@see IssuerJwtVerifier}), as for the
 * workspace question. Each route has its own `typ` and `aud`, so a token for one
 * is no use at another, and a link token works once: its `jti` is kept.
 *
 * Both answer 404 while the operator's choice is off. Neither creates an account
 * or a session. Public routes for the tenant middleware (they are about a
 * person, not a workspace), and never MCP tools.
 */
final class OAuthPeopleHandler
{
    public const LINK_PATH = '/api/oauth/link';
    public const LINK_VERSIONED_PATH = '/api/v1/oauth/link';
    public const LINK_TYPE = 'whity-link+jwt';
    public const LINK_MAX_LIFETIME_SECONDS = 60;

    public const PEOPLE_PATH = '/api/identity/people';
    public const PEOPLE_VERSIONED_PATH = '/api/v1/identity/people';
    public const PEOPLE_TYPE = 'whity-people+jwt';
    public const PEOPLE_MAX_LIFETIME_SECONDS = 120;
    public const PEOPLE_PAGE = 200;

    /** What a used `jti` is kept as, beside the account events. */
    private const EVENT = 'app.link';

    /**
     * @param IssuerJwtVerifier|null $verifier Null when OAuth is off.
     * @param string                 $appUrl   APP_URL, which every audience starts with.
     */
    public function __construct(
        private readonly ?IssuerJwtVerifier $verifier,
        private readonly string $appUrl,
        private readonly PDO $db,
        private readonly AiAppMatch $match,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {}

    public static function fromEnv(
        ProtectedResource $resource,
        string $appUrl,
        HttpClient $http,
        JwksProvider $jwks,
        PDO $db,
        AiAppMatch $match,
        ?OAuthIssuer $issuer = null,
        ?AuditLoggerInterface $audit = null,
    ): self {
        return new self(IssuerJwtVerifier::fromEnv($resource, $http, $jwks, $issuer), $appUrl, $db, $match, $audit);
    }

    /**
     * POST /api/v1/oauth/link
     *
     * @param array<string, mixed> $params
     */
    public function link(Request $request, array $params = []): Response
    {
        $issuer = $this->issuerWhenOn();
        if ($issuer === null) {
            return self::notFound();
        }
        $claims = $this->claims($request, self::LINK_VERSIONED_PATH, self::LINK_TYPE, self::LINK_MAX_LIFETIME_SECONDS);
        $jti = $claims['jti'] ?? null;
        $subject = $claims['sub'] ?? null;
        if (!is_string($jti) || $jti === '' || strlen($jti) > 64 || !is_string($subject) || $subject === '' || strlen($subject) > 255) {
            return self::unauthorized();
        }
        $email = OAuthWorkspacesHandler::provenEmail((array) $claims);

        $this->db->beginTransaction();
        try {
            // identity_account_events is a sanctioned GLOBAL table. Hashed, so
            // a link's id and an account event's id can never be the same row.
            $once = $this->db->prepare(
                'INSERT INTO identity_account_events (jti, event, received_at) VALUES (?, ?, CURRENT_TIMESTAMP)
                 ON CONFLICT (jti) DO NOTHING'
            );
            $once->execute([hash('sha256', self::EVENT . ':' . $jti), self::EVENT]);
            if ($once->rowCount() !== 1) {
                $this->db->rollBack();

                return self::unauthorized();
            }
            $linked = $this->save($issuer, $subject, $email);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            ScrubbedErrorLog::write('[oauth] an account could not be linked for AI apps: ' . $e::class);

            // Nothing was kept, the jti included. The provider tries again with a new one.
            return Response::error('Service unavailable', 503)->withHeaders(['Cache-Control' => 'no-store']);
        }

        return Response::json(['linked' => $linked])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /**
     * GET /api/v1/identity/people?after=&limit=
     *
     * @param array<string, mixed> $params
     */
    public function people(Request $request, array $params = []): Response
    {
        if ($this->issuerWhenOn() === null) {
            return self::notFound();
        }
        if ($this->claims($request, self::PEOPLE_VERSIONED_PATH, self::PEOPLE_TYPE, self::PEOPLE_MAX_LIFETIME_SECONDS) === null) {
            return self::unauthorized();
        }

        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $query += $_GET;
        $after = $query['after'] ?? '';
        $limit = $query['limit'] ?? (string) self::PEOPLE_PAGE;
        if (!is_string($after) || preg_match('/^\d{0,18}$/D', $after) !== 1 || !is_string($limit) || preg_match('/^\d{1,9}$/D', $limit) !== 1) {
            return Response::error('after or limit is not valid', 400)->withHeaders(['Cache-Control' => 'no-store']);
        }

        return Response::json($this->match->people((int) $after, max(1, min(self::PEOPLE_PAGE, (int) $limit))))
            ->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** In the caller's transaction. True when this person is linked afterwards. */
    private function save(string $issuer, string $subject, ?string $email): bool
    {
        $identities = new ExternalIdentityRepository($this->db);
        $existing = $identities->findGlobalByIssuerSubject($issuer, $subject);
        if ($existing !== null) {
            return $this->match->holds($existing);
        }
        $profileId = $email === null ? null : $this->match->find($issuer, $email);
        if ($email === null || $profileId === null) {
            return false;
        }

        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1). Held until the
        // link is saved, so two requests can't link two accounts to one person.
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '';
        $this->db->prepare('SELECT id FROM profiles WHERE id = ?' . $lock)->execute([$profileId]);
        if ($this->match->find($issuer, $email) !== $profileId) {
            return false;
        }

        $providerKey = $this->providerKey($issuer);
        $id = $identities->link($profileId, $providerKey, $issuer, $subject, $email, linkedVia: ExternalIdentityRepository::VIA_AI_APP);
        $this->audit?->record('auth.identity.linked', [
            'tenant_id'     => 0,
            'actor_user_id' => $profileId,
            'target_type'   => 'external_identity',
            'target_id'     => $id,
            'metadata'      => ['provider_key' => $providerKey, 'via' => ExternalIdentityRepository::VIA_AI_APP],
        ]);

        return true;
    }

    /** What the operator calls this issuer, so the person's own card shows its name. */
    private function providerKey(string $issuer): string
    {
        $keys = [];
        foreach ((new IdentityProviderRepository($this->db))->listForTenant(SettingsService::SYSTEM_TENANT_ID) as $provider) {
            if (rtrim(trim((string) $provider['issuer']), '/') === rtrim($issuer, '/')) {
                $keys[] = (string) $provider['provider_key'];
            }
        }

        return in_array(WhityIdConnector::SSO_KEY, $keys, true) ? WhityIdConnector::SSO_KEY : ($keys[0] ?? WhityIdConnector::SSO_KEY);
    }

    private function issuerWhenOn(): ?string
    {
        $issuer = $this->verifier?->issuer();

        return $issuer !== null && trim($this->appUrl) !== '' && $this->match->on() ? $issuer : null;
    }

    /** @return array<string, mixed>|null the verified claims */
    private function claims(Request $request, string $path, string $type, int $lifetime): ?array
    {
        if ($this->verifier === null) {
            return null;
        }

        return OAuthWorkspacesHandler::assertion($request, $this->verifier, rtrim(trim($this->appUrl), '/') . $path, $type, $lifetime);
    }

    private static function notFound(): Response
    {
        return Response::error('Not found', 404);
    }

    private static function unauthorized(): Response
    {
        return Response::error('Unauthorized', 401)->withHeaders([
            'WWW-Authenticate' => 'Bearer error="invalid_token"',
            'Cache-Control'    => 'no-store',
        ]);
    }
}
