<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Sdk\Connectors\Connector;
use Whity\Sdk\Connectors\SyncJob;

/**
 * The connectors this installation's plugins offer (WHIT-1583, SDK 1.214), and
 * the Whity record types they can sync. Plugins add theirs through
 * `PluginConnectorsInterface`; a plugin off in a workspace offers nothing there.
 */
final class Connectors
{
    /** @var array<string, array{connector: Connector, plugin: string}> */
    private array $all = [];

    /** @var array<string, WhityRecordType> */
    private array $recordTypes = [];

    private ?PluginWorkspaceGate $workspaceGate = null;

    public function setWorkspaceGate(PluginWorkspaceGate $gate): void
    {
        $this->workspaceGate = $gate;
    }

    public function addRecordType(WhityRecordType $type): void
    {
        $this->recordTypes[$type->key()] = $type;
    }

    public function recordType(string $key): ?WhityRecordType
    {
        return $this->recordTypes[$key] ?? null;
    }

    /** Offer a plugin's connector. Null when it was taken, else why not. */
    public function offer(string $plugin, Connector $connector): ?string
    {
        $key = $connector->key();
        if (preg_match('/^[a-z][a-z0-9-]{1,39}$/', $key) !== 1) {
            return "its key '{$key}' is not 2 to 40 lowercase letters, digits and '-', starting with a letter";
        }
        // The same plugin loaded again replaces its own.
        if (isset($this->all[$key]) && $this->all[$key]['plugin'] !== $plugin) {
            return "another connector is called '{$key}'";
        }
        $label = $connector->label();
        if (trim($label['en'] ?? '') === '' || trim($label['ar'] ?? '') === '') {
            return 'it has no name in English and Arabic';
        }
        $seen = [];
        foreach ($connector->syncJobs() as $job) {
            if (!$job instanceof SyncJob) { // @phpstan-ignore instanceof.alwaysTrue (plugin-supplied value; the SDK type is PHPDoc only)
                return 'one of its sync jobs is not a SyncJob';
            }
            if (isset($seen[$job->key])) {
                return "two of its sync jobs are called '{$job->key}'";
            }
            if (!isset($this->recordTypes[$job->recordType])) {
                return "core can't sync '{$job->recordType}' records";
            }
            $seen[$job->key] = true;
        }
        $this->all[$key] = ['connector' => $connector, 'plugin' => $plugin];

        return null;
    }

    /** Whether or not this workspace may use it now. */
    public function get(string $key): ?Connector
    {
        return $this->all[$key]['connector'] ?? null;
    }

    public function pluginOf(string $key): ?string
    {
        return $this->all[$key]['plugin'] ?? null;
    }

    /** The connector, when its plugin is on in this workspace. */
    public function usable(int $tenantId, string $key): ?Connector
    {
        return $this->isOffered($tenantId, $key) ? $this->get($key) : null;
    }

    /** @return list<Connector> what this workspace can connect */
    public function offered(int $tenantId): array
    {
        $offered = [];
        foreach ($this->all as $key => $one) {
            if ($this->isOffered($tenantId, $key)) {
                $offered[] = $one['connector'];
            }
        }

        return $offered;
    }

    public function isOffered(int $tenantId, string $key): bool
    {
        $plugin = $this->all[$key]['plugin'] ?? null;

        return $plugin !== null && $this->workspaceGate?->isPluginOffForWorkspace($plugin, $tenantId) !== true;
    }

    public static function job(Connector $connector, string $key): ?SyncJob
    {
        foreach ($connector->syncJobs() as $job) {
            if ($job->key === $key) {
                return $job;
            }
        }

        return null;
    }
}
