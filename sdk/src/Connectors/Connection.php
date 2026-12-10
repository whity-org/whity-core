<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

use Whity\Sdk\Http\Outbound\HttpClient;

/**
 * One workspace's connection, as a connector's call sees it (SDK 1.214).
 *
 * Core gives a fresh one to every call. The access token is refreshed before
 * it is given; a connector never stores one.
 */
interface Connection
{
    public function tenantId(): int;

    public function id(): int;

    /** The outside account's id, as {@see Account::$id}; null before the first sign-in is checked. */
    public function accountId(): ?string;

    /** The OAuth access token. Throws {@see ConnectorException::signInNeeded()} for a key sign-in or when there is none. */
    public function accessToken(): string;

    /** A value the person typed at sign-in ({@see ApiKeySignIn}), or null. */
    public function credential(string $key): ?string;

    /**
     * The way to call out. It refuses private, local and cloud metadata
     * addresses, so an address a person typed can't reach the server's own
     * network.
     */
    public function http(): HttpClient;
}
