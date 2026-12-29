<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Whity\Sdk\JobInterface;

/** Empties the secret fields of decided AI app requests (WHIT-2092). Queued once an hour by `schedule:run`. */
final class DecidedSecretsJob implements JobInterface
{
    public const NAME = 'core.agents.decided_secrets';

    public function __construct(private readonly DecidedSecrets $secrets)
    {
    }

    public function handle(array $payload): array
    {
        try {
            return $this->secrets->clear();
        } catch (\PDOException $e) {
            // The database's own words may quote the row; the next hour goes on where this one stopped.
            throw new \RuntimeException('Emptying decided requests stopped (SQLSTATE ' . $e->getCode() . ')');
        }
    }
}
