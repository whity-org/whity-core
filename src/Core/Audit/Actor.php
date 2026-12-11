<?php

declare(strict_types=1);

namespace Whity\Core\Audit;

/**
 * Who did something (WHIT-753): a person, an agent acting for a person, a
 * plugin acting as itself (WHIT-1592), or the system. Recorded on every audit
 * row and domain event, so an action can always be shown as "Rana", "Billing
 * assistant for Rana", "Foodics" or "Whity".
 *
 * Immutable value object.
 */
final class Actor
{
    public const PERSON = 'person';
    public const AGENT  = 'agent';
    public const SYSTEM = 'system';
    public const PLUGIN = 'plugin';

    private function __construct(
        public readonly string $kind,
        public readonly ?int $profileId,
        public readonly ?string $agentPrincipalId,
        public readonly ?int $onBehalfOfProfileId,
        public readonly ?string $plugin = null,
    ) {
    }

    /** A person acting themselves, through a session or their own client. */
    public static function person(int $profileId): self
    {
        return new self(self::PERSON, $profileId, null, null);
    }

    /**
     * An agent credential acting for the person who granted it. The profile is
     * that person's: an agent never acts as anyone else, and never as more.
     */
    public static function agent(string $agentPrincipalId, int $onBehalfOfProfileId): self
    {
        return new self(self::AGENT, $onBehalfOfProfileId, $agentPrincipalId, $onBehalfOfProfileId);
    }

    /**
     * A plugin's own work, such as a queued or scheduled job (WHIT-1592). The
     * profile is the plugin's service account in the workspace, holding only
     * the role the operator granted the plugin; `$plugin` is the plugin's slug.
     */
    public static function plugin(int $profileId, string $plugin): self
    {
        return new self(self::PLUGIN, $profileId, null, null, $plugin);
    }

    /** Jobs, automations and the CLI: no person and no agent. */
    public static function system(): self
    {
        return new self(self::SYSTEM, null, null, null);
    }
}
