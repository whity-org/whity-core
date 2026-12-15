<?php

declare(strict_types=1);

namespace Whity\Sdk\Jobs;

use Whity\Sdk\SdkException;

/**
 * {@see PluginActor} would not let the plugin act (SDK 1.215, WHIT-1592).
 *
 * `$reason` says why, for a plugin that wants to log it or try later:
 * - {@see self::NO_WORKSPACE}: the call runs in no workspace.
 * - {@see self::NOT_LOADED}: the object is not a plugin the host loaded. Pass
 *   the plugin itself (`$this`).
 * - {@see self::UNKNOWN_ROLE}: the role is not one this plugin created in the
 *   workspace (or globally). It may not be seeded yet, or the name is wrong.
 */
final class PluginActorRefused extends \RuntimeException implements SdkException
{
    public const NO_WORKSPACE = 'no_workspace';
    public const NOT_LOADED = 'not_loaded';
    public const UNKNOWN_ROLE = 'unknown_role';

    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }
}
