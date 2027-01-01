<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use Closure;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;

/**
 * Connect to Whity ID (WHIT-1623; whity-id `docs/instances-console.md`, the connect flow).
 *
 * A self-hosted installation needs to be registered in Whity ID before its staff can sign in
 * with Whity ID or AI apps can sign in at its `/mcp`. The operator presses Connect to Whity ID in
 * the Sign-in settings, approves it in Whity ID, and comes back to
 * `/admin/settings/whity-id/connected` with a one-time code. The server, never the browser,
 * claims the code with its PKCE verifier and gets the instance's single sign-on client. Nothing
 * is copied by hand and the client secret never passes through the browser.
 *
 * What it keeps:
 * - a global-trust single sign-on provider (system tenant, key `whity_id`) with the client id
 *   and the secret encrypted, an ordinary provider shown and edited where the others are;
 * - the issuer, `whity_id.issuer`, which {@see OAuthIssuer} uses when the environment names
 *   none, so the protected-resource metadata and token checks start at once;
 * - `whity_id.connection`: the instance id, the client id, who connected and the last check;
 * - `whity_id.pending`: an unfinished connect (state hash, PKCE verifier), encrypted, single
 *   use, ten minutes.
 *
 * Check asks Whity ID whether the instance is verified, with the client's own credentials.
 * Disconnect removes the provider and the issuer here, then asks Whity ID to switch the instance
 * off; deleting it stays an owner action in Whity ID's console.
 */
final class WhityIdConnector
{
    public const CONNECTION_KEY = 'whity_id.connection';
    public const PENDING_KEY = 'whity_id.pending';

    /** The single sign-on provider key Whity ID's client is saved under. */
    public const SSO_KEY = 'whity_id';

    /** Where Whity ID returns the operator, on this installation's own origin. */
    public const RETURN_PATH = '/admin/settings/whity-id/connected';

    public const CONNECT_PATH = '/developer/instances/connect';
    public const CLAIM_PATH = '/api/instances/claim';
    public const CHECK_PATH = '/api/instances/check';
    public const DISCONNECT_PATH = '/api/instances/disconnect';

    private const SYSTEM_TENANT_ID = 0;
    private const PENDING_SECONDS = 600;

    private Closure $postForm;
    private Closure $postJson;
    private Closure $clock;

    /**
     * @param string $whityIdUrl The Whity ID issuer to connect to (https).
     * @param string $appUrl     This installation's address (APP_URL): its `/mcp` and its web pages.
     * @param string $frontendBase Where its web pages are served (FRONTEND_URL, else APP_URL).
     * @param string $name       Shown to the operator on Whity ID's connect screen.
     * @param Closure(string, array<string, string>): ?array<mixed>                       $postForm
     * @param Closure(string, array<string, mixed>, array<string, string>): ?array<mixed> $postJson
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly GlobalSettingsRepository $globals,
        private readonly EncryptedSecretStore $secrets,
        private readonly IdentityProviderRepository $providers,
        private readonly OAuthIssuer $issuer,
        private readonly string $whityIdUrl,
        private readonly string $appUrl,
        private readonly string $frontendBase,
        private readonly string $name,
        Closure $postForm,
        Closure $postJson,
        ?Closure $clock = null,
    ) {
        $this->postForm = $postForm;
        $this->postJson = $postJson;
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** The address Whity ID returns the operator to. */
    public function returnUri(): string
    {
        return self::origin($this->appUrl) . self::RETURN_PATH;
    }

    // ── Connecting ──────────────────────────────────────────────────────────

    /**
     * Begin connecting: returns the Whity ID address to send the operator's browser to.
     *
     * @throws WhityIdConnectException
     */
    public function start(?int $actor): string
    {
        $whityId = self::trimmed($this->whityIdUrl);
        if (!str_starts_with($whityId, 'https://')) {
            throw new WhityIdConnectException('Whity ID\'s address must start with https://.', 422, 'whity_id_address');
        }
        $appUrl = self::trimmed($this->appUrl);
        if (!self::isInstanceAddress($appUrl)) {
            throw new WhityIdConnectException(
                'Connecting needs this installation\'s address (APP_URL) to be an https address with no path.',
                422,
                'app_address',
            );
        }
        if (self::origin($this->frontendBase) !== '' && self::origin($this->frontendBase) !== self::origin($appUrl)) {
            throw new WhityIdConnectException(
                'Connecting needs the web app and the API on one address (FRONTEND_URL and APP_URL).',
                422,
                'two_addresses',
            );
        }
        $environment = $this->issuer->fromEnvironment();
        if ($environment !== null && $environment !== $whityId) {
            throw new WhityIdConnectException(
                'Your server\'s configuration names another sign-in service (MCP_OAUTH_ISSUER). Change it there.',
                422,
                'set_by_server',
            );
        }

        $state = self::random();
        $verifier = self::random(48);

        $this->globals->set(self::PENDING_KEY, $this->secrets->encrypt((string) json_encode([
            'state' => hash('sha256', $state),
            'verifier' => $verifier,
            'whity_id' => $whityId,
            'app_url' => $appUrl,
            'actor' => $actor,
            'expires_at' => ($this->clock)() + self::PENDING_SECONDS,
        ], JSON_UNESCAPED_SLASHES)));

        return $whityId . self::CONNECT_PATH . '?' . http_build_query([
            'app_url' => $appUrl,
            'name' => $this->name,
            'return_uri' => $this->returnUri(),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Finish connecting with the code Whity ID sent back: claim it, save the provider and the
     * issuer, then check. Single use: the pending connect is gone whether this succeeds or not.
     *
     * @return array<string, mixed> The new status.
     * @throws WhityIdConnectException
     */
    public function complete(string $code, string $state, ?int $actor): array
    {
        // Checked before the pending connect is used up, so a stray or forged return can't
        // cancel someone else's.
        $pending = $this->pending();
        if ($pending === null || !hash_equals((string) $pending['state'], hash('sha256', $state))) {
            throw new WhityIdConnectException('This connection has expired or was not started here. Connect again.', 422, 'connection_expired');
        }
        if ((int) $pending['expires_at'] < ($this->clock)()) {
            $this->globals->delete(self::PENDING_KEY);
            throw new WhityIdConnectException('This connection has expired or was not started here. Connect again.', 422, 'connection_expired');
        }
        if ($pending['actor'] !== null && ($actor === null || (int) $pending['actor'] !== $actor)) {
            throw new WhityIdConnectException('Finish connecting as the person who started it.', 403, 'another_person');
        }
        $this->globals->delete(self::PENDING_KEY);

        $whityId = (string) $pending['whity_id'];
        $claimed = $this->call($this->postForm, $whityId . self::CLAIM_PATH, [
            'code' => $code,
            'code_verifier' => (string) $pending['verifier'],
            'app_url' => (string) $pending['app_url'],
        ]);

        $issuer = is_string($claimed['issuer'] ?? null) ? self::trimmed($claimed['issuer']) : '';
        $clientId = is_string($claimed['client_id'] ?? null) ? trim($claimed['client_id']) : '';
        $secret = is_string($claimed['client_secret'] ?? null) ? $claimed['client_secret'] : '';
        $ssoKey = $claimed['sso_key'] ?? self::SSO_KEY;
        $instanceId = $claimed['instance_id'] ?? null;
        if ($issuer === '' || $clientId === '' || $secret === '' || strlen($clientId) > 512) {
            throw new WhityIdConnectException('Whity ID did not connect this installation. Connect again.', 502);
        }
        // The issuer is the Whity ID this installation chose to connect to, never one the answer names.
        if ($issuer !== $whityId) {
            throw new WhityIdConnectException('Whity ID answered for another sign-in service. Connect again.', 502);
        }
        if ($ssoKey !== self::SSO_KEY) {
            throw new WhityIdConnectException('Whity ID did not connect this installation. Connect again.', 502);
        }

        $providerId = $this->saveProvider($issuer, $clientId, $secret);
        $this->issuer->save($issuer);

        $now = ($this->clock)();
        $this->saveConnection([
            'issuer' => $issuer,
            'client_id' => $clientId,
            'instance_id' => is_string($instanceId) || is_int($instanceId) ? (string) $instanceId : null,
            'provider_id' => $providerId,
            'connected_at' => $now,
            'connected_by' => $actor,
            'status' => null,
            'reason' => null,
            'checked_at' => null,
        ]);

        return $this->check();
    }

    /**
     * Ask Whity ID whether this instance is verified, and remember the answer.
     *
     * @return array<string, mixed> The new status.
     * @throws WhityIdConnectException When not connected.
     */
    public function check(): array
    {
        $connection = $this->connection();
        if ($connection === null) {
            throw new WhityIdConnectException('This installation is not connected to Whity ID.', 409, 'not_connected');
        }
        $secret = $this->providerSecret((string) $connection['client_id']);
        $now = ($this->clock)();

        if ($secret === null) {
            $connection['status'] = 'provider_missing';
            $connection['reason'] = 'The Whity ID sign-in provider was removed here. Disconnect, then connect again.';
        } else {
            try {
                $answer = ($this->postJson)(
                    $connection['issuer'] . self::CHECK_PATH,
                    ['app_url' => self::trimmed($this->appUrl)],
                    ['Authorization' => self::basic((string) $connection['client_id'], $secret)],
                );
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[WhityId] check failed', $e);
                $answer = null;
            }

            if (!is_array($answer) || is_string($answer['error'] ?? null) || !is_string($answer['status'] ?? null)) {
                if (is_array($answer) && is_string($answer['error'] ?? null)) {
                    ScrubbedErrorLog::write('[WhityId] check refused: ' . $answer['error']);
                }
                $connection['status'] = 'unreachable';
                $connection['reason'] = is_array($answer) && ($answer['error'] ?? null) === 'invalid_client'
                    ? 'Whity ID did not recognise this installation\'s client. Disconnect, then connect again.'
                    : 'Could not reach Whity ID. Try again in a minute.';
            } else {
                $connection['status'] = mb_substr($answer['status'], 0, 40);
                $reason = $answer['reason'] ?? null;
                $connection['reason'] = is_string($reason) && $reason !== '' ? mb_substr($reason, 0, 500) : null;
            }
        }

        $connection['checked_at'] = $now;
        $this->saveConnection($connection);

        return $this->status();
    }

    /**
     * Disconnect: remove the provider and the issuer here, then ask Whity ID to switch the
     * instance off (best effort; an owner can also do it in Whity ID's console).
     *
     * @return bool Whether Whity ID confirmed the instance is switched off.
     */
    public function disconnect(): bool
    {
        $connection = $this->connection();
        $clientId = $connection === null ? null : (string) $connection['client_id'];
        $secret = $clientId === null ? null : $this->providerSecret($clientId);

        $provider = $this->providers->findByProviderKey(self::SYSTEM_TENANT_ID, self::SSO_KEY);
        if ($provider !== null && ($clientId === null || $provider['client_id'] === $clientId)) {
            $this->providers->delete((int) $provider['id'], self::SYSTEM_TENANT_ID);
        }
        $this->issuer->clear();
        $this->globals->delete(self::CONNECTION_KEY);
        $this->globals->delete(self::PENDING_KEY);

        if ($connection === null || $secret === null) {
            return false;
        }
        $issuer = (string) $connection['issuer'];
        try {
            $answer = ($this->postJson)(
                $issuer . self::DISCONNECT_PATH,
                ['app_url' => self::trimmed($this->appUrl)],
                ['Authorization' => self::basic($clientId, $secret)],
            );
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[WhityId] disconnect failed', $e);
            return false;
        }

        return is_array($answer) && !isset($answer['error']);
    }

    /**
     * What the Sign-in settings show. Never a secret.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $connection = $this->connection();
        $environment = $this->issuer->fromEnvironment();
        $base = [
            'whity_id' => self::trimmed($this->whityIdUrl),
            'return_uri' => $this->returnUri(),
            'set_by_environment' => $environment !== null,
            'environment_issuer' => $environment,
        ];
        if ($connection === null) {
            return $base + ['connected' => false];
        }

        return $base + [
            'connected' => true,
            'issuer' => $connection['issuer'],
            'client_id' => $connection['client_id'],
            'instance_id' => $connection['instance_id'] ?? null,
            'provider_id' => $connection['provider_id'] ?? null,
            'connected_at' => gmdate('c', (int) ($connection['connected_at'] ?? 0)),
            'status' => $connection['status'] ?? null,
            'reason' => $connection['reason'] ?? null,
            'checked_at' => isset($connection['checked_at']) ? gmdate('c', (int) $connection['checked_at']) : null,
        ];
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /** Create the global-trust `whity_id` provider, or update the one already there. */
    private function saveProvider(string $issuer, string $clientId, string $secret): int
    {
        $data = [
            'client_id' => $clientId,
            'client_secret_encrypted' => $this->secrets->encrypt($secret),
            'issuer' => $issuer,
            'enabled' => true,
        ];
        $existing = $this->providers->findByProviderKey(self::SYSTEM_TENANT_ID, self::SSO_KEY);
        if ($existing !== null) {
            $this->providers->update((int) $existing['id'], self::SYSTEM_TENANT_ID, $data);
            return (int) $existing['id'];
        }

        return $this->providers->insert(self::SYSTEM_TENANT_ID, $data + [
            'provider_key' => self::SSO_KEY,
            'display_name' => 'Whity ID',
            'scopes' => 'openid email profile',
        ]);
    }

    /** The saved provider's secret, when it is still the one this connection made. */
    private function providerSecret(string $clientId): ?string
    {
        $provider = $this->providers->findByProviderKey(self::SYSTEM_TENANT_ID, self::SSO_KEY);
        if ($provider === null || $provider['client_id'] !== $clientId) {
            return null;
        }
        $ciphertext = $this->providers->findClientSecretCiphertext((int) $provider['id'], self::SYSTEM_TENANT_ID);
        if ($ciphertext === null || $ciphertext === '') {
            return null;
        }
        try {
            return $this->secrets->decrypt($ciphertext);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function connection(): ?array
    {
        $raw = $this->globals->get(self::CONNECTION_KEY);
        $decoded = $raw === null ? null : json_decode($raw, true);

        return is_array($decoded) && is_string($decoded['issuer'] ?? null) && is_string($decoded['client_id'] ?? null)
            ? $decoded
            : null;
    }

    /** @param array<string, mixed> $connection */
    private function saveConnection(array $connection): void
    {
        $this->globals->set(self::CONNECTION_KEY, (string) json_encode($connection, JSON_UNESCAPED_SLASHES));
    }

    /** @return array<string, mixed>|null */
    private function pending(): ?array
    {
        $ciphertext = $this->globals->get(self::PENDING_KEY);
        if ($ciphertext === null || $ciphertext === '') {
            return null;
        }
        try {
            $decoded = json_decode($this->secrets->decrypt($ciphertext), true);
        } catch (\RuntimeException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<mixed>
     * @throws WhityIdConnectException
     */
    private function call(Closure $post, string $url, array $body): array
    {
        try {
            $response = $post($url, $body);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[WhityId] request refused/failed', $e);
            $response = null;
        }
        if (!is_array($response)) {
            throw new WhityIdConnectException('Could not reach Whity ID. Try again in a minute.', 502, 'whity_id_unreachable');
        }
        if (is_string($response['error'] ?? null)) {
            ScrubbedErrorLog::write('[WhityId] Whity ID refused: ' . $response['error']);
            throw new WhityIdConnectException('Whity ID did not connect this installation. Connect again.', 502);
        }

        return $response;
    }

    /** An https origin with no path, query or fragment; plain http only on this machine. */
    private static function isInstanceAddress(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || (($parts['path'] ?? '') !== '' && $parts['path'] !== '/')) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        return $scheme === 'https'
            || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true));
    }

    private static function origin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private static function trimmed(string $url): string
    {
        return rtrim(trim($url), '/');
    }

    private static function basic(string $clientId, #[\SensitiveParameter] string $secret): string
    {
        // RFC 6749 2.3.1: each part form-encoded before joining.
        return 'Basic ' . base64_encode(urlencode($clientId) . ':' . urlencode($secret));
    }

    /** @param int<1, max> $bytes */
    private static function random(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
