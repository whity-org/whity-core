<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

/**
 * One reason a deletion waits (WHIT-1368): a code the Tenants page has plain
 * words for, a sentence for the command line and the activity log, and which
 * tables or files it is about.
 */
final class DeletionWait implements \Stringable
{
    /** Tables no installed plugin has described. */
    public const PLUGIN_TABLE = 'plugin_table';
    /** Rows of another workspace that name this one or belong to it. */
    public const LINKED = 'linked_rows';
    /** An owner kept it, and a restored backup brought the request back. */
    public const KEPT = 'kept';
    /** Its date was over long before anybody looked. */
    public const LATE = 'late';
    public const PAYMENT_SERVICE = 'payment_service';
    /** It has a subscription, and no payment plugin is on that could stop it (WHIT-2130). */
    public const SUBSCRIPTION = 'subscription';
    /** The file storage does not answer. */
    public const STORAGE = 'storage';
    /** A plugin asked to wait. */
    public const PLUGIN = 'plugin';
    /** Files that can't be deleted. Their names are in the details and never in the sentence, which is kept for good. */
    public const FILES = 'files';
    /** Rows that can't be deleted, or come back. */
    public const ROWS = 'rows';
    public const ERROR = 'error';
    /** Another worker is at it. Nobody is told. */
    public const BUSY = 'busy';

    public const SHOWN = [
        ...DeletionBlocks::ALL, self::PLUGIN_TABLE, self::LINKED, self::KEPT, self::LATE, self::PAYMENT_SERVICE, self::SUBSCRIPTION,
        self::STORAGE, self::PLUGIN, self::FILES, self::ROWS, self::ERROR,
    ];

    /** @param list<string> $details tables, files, or what a plugin said */
    public function __construct(public readonly string $code, private readonly string $says, public readonly array $details = [])
    {
    }

    public function __toString(): string
    {
        return $this->says;
    }
}
