<?php

declare(strict_types=1);

namespace Whity\Sdk\Context;

use Whity\Sdk\Audit\AuditTrail;
use Whity\Sdk\Calendar\WorkspaceBookings;
use Whity\Sdk\Calendar\WorkspaceCalendar;
use Whity\Sdk\Calendar\WorkspaceTimeOff;
use Whity\Sdk\Contacts\WorkspaceContacts;
use Whity\Sdk\Database\WorkspaceTables;
use Whity\Sdk\Delegation\WorkspaceAway;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Sdk\Documents\PluginDocumentStore;
use Whity\Sdk\Http\Outbound\AddressPolicy;
use Whity\Sdk\Http\Outbound\HttpClient;
use Whity\Sdk\I18n\WorkspaceDates;
use Whity\Sdk\Jobs\JobQueue;
use Whity\Sdk\Live\LiveUpdates;
use Whity\Sdk\Log\ErrorReporter;
use Whity\Sdk\Log\PluginLog;
use Whity\Sdk\Notification\Notifier;
use Whity\Sdk\Printing\Printing;
use Whity\Sdk\Sales\SalesOrders;
use Whity\Sdk\Secrets\WorkspaceSecrets;
use Whity\Sdk\Settings\PluginSettingsStore;
use Whity\Sdk\Storage\PluginFileStore;
use Whity\Sdk\Theme\WorkspaceTheme;

/**
 * One plugin's view of the host, from {@see \Whity\Sdk\PluginContext::for()}
 * (SDK 1.124).
 *
 * Every store acts as this plugin, in the workspace the request or job is
 * running in at the moment of each call. Nothing here takes a workspace. A
 * store used when there is no workspace (a command run for the whole
 * deployment) throws, as each store's own contract says.
 *
 * A service this host doesn't provide throws {@see ServiceUnavailable} when
 * asked for, never earlier, so a plugin that uses only settings loads on a host
 * without, say, documents.
 *
 * A plugin that declares its services
 * ({@see \Whity\Sdk\Contribute\PluginCapabilitiesInterface}, SDK 1.151) gets
 * only those: any other throws {@see ServiceNotDeclared}.
 */
interface PluginScope
{
    /** The plugin's name, as {@see \Whity\Sdk\PluginInterface::getName()} gave it. */
    public function pluginName(): string;

    /** The workspace this call runs in, or null when there is none. */
    public function workspaceId(): ?int;

    /** The settings this plugin declared, in this workspace. */
    public function settings(): PluginSettingsStore;

    /** This plugin's secrets in this workspace: encrypted, never read back on screens. */
    public function secrets(): WorkspaceSecrets;

    /** This plugin's files in this workspace. */
    public function files(): PluginFileStore;

    /** Documents issued as this plugin, with QR verification and tracking. */
    public function documents(): PluginDocumentStore;

    /** Notices to people in this workspace, with the types this plugin declared. */
    public function notify(): Notifier;

    /** This plugin's jobs in this workspace. */
    public function jobs(): JobQueue;

    /** This plugin's audit entries in this workspace. */
    public function audit(): AuditTrail;

    /**
     * An outbound HTTP client: https only, verified TLS, no redirects, timeouts
     * and a size cap. Pass {@see AddressPolicy::publicOnly()} when a person
     * supplied the URL.
     */
    public function http(?AddressPolicy $policy = null): HttpClient;

    /**
     * The workspace's theme, read-only (1.125): what it looks like now and
     * which themes it can choose. A person chooses; a plugin only reads.
     */
    public function themes(): WorkspaceTheme;

    /**
     * Core's items, places, stock and units in this workspace (SDK 1.127, WHIT-1232).
     * Its `stock()` is bound to this plugin, the only way a plugin writes stock.
     */
    public function inventory(): InventoryScope;

    /**
     * Core's books in this workspace: the chart, the ledger, the months and the
     * reports (SDK 1.154, WHIT-1318). Its `ledger()` and `accounts()` are bound
     * to this plugin, the only way a plugin writes the books.
     */
    public function accounting(): AccountingScope;

    /**
     * This plugin's own tables in this workspace (SDK 1.151, #1693): every call
     * is held to the workspace by the host. Needs the plugin to declare
     * {@see Service::DATABASE} and its tables with
     * {@see \Whity\Sdk\Contribute\PluginCapabilitiesInterface}.
     */
    public function database(): WorkspaceTables;

    /**
     * This plugin's log, scrubbed like core's error tracker and tagged with the
     * plugin and workspace (SDK 1.152, #1686). Needs no declaration.
     */
    public function log(): PluginLog;

    /**
     * Report a caught error to the deployment's error tracker, scrubbed and
     * tagged (SDK 1.152, #1686). Needs no declaration.
     */
    public function errors(): ErrorReporter;

    /**
     * Core's contacts in this workspace (SDK 1.161, D2): {@see \Whity\Sdk\Contacts\Contacts}
     * without the workspace argument.
     */
    public function contacts(): WorkspaceContacts;

    /**
     * Time off on core's calendar in this workspace (SDK 1.161, D2):
     * {@see \Whity\Sdk\Calendar\TimeOff} without the workspace argument.
     */
    public function timeOff(): WorkspaceTimeOff;

    /**
     * Whether a person in this workspace is away, and who stands in (SDK 1.161, D2):
     * {@see \Whity\Sdk\Delegation\Away} without the workspace argument.
     */
    public function away(): WorkspaceAway;

    /**
     * Settle a held booking in this workspace (SDK 1.161, D2):
     * {@see \Whity\Sdk\Calendar\Bookings} without the workspace argument.
     */
    public function bookings(): WorkspaceBookings;

    /**
     * One person's calendar in this workspace, for a plugin that keeps it in
     * step with an outside one (SDK 1.285): read what is on it, keep outside
     * events on it, and change or cancel the person's own events.
     */
    public function calendar(): WorkspaceCalendar;

    /**
     * The issued documents one person may see here, and their PDFs, read only
     * (SDK 1.285).
     */
    public function documentFiles(): DocumentFiles;

    /**
     * Receipts and labels on the printers an admin allowed this plugin, with
     * the rights of the person who asks (SDK 1.291).
     */
    public function printing(): Printing;

    /**
     * The workspace's sales orders, and new ones taken by this plugin
     * (SDK 1.293): a reference in {@see SalesOrders::create()} is this plugin's
     * own, so another plugin's order with the same one stays apart.
     */
    public function sales(): SalesOrders;

    /**
     * Tell open screens in this workspace that this plugin's data changed
     * (SDK 1.223, #2862): the topics it declared with
     * {@see \Whity\Sdk\Contribute\PluginLiveTopicsInterface}, heard only by
     * people who hold each topic's permission.
     */
    public function liveUpdates(): LiveUpdates;

    /**
     * The workspace's look with every colour filled in, for an email, a
     * document, a chart or an image this plugin draws itself (SDK 1.238).
     */
    public function skin(): \Whity\Sdk\Skin\WorkspaceSkin;

    /**
     * The workspace's country and the Arabic month names it uses, for a date
     * this plugin prints itself (SDK 1.262, WHIT-1837), and its time zone and
     * today's date (SDK 1.273, WHIT-1951). Needs no declaration.
     */
    public function dates(): WorkspaceDates;

    /**
     * Whether this plugin's data is being removed for good: it was uninstalled
     * and the days the host keeps the data are over (SDK 1.285, WHIT-2087).
     *
     * For a migration's `down()` that refuses to lose records. True only while
     * the host's own clean-up runs `down()` for this plugin; false on a
     * rollback and everywhere else. Needs no declaration.
     */
    public function removingData(): bool;
}
