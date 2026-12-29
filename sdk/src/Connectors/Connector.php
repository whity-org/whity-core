<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * A ready-made link to one outside product: a CRM, an ERP, an accounting
 * package, a calendar (SDK 1.214, design section 46 §6.1, WHIT-1583). Offer one
 * with {@see \Whity\Sdk\Contribute\PluginConnectorsInterface}.
 *
 * Core owns everything that is the same each time: the connection and its
 * secrets, OAuth with PKCE and token refresh, the schedule, the queue, rate
 * limits, retries, cursors, matching and the links between ids, the log and
 * Waiting for you. A connector only translates:
 *
 *  - {@see signIn()} says how a workspace signs in;
 *  - {@see account()} says which outside account a sign-in reached;
 *  - {@see pull()} reads ONE page of changes after a cursor;
 *  - {@see push()} writes ONE record;
 *  - each {@see SyncJob}'s {@see Mapper} turns fields one way and back.
 *
 * A connector never writes a core table and never keeps a token of its own:
 * everything it needs comes in the {@see Connection} of each call, and every
 * call names that connection's workspace. Throw {@see ConnectorException}
 * with a sentence a person can act on; anything else is logged as an answer
 * that couldn't be read, with no message, because messages can carry tokens.
 */
interface Connector
{
    /** Kept with every connection, so it never changes: lowercase letters, digits and `-`, 2 to 40 of them, starting with a letter. */
    public function key(): string;

    /**
     * The product's name by language, `en` and `ar`. Outside product names keep
     * their own letters (section 46 §9), so both are usually the same.
     *
     * @return array<string, string>
     */
    public function label(): array;

    /** How a workspace signs in: {@see OAuth2SignIn} or {@see ApiKeySignIn}. Asked at the moment of sign-in. */
    public function signIn(): OAuth2SignIn|ApiKeySignIn;

    /** @return list<SyncJob> What it keeps in step. Keys are unique within the connector. */
    public function syncJobs(): array;

    /** How many calls one connection may make, and optionally all of the product's connections together. */
    public function rateLimit(): RateLimit;

    /**
     * Which outside account the sign-in reached. Called before a connection is
     * saved as connected, so a wrong key or a refused grant throws here.
     */
    public function account(Connection $connection): Account;

    /**
     * One page of what changed on the other side after `$cursor` (null: from
     * the start). Return the cursor to ask with next time; core keeps it only
     * once the page is written.
     */
    public function pull(Connection $connection, SyncJob $job, ?string $cursor): Page;

    /**
     * Write one Whity record to the other side: make it when `externalId` is
     * null, else change it. Must be safe to repeat: core sends a new record
     * again when no answer came. Pass its `reference` on as the other side's key
     * against repeats where there is one, or look for it there first. Throw
     * `temporary` only when nobody knows whether it arrived or it surely didn't.
     */
    public function push(Connection $connection, SyncJob $job, OutboundRecord $record): Pushed;
}
