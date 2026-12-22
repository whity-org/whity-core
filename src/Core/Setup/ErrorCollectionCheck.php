<?php

declare(strict_types=1);

namespace Whity\Core\Setup;

use PDO;
use Whity\Core\Observability\ErrorTrackerFactory;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * Errors people meet are recorded nowhere (WHIT-1761): collecting is off, or it
 * is set to an outside service that has no address.
 */
final class ErrorCollectionCheck
{
    public const KEY = 'errors.not_collected';

    /** @param array<string, string>|null $env */
    public function __construct(private readonly PDO $pdo, private readonly ?array $env = null)
    {
    }

    public function run(): ?SetupCheck
    {
        $settings = new GlobalSettingsRepository($this->pdo);
        $env = $this->env ?? $_ENV;
        // The address isn't decrypted: this only asks whether there is one.
        $config = ErrorTrackerFactory::resolve(
            static fn (string $key): ?string => $settings->get($key),
            static fn (string $ciphertext): string => $ciphertext,
            $env,
        );
        if ($config->isInternal() || $config->isSentry() || ErrorTrackerFactory::hasEnvDsn($env)) {
            return null;
        }

        return new SetupCheck(
            self::KEY,
            'Errors are not being collected. When somebody meets an error and quotes its reference, there is no entry to look up.',
            "Turn on error collecting under Settings, Error tracking. Errors stay in this installation's own database.",
        );
    }
}
