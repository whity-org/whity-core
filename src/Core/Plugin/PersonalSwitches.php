<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Core\Calendar\OutsideSyncs;

/**
 * What people and admins switched on for a plugin, when that plugin is removed for good.
 *
 * Kept, the rows would hand their documents, calendar and printers to whatever plugin
 * takes the same name later, without asking anybody. Install-wide, because the
 * plugin goes from every workspace at once.
 */
final class PersonalSwitches
{
    public static function forget(PDO $db, string $pluginName): void
    {
        $slug = PluginIdentity::slugFor($pluginName);
        if ($slug === null) {
            return;
        }
        // @tenant-guard-ignore: the plugin is removed for the whole installation, so its rows go from every workspace
        $db->prepare('DELETE FROM plugin_document_readers WHERE plugin = ?')->execute([$slug]);
        // @tenant-guard-ignore: the plugin is removed for the whole installation, so its rows go from every workspace
        $db->prepare('DELETE FROM print_printer_plugins WHERE plugin = ?')->execute([$slug]);
        // The plugin is removed for the whole installation, so its rows go from every workspace
        $db->prepare('DELETE FROM calendar_outside_syncs WHERE plugin = ?')->execute([$slug]);

        $prefix = OutsideSyncs::prefix($slug);
        // @tenant-guard-ignore: the plugin is removed for the whole installation, so its outside events go from every workspace
        $db->prepare(
            "UPDATE calendar_events SET status = 'cancelled', updated_at = CURRENT_TIMESTAMP
              WHERE kind = 'external' AND status IN ('confirmed', 'paused')
                AND SUBSTR(external_ref, 1, " . strlen($prefix) . ') = ?'
        )->execute([$prefix]);
    }
}
