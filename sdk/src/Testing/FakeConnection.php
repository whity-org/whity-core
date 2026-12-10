<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Connectors\Connection;
use Whity\Sdk\Connectors\ConnectorException;
use Whity\Sdk\Http\Outbound\HttpClient;

/**
 * A {@see Connection} in memory, for a connector's own tests (SDK 1.214).
 *
 *     $http = (new RecordedHttpClient())->on('GET', 'https://api.example.com/contacts', [...]);
 *     $page = $connector->pull(FakeConnection::oauth('token-1', $http), $job, null);
 */
final class FakeConnection implements Connection
{
    /** @param array<string, string> $credentials */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?string $accessToken = null,
        private readonly array $credentials = [],
        private readonly int $tenantId = 1,
        private readonly int $id = 1,
        private readonly ?string $accountId = 'account-1',
    ) {
    }

    public static function oauth(string $accessToken, ?HttpClient $http = null): self
    {
        return new self($http ?? new RecordedHttpClient(), $accessToken);
    }

    /** @param array<string, string> $credentials */
    public static function typed(array $credentials, ?HttpClient $http = null): self
    {
        return new self($http ?? new RecordedHttpClient(), null, $credentials);
    }

    public function tenantId(): int
    {
        return $this->tenantId;
    }

    public function id(): int
    {
        return $this->id;
    }

    public function accountId(): ?string
    {
        return $this->accountId;
    }

    public function accessToken(): string
    {
        if ($this->accessToken === null) {
            throw ConnectorException::signInNeeded('This connection has no access token.');
        }

        return $this->accessToken;
    }

    public function credential(string $key): ?string
    {
        return $this->credentials[$key] ?? null;
    }

    public function http(): HttpClient
    {
        return $this->http;
    }
}
