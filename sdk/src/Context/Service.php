<?php

declare(strict_types=1);

namespace Whity\Sdk\Context;

/**
 * The names of the services on {@see PluginScope} a plugin declares it uses
 * (SDK 1.151, #1693), with
 * {@see \Whity\Sdk\Contribute\PluginCapabilitiesInterface::getServices()}.
 * Each name is the PluginScope method that returns the service.
 */
final class Service
{
    public const SETTINGS = 'settings';
    public const SECRETS = 'secrets';
    public const FILES = 'files';
    public const DOCUMENTS = 'documents';
    public const NOTIFY = 'notify';
    public const JOBS = 'jobs';
    public const AUDIT = 'audit';
    public const HTTP = 'http';
    public const THEMES = 'themes';
    public const INVENTORY = 'inventory';
    /** Core's books, {@see PluginScope::accounting()} (SDK 1.154, WHIT-1318). */
    public const ACCOUNTING = 'accounting';
    public const DATABASE = 'database';
    /** Core's contacts in this workspace, {@see PluginScope::contacts()} (SDK 1.161, D2). */
    public const CONTACTS = 'contacts';
    /** Time off on core's calendar, {@see PluginScope::timeOff()} (SDK 1.161, D2). */
    public const TIME_OFF = 'timeOff';
    /** Whether a person is away, {@see PluginScope::away()} (SDK 1.161, D2). */
    public const AWAY = 'away';
    /** Settle a held booking, {@see PluginScope::bookings()} (SDK 1.161, D2). */
    public const BOOKINGS = 'bookings';
    /** Tell open screens this plugin's data changed, {@see PluginScope::liveUpdates()} (SDK 1.223, #2862). */
    public const LIVE_UPDATES = 'liveUpdates';
    /** The workspace's look with every colour filled in, {@see PluginScope::skin()} (SDK 1.238, WHIT-1722). */
    public const SKIN = 'skin';

    /** One person's calendar, {@see PluginScope::calendar()} (SDK 1.285). */
    public const CALENDAR = 'calendar';

    /** Reading the documents a person may see, {@see PluginScope::documentFiles()} (SDK 1.285). */
    public const DOCUMENT_FILES = 'documentFiles';

    /** Receipts and labels on the workspace's own printers, {@see PluginScope::printing()} (SDK 1.291). */
    public const PRINTING = 'printing';

    /** The workspace's sales orders, {@see PluginScope::sales()} (SDK 1.293). */
    public const SALES = 'sales';

    private function __construct()
    {
    }

    /** @return list<string> Every name, in PluginScope order. */
    public static function all(): array
    {
        return [
            self::SETTINGS, self::SECRETS, self::FILES, self::DOCUMENTS, self::NOTIFY, self::JOBS,
            self::AUDIT, self::HTTP, self::THEMES, self::INVENTORY, self::ACCOUNTING, self::DATABASE,
            self::CONTACTS, self::TIME_OFF, self::AWAY, self::BOOKINGS, self::LIVE_UPDATES, self::SKIN,
            self::CALENDAR,
            self::DOCUMENT_FILES,
            self::PRINTING,
            self::SALES,
        ];
    }
}
