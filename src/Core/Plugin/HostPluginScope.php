<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Audit\AuditTrail;
use Whity\Sdk\Audit\PluginAudit;
use Whity\Sdk\Calendar\Bookings;
use Whity\Sdk\Calendar\TimeOff;
use Whity\Sdk\Calendar\WorkspaceBookings;
use Whity\Sdk\Calendar\WorkspaceCalendar;
use Whity\Sdk\Calendar\WorkspaceTimeOff;
use Whity\Sdk\Contacts\Contacts;
use Whity\Sdk\Contacts\WorkspaceContacts;
use Whity\Sdk\Delegation\Away;
use Whity\Sdk\Delegation\WorkspaceAway;
use Whity\Core\Accounting\Host\HostAccountingScope;
use Whity\Core\Calendar\PersonCalendars;
use Whity\Core\Document\PersonDocuments;
use Whity\Core\Printing\PluginPrints;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Core\Inventory\Host\HostInventoryScope;
use Whity\Sdk\Context\AccountingScope;
use Whity\Sdk\Context\InventoryScope;
use Whity\Sdk\Context\PluginScope;
use Whity\Sdk\Context\Service;
use Whity\Sdk\Context\ServiceNotDeclared;
use Whity\Sdk\Context\ServiceUnavailable;
use Whity\Sdk\Database\WorkspaceTables;
use Whity\Sdk\Log\ErrorReporter;
use Whity\Sdk\Log\PluginLog;
use Whity\Sdk\Documents\PluginDocuments;
use Whity\Sdk\Documents\PluginDocumentStore;
use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Sdk\Http\Outbound\HttpClient;
use Whity\Sdk\Http\Outbound\StreamHttpClient;
use Whity\Sdk\I18n\WorkspaceDates;
use Whity\Sdk\Jobs\JobQueue;
use Whity\Sdk\Jobs\PluginJobQueue;
use Whity\Sdk\Live\LiveUpdates;
use Whity\Sdk\Notification\Notifier;
use Whity\Sdk\Notification\PluginNotifier;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Printing\Printing;
use Whity\Core\Sales\HostSalesOrders;
use Whity\Sdk\Sales\SalesOrders;
use Whity\Sdk\Secrets\PluginSecrets;
use Whity\Sdk\Secrets\WorkspaceSecrets;
use Whity\Sdk\Settings\PluginSettings;
use Whity\Sdk\Settings\PluginSettingsStore;
use Whity\Sdk\Storage\PluginFiles;
use Whity\Sdk\Storage\PluginFileStore;
use Whity\Sdk\Theme\WorkspaceTheme;

/**
 * One plugin's view of the host ({@see HostPluginContext}, SDK 1.124).
 *
 * A plugin that declares its services ({@see PluginCapabilities}, SDK 1.151,
 * #1693) gets only those; asking for another throws {@see ServiceNotDeclared}.
 * One that declares nothing keeps every service except `database()` until 2.0.
 */
final class HostPluginScope implements PluginScope
{
    /** @var array<class-string, object> */
    private array $stores = [];

    public function __construct(private readonly PluginInterface $plugin)
    {
    }

    public function pluginName(): string
    {
        return $this->plugin->getName();
    }

    public function workspaceId(): ?int
    {
        $workspace = TenantContext::getTenantId();

        return $workspace !== null && $workspace > 0 ? $workspace : null;
    }

    public function removingData(): bool
    {
        return PluginDataRemoval::isFor($this->plugin->getName());
    }

    public function settings(): PluginSettingsStore
    {
        $this->allow(Service::SETTINGS);
        return $this->store(PluginSettings::class, PluginSettingsStore::class);
    }

    public function secrets(): WorkspaceSecrets
    {
        $this->allow(Service::SECRETS);
        if (!isset($this->stores[WorkspaceSecrets::class])) {
            $factory = $this->factory(PluginSecrets::class);
            $this->stores[WorkspaceSecrets::class] = new HostWorkspaceSecrets($factory->for($this->plugin), $this->workspaceId(...));
        }
        $secrets = $this->stores[WorkspaceSecrets::class];
        assert($secrets instanceof WorkspaceSecrets);

        return $secrets;
    }

    public function files(): PluginFileStore
    {
        $this->allow(Service::FILES);
        return $this->store(PluginFiles::class, PluginFileStore::class);
    }

    public function documents(): PluginDocumentStore
    {
        $this->allow(Service::DOCUMENTS);
        return $this->store(PluginDocuments::class, PluginDocumentStore::class);
    }

    public function notify(): Notifier
    {
        $this->allow(Service::NOTIFY);
        return $this->store(PluginNotifier::class, Notifier::class);
    }

    public function jobs(): JobQueue
    {
        $this->allow(Service::JOBS);
        return $this->store(PluginJobQueue::class, JobQueue::class);
    }

    public function audit(): AuditTrail
    {
        $this->allow(Service::AUDIT);
        return $this->store(PluginAudit::class, AuditTrail::class);
    }

    public function http(?AddressPolicy $policy = null): HttpClient
    {
        $this->allow(Service::HTTP);
        // What a plugin asks another server for can't be taken back.
        \Whity\Core\Http\Outcome::done();

        return new StreamHttpClient(addressPolicy: $policy);
    }

    public function themes(): WorkspaceTheme
    {
        $this->allow(Service::THEMES);
        // The service reads the workspace from the request's context (D2).
        if (!isset($this->stores[WorkspaceTheme::class])) {
            $this->stores[WorkspaceTheme::class] = $this->factory(WorkspaceTheme::class);
        }
        $service = $this->stores[WorkspaceTheme::class];
        if (!$service instanceof WorkspaceTheme) {
            throw ServiceUnavailable::named(WorkspaceTheme::class);
        }

        return $service;
    }

    public function skin(): \Whity\Sdk\Skin\WorkspaceSkin
    {
        $this->allow(Service::SKIN);
        $service = $this->stores[\Whity\Sdk\Skin\WorkspaceSkin::class] ??= $this->factory(\Whity\Sdk\Skin\WorkspaceSkin::class);
        if (!$service instanceof \Whity\Sdk\Skin\WorkspaceSkin) {
            throw ServiceUnavailable::named(\Whity\Sdk\Skin\WorkspaceSkin::class);
        }

        return $service;
    }

    /** The workspace's country and Arabic month names (SDK 1.262, WHIT-1837); needs no declaration. */
    public function dates(): WorkspaceDates
    {
        return $this->pinned(WorkspaceDates::class, fn (): WorkspaceDates => $this->factory(WorkspaceDates::class));
    }

    /** Core's inventory for this plugin; its stock is bound to this plugin (SDK 1.127, WHIT-1232). */
    public function inventory(): InventoryScope
    {
        $this->allow(Service::INVENTORY);
        if (!isset($this->stores[InventoryScope::class])) {
            $this->stores[InventoryScope::class] = new HostInventoryScope($this->plugin);
        }
        $scope = $this->stores[InventoryScope::class];
        assert($scope instanceof InventoryScope);

        return $scope;
    }

    /** Core's books for this plugin; its ledger and accounts are bound to this plugin (SDK 1.154, WHIT-1318). */
    public function accounting(): AccountingScope
    {
        $this->allow(Service::ACCOUNTING);
        if (!isset($this->stores[AccountingScope::class])) {
            $this->stores[AccountingScope::class] = new HostAccountingScope($this->plugin);
        }
        $scope = $this->stores[AccountingScope::class];
        assert($scope instanceof AccountingScope);

        return $scope;
    }

    /** This plugin's own tables in this workspace (SDK 1.151, #1693). */
    public function database(): WorkspaceTables
    {
        $declared = PluginCapabilities::forPlugin($this->plugin);
        if ($declared === null || !in_array(Service::DATABASE, $declared['services'], true)) {
            throw ServiceNotDeclared::named($this->plugin->getName(), Service::DATABASE);
        }
        if (!isset($this->stores[WorkspaceTables::class])) {
            $this->stores[WorkspaceTables::class] = new HostWorkspaceTables(
                $this->plugin->getName(),
                $declared['tables'],
                function (): \PDO {
                    $database = $this->factory(\Whity\Database\Database::class);

                    return $database->getPdo();
                },
                $this->workspaceId(...),
            );
        }
        $tables = $this->stores[WorkspaceTables::class];
        assert($tables instanceof WorkspaceTables);

        return $tables;
    }

    /** This plugin's scrubbed log (SDK 1.152, #1686); needs no declaration. */
    public function log(): PluginLog
    {
        return $this->pluginLog();
    }

    /** Report a caught error, scrubbed and tagged (SDK 1.152, #1686); needs no declaration. */
    public function errors(): ErrorReporter
    {
        return $this->pluginLog();
    }

    /** Core's contacts in this workspace (SDK 1.161, D2). */
    public function contacts(): WorkspaceContacts
    {
        $this->allow(Service::CONTACTS);
        return $this->pinned(WorkspaceContacts::class, fn (): WorkspaceContacts => new HostWorkspaceContacts($this->factory(Contacts::class), $this->workspaceId(...)));
    }

    /** Time off on core's calendar in this workspace (SDK 1.161, D2). */
    public function timeOff(): WorkspaceTimeOff
    {
        $this->allow(Service::TIME_OFF);
        return $this->pinned(WorkspaceTimeOff::class, fn (): WorkspaceTimeOff => new HostWorkspaceTimeOff($this->factory(TimeOff::class), $this->workspaceId(...)));
    }

    /** Whether a person in this workspace is away (SDK 1.161, D2). */
    public function away(): WorkspaceAway
    {
        $this->allow(Service::AWAY);
        return $this->pinned(WorkspaceAway::class, fn (): WorkspaceAway => new HostWorkspaceAway($this->factory(Away::class), $this->workspaceId(...)));
    }

    /** Settle a held booking in this workspace (SDK 1.161, D2). */
    public function bookings(): WorkspaceBookings
    {
        $this->allow(Service::BOOKINGS);
        return $this->pinned(WorkspaceBookings::class, fn (): WorkspaceBookings => new HostWorkspaceBookings($this->factory(Bookings::class), $this->workspaceId(...)));
    }

    /** The issued documents one person may see here, read only (SDK 1.285). */
    public function documentFiles(): DocumentFiles
    {
        $this->allow(Service::DOCUMENT_FILES);
        return $this->pinned(DocumentFiles::class, fn (): DocumentFiles => new HostDocumentFiles($this->factory(PersonDocuments::class), PluginIdentity::slugOf($this->plugin), PluginIdentity::nameOf($this->plugin), $this->workspaceId(...)));
    }

    /** One person's calendar in this workspace, for a sync plugin (SDK 1.285). */
    public function calendar(): WorkspaceCalendar
    {
        $this->allow(Service::CALENDAR);
        // The loader's name for the plugin, never the one its code answers: it keeps outside events apart.
        return $this->pinned(WorkspaceCalendar::class, fn (): WorkspaceCalendar => new HostWorkspaceCalendar($this->factory(PersonCalendars::class), PluginIdentity::slugOf($this->plugin), $this->workspaceId(...)));
    }

    /** Receipts and labels on the printers an admin allowed this plugin (SDK 1.291). */
    public function printing(): Printing
    {
        $this->allow(Service::PRINTING);
        // The loader's name for the plugin, never the one its code answers: an admin allowed that one.
        return $this->pinned(Printing::class, fn (): Printing => new HostPrinting($this->factory(PluginPrints::class), PluginIdentity::slugOf($this->plugin), $this->workspaceId(...)));
    }

    /** The workspace's sales orders, with this plugin's own references (SDK 1.293). */
    public function sales(): SalesOrders
    {
        $this->allow(Service::SALES);
        // The loader's name for the plugin, never the one its code answers: it keeps the references apart.
        return $this->pinned(SalesOrders::class, function (): SalesOrders {
            $orders = $this->factory(SalesOrders::class);

            return $orders instanceof HostSalesOrders
                ? $orders->forPlugin(PluginIdentity::slugOf($this->plugin))
                : throw ServiceUnavailable::named(SalesOrders::class);
        });
    }

    /** Tell open screens this plugin's data changed (SDK 1.223, #2862). */
    public function liveUpdates(): LiveUpdates
    {
        $this->allow(Service::LIVE_UPDATES);
        return $this->pinned(LiveUpdates::class, function (): LiveUpdates {
            $declared = $this->plugin instanceof \Whity\Sdk\Contribute\PluginLiveTopicsInterface
                ? $this->plugin->getLiveTopics()
                : [];

            return new HostLiveUpdates(
                \Whity\Sdk\PluginNamespace::slug($this->plugin->getName()),
                $declared,
                static fn (): ?\Whity\Core\Realtime\RealtimeHub => self::registered(\Whity\Core\Realtime\RealtimeHub::class),
                static fn (): ?\Whity\Core\Realtime\PluginLiveTopics => self::registered(\Whity\Core\Realtime\PluginLiveTopics::class),
                $this->workspaceId(...),
            );
        });
    }

    /**
     * A service the host registered, or null where it didn't (the queue worker,
     * the command line): a nudge is a courtesy, so its absence is not an error.
     *
     * @template S of object
     * @param class-string<S> $type
     * @return S|null
     */
    private static function registered(string $type): ?object
    {
        $service = $GLOBALS['whity_services'][$type] ?? null;

        return $service instanceof $type ? $service : null;
    }

    /**
     * One context-bound service per scope, built on first use.
     *
     * @template T of object
     * @param class-string<T> $type
     * @param \Closure(): T $build
     * @return T
     */
    private function pinned(string $type, \Closure $build): object
    {
        if (!isset($this->stores[$type])) {
            $this->stores[$type] = $build();
        }
        $service = $this->stores[$type];
        assert($service instanceof $type);

        return $service;
    }

    private function pluginLog(): HostPluginLog
    {
        if (!isset($this->stores[HostPluginLog::class])) {
            $logger = $GLOBALS['whity_services'][\Psr\Log\LoggerInterface::class] ?? null;
            $tracker = $GLOBALS['whity_services'][\Whity\Core\Observability\ErrorTracker::class] ?? null;
            $this->stores[HostPluginLog::class] = new HostPluginLog(
                $this->plugin->getName(),
                $logger instanceof \Psr\Log\LoggerInterface ? $logger : new \Whity\Core\Log\ErrorLogLogger(),
                $tracker instanceof \Whity\Core\Observability\ErrorTracker ? $tracker : null,
                $this->workspaceId(...),
            );
        }
        $log = $this->stores[HostPluginLog::class];
        assert($log instanceof HostPluginLog);

        return $log;
    }

    /**
     * People's calendars and documents are named on the page that turns the
     * plugin on, and printing where an admin chooses its printers, so a plugin
     * that declares nothing can't have them either.
     */
    private const MUST_DECLARE = [Service::CALENDAR, Service::DOCUMENT_FILES, Service::PRINTING];

    /** Refuse a service a declaring plugin left out. */
    private function allow(string $service): void
    {
        $declared = PluginCapabilities::forPlugin($this->plugin);
        if ($declared === null ? in_array($service, self::MUST_DECLARE, true) : !in_array($service, $declared['services'], true)) {
            throw ServiceNotDeclared::named($this->plugin->getName(), $service);
        }
    }

    /**
     * @template T of object
     * @param class-string<PluginSettings|PluginFiles|PluginDocuments|PluginNotifier|PluginJobQueue|PluginAudit> $factory
     * @param class-string<T> $store
     * @return T
     */
    private function store(string $factory, string $store): object
    {
        if (!isset($this->stores[$store])) {
            $this->stores[$store] = $this->factory($factory)->for($this->plugin);
        }
        $resolved = $this->stores[$store];
        if (!$resolved instanceof $store) {
            throw ServiceUnavailable::named($store);
        }

        return $resolved;
    }

    /**
     * @template F of object
     * @param class-string<F> $factory
     * @return F
     */
    private function factory(string $factory): object
    {
        try {
            $service = \Whity\app($factory);
        } catch (\Throwable) {
            throw ServiceUnavailable::named($factory);
        }
        if (!$service instanceof $factory) {
            throw ServiceUnavailable::named($factory);
        }

        return $service;
    }
}
