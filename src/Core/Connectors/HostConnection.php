<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Sdk\Connectors\Connection;
use Whity\Sdk\Connectors\ConnectorException;
use Whity\Sdk\Http\Outbound\HttpClient;

/** One connection as a connector's call sees it (WHIT-1583, SDK 1.214). Made fresh for each run. */
final class HostConnection implements Connection
{
    /** @param array<string, string> $credentials */
    public function __construct(
        private readonly int $tenantId,
        private readonly int $id,
        private readonly ?string $accountId,
        #[\SensitiveParameter]
        private readonly ?string $accessToken,
        #[\SensitiveParameter]
        private readonly array $credentials,
        private readonly HttpClient $http,
    ) {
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
            throw ConnectorException::signInNeeded('This connection has no sign-in. Sign in again.');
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

    /** Never print the secrets. */
    public function __debugInfo(): array
    {
        return ['tenantId' => $this->tenantId, 'id' => $this->id, 'accountId' => $this->accountId];
    }
}
