<?php

declare(strict_types=1);

namespace Whity\Core\Apps;

use Closure;
use Whity\Core\Plugin\Store\WhityStoreConnector;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * The Whity Apps licence on this core (whity-desktop ADR 0005, decision 3; WHIT-1602).
 *
 * Whity ID signs the licence; this core only fetches it, keeps the last good one and hands it to
 * its desktops and phones, which verify it against the key they pin. Core never decides whether
 * the apps are licensed: a self-hosted operator could change this file, but not the signature.
 *
 * Two ways to fetch, depending on where this core runs:
 *
 * - A self-hosted installation uses its store connection (WHIT-1003): a fresh store access token
 *   from Whity ID, sent to `<issuer>/apps/licence` with the installation's addresses and its
 *   staff count. One licence for the whole installation.
 * - Whity Cloud (app.whity.dev, `WHITY_APPS_CLOUD_TOKEN` set) asks per workspace with the Cloud
 *   bearer, naming the workspace and its addresses.
 *
 * The staff count is members, not customers or service accounts, the way the seat meter counts
 * them. It is reported each time and compared with the band: over the band warns, never refuses
 * (ADR 0005 decision 2).
 *
 * CACHE. The last good answer is kept in app_settings and served for an hour, or until it is 30
 * minutes from `exp`; then it is fetched again. A failed fetch is retried at most every five
 * minutes and the last good statement is served meanwhile: the apps apply their own offline window
 * to a statement whose `exp` has passed.
 *
 * LICENCE FILE. An air-gapped installation uploads the file Whity ID staff give it for a yearly
 * licence; while its `exp` is ahead it is served instead of fetching.
 */
final class AppsLicence
{
    /** storeFile() refusals, by exception code. */
    public const FILE_NOT_A_LICENCE = 1;
    public const FILE_EXPIRED = 2;

    public const INSTALLATION_KEY = 'apps.licence.installation';
    public const TENANT_PREFIX = 'apps.licence.tenant.';
    public const FILE_KEY = 'apps.licence.file';
    public const PRODUCT = 'whity-apps';

    private const REFRESH_SECONDS = 3600;
    private const REFRESH_BEFORE_EXP = 1800;
    private const RETRY_SECONDS = 300;
    private const MAX_HOSTS = 10;

    private Closure $postJson;
    private Closure $staff;
    private Closure $hosts;
    private Closure $clock;

    /**
     * @param Closure(string, array<string, mixed>, array<string, string>): ?array<mixed> $postJson
     * @param Closure(?int): int $staff staff in one workspace, or in the whole installation for null
     * @param Closure(?int): list<string> $hosts this core's addresses for one workspace, or for all
     */
    public function __construct(
        private readonly GlobalSettingsRepository $globals,
        private readonly WhityStoreConnector $connector,
        Closure $postJson,
        Closure $staff,
        Closure $hosts,
        #[\SensitiveParameter] private readonly ?string $cloudToken = null,
        private readonly string $cloudIssuer = WhityStoreConnector::DEFAULT_ISSUER,
        ?Closure $clock = null,
    ) {
        $this->postJson = $postJson;
        $this->staff = $staff;
        $this->hosts = $hosts;
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** The Cloud bearer from the environment, or null on a self-hosted install. */
    public static function cloudTokenFromEnv(): ?string
    {
        $raw = $_ENV['WHITY_APPS_CLOUD_TOKEN'] ?? getenv('WHITY_APPS_CLOUD_TOKEN');

        return is_string($raw) && strlen(trim($raw)) >= 32 ? trim($raw) : null;
    }

    public static function cloudIssuerFromEnv(): string
    {
        $raw = $_ENV['WHITY_APPS_ISSUER'] ?? getenv('WHITY_APPS_ISSUER');

        return is_string($raw) && str_starts_with(trim($raw), 'https://') ? rtrim(trim($raw), '/') : WhityStoreConnector::DEFAULT_ISSUER;
    }

    public function isCloud(): bool
    {
        return $this->cloudToken !== null;
    }

    /**
     * What a member's app is given: the signed statement (or null when there is none yet), the
     * staff count, and what Whity ID said about it, for showing. The app trusts only `licence`.
     *
     * @return array{licence: ?string, source: string, fetched_at: ?string, staff: int, band: ?int, state: ?string, over_band: bool, problem: ?string}
     */
    public function forWorkspace(int $tenantId): array
    {
        $scope = $this->isCloud() ? $tenantId : null;
        $staff = ($this->staff)($scope);
        $now = ($this->clock)();

        if (!$this->isCloud()) {
            $file = $this->file($now);
            if ($file !== null) {
                return $this->answer($file['jws'], 'file', null, $staff, $file['claims'], null);
            }
        }

        $key = $scope === null ? self::INSTALLATION_KEY : self::TENANT_PREFIX . $scope;
        $cached = $this->cached($key);
        $problem = null;

        if ($cached === null || $this->stale($cached, $now)) {
            if ($cached === null || ($cached['attempted_at'] ?? 0) <= $now - self::RETRY_SECONDS) {
                [$fresh, $problem] = $this->fetch($scope, $staff);
                if ($fresh !== null) {
                    $cached = ['jws' => $fresh, 'fetched_at' => $now, 'attempted_at' => $now];
                } elseif ($cached !== null) {
                    $cached['attempted_at'] = $now;
                }
                if ($cached !== null) {
                    $this->globals->set($key, (string) json_encode($cached, JSON_UNESCAPED_SLASHES));
                }
            } else {
                $problem = 'retrying';
            }
        }

        if ($cached === null) {
            return $this->answer(null, 'none', null, $staff, null, $problem ?? 'unavailable');
        }

        return $this->answer($cached['jws'], 'whity_id', gmdate('c', (int) $cached['fetched_at']), $staff, self::claims($cached['jws']), $problem);
    }

    /**
     * Keeps an uploaded licence file. Refused unless it is a Whity Apps statement whose `exp`
     * is still ahead; its signature is the apps' to check.
     *
     * @return array{band: int, state: string, valid_until: ?string, exp: string}
     */
    public function storeFile(string $jws): array
    {
        $jws = trim($jws);
        $claims = self::claims($jws);
        if ($claims === null) {
            throw new \InvalidArgumentException('That is not a Whity Apps licence file.', self::FILE_NOT_A_LICENCE);
        }
        if ((int) $claims['exp'] <= ($this->clock)()) {
            throw new \InvalidArgumentException('That licence file has expired.', self::FILE_EXPIRED);
        }
        $this->globals->set(self::FILE_KEY, $jws);

        return [
            'band' => (int) ($claims['band'] ?? 0),
            'state' => (string) ($claims['state'] ?? ''),
            'valid_until' => is_string($claims['valid_until'] ?? null) ? $claims['valid_until'] : null,
            'exp' => gmdate('c', (int) $claims['exp']),
        ];
    }

    public function removeFile(): void
    {
        $this->globals->delete(self::FILE_KEY);
    }

    /**
     * The claims of a Whity Apps statement, without checking the signature (the apps do), or null
     * when it is not one.
     *
     * @return array<string, mixed>|null
     */
    public static function claims(string $jws): ?array
    {
        $parts = explode('.', $jws);
        if (count($parts) !== 3 || strlen($jws) > 8192) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $claims = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($claims) || ($claims['product'] ?? null) !== self::PRODUCT || !is_int($claims['exp'] ?? null)) {
            return null;
        }

        return $claims;
    }

    /**
     * @param array<string, mixed>|null $claims
     * @return array{licence: ?string, source: string, fetched_at: ?string, staff: int, band: ?int, state: ?string, over_band: bool, problem: ?string}
     */
    private function answer(?string $jws, string $source, ?string $fetchedAt, int $staff, ?array $claims, ?string $problem): array
    {
        $band = is_int($claims['band'] ?? null) ? $claims['band'] : null;

        return [
            'licence' => $jws,
            'source' => $source,
            'fetched_at' => $fetchedAt,
            'staff' => $staff,
            'band' => $band,
            'state' => is_string($claims['state'] ?? null) ? $claims['state'] : null,
            'over_band' => $band !== null && $band > 0 && $staff > $band,
            'problem' => $problem,
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string} the statement, or why there is none
     */
    private function fetch(?int $tenantId, int $staff): array
    {
        $hosts = array_slice(array_values(array_unique(($this->hosts)($tenantId))), 0, self::MAX_HOSTS);
        if ($hosts === []) {
            return [null, 'no_address'];
        }

        if ($this->isCloud()) {
            $url = $this->cloudIssuer . '/apps/licence';
            $body = ['workspace' => $tenantId, 'hosts' => $hosts, 'staff' => $staff];
            $token = (string) $this->cloudToken;
        } else {
            $status = $this->connector->status();
            if (!($status['connected'] ?? false) || !is_string($status['store_host'] ?? null) || !is_string($status['issuer'] ?? null)) {
                return [null, 'not_connected'];
            }
            $token = $this->connector->accessTokenFor($status['store_host']);
            if ($token === null) {
                return [null, 'not_connected'];
            }
            $url = rtrim($status['issuer'], '/') . '/apps/licence';
            $body = ['hosts' => $hosts, 'staff' => $staff];
        }

        try {
            $response = ($this->postJson)($url, $body, ['Authorization' => 'Bearer ' . $token]);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[AppsLicence] fetch refused', $e);

            return [null, 'unreachable'];
        }

        $jws = is_array($response) && is_string($response['licence'] ?? null) ? $response['licence'] : null;
        if ($jws === null || self::claims($jws) === null) {
            $error = is_array($response) && is_string($response['error'] ?? null) ? $response['error'] : 'unreachable';

            return [null, $error];
        }

        return [$jws, null];
    }

    /** @param array{jws: string, fetched_at: int} $cached */
    private function stale(array $cached, int $now): bool
    {
        $claims = self::claims($cached['jws']);

        return $claims === null
            || $cached['fetched_at'] <= $now - self::REFRESH_SECONDS
            || (int) $claims['exp'] - $now < self::REFRESH_BEFORE_EXP;
    }

    /** @return array{jws: string, fetched_at: int, attempted_at?: int}|null */
    private function cached(string $key): ?array
    {
        $raw = $this->globals->get($key);
        $value = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($value) || !is_string($value['jws'] ?? null) || !is_int($value['fetched_at'] ?? null)) {
            return null;
        }

        return [
            'jws' => $value['jws'],
            'fetched_at' => $value['fetched_at'],
            'attempted_at' => is_int($value['attempted_at'] ?? null) ? $value['attempted_at'] : $value['fetched_at'],
        ];
    }

    /** @return array{jws: string, claims: array<string, mixed>}|null */
    private function file(int $now): ?array
    {
        $raw = $this->globals->get(self::FILE_KEY);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $claims = self::claims($raw);
        if ($claims === null || (int) $claims['exp'] <= $now) {
            return null;
        }

        return ['jws' => $raw, 'claims' => $claims];
    }
}
