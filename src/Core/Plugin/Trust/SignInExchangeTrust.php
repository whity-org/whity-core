<?php

declare(strict_types=1);

namespace Whity\Core\Plugin\Trust;

use PDO;

/**
 * Whether a code plugin may offer a sign-in exchange, `'public' => 'token'`
 * (SDK 1.255, WHIT-1810). A route that hands out tokens to people who aren't
 * signed in is where a fake sign-in would live, so where the code came from
 * matters more here than for any other public route:
 *
 *  - Shipped with the installation (in `plugins/`, no install record) or
 *    uploaded by the operator: yes. Somebody who runs the server chose that code.
 *  - Installed from a store: only while it is Verified, that is while a live
 *    mark names the exact package installed ({@see CodePluginVerification}).
 *  - Named by the accepted revocation list: never, wherever it came from.
 *
 * No-code plugins need no rule: a manifest has no routes, so it can't declare one.
 *
 * Asked on every call, so a withdrawn mark applies at once. A failed read throws,
 * and the gate then refuses.
 */
final class SignInExchangeTrust
{
    public function __construct(
        private readonly PDO $db,
        private readonly CodePluginVerification $verification,
    ) {
    }

    /**
     * Both names are looked up: the install record holds the name read from the
     * package, and a plugin chooses what `getName()` answers at run time. The
     * other is the folder or file its code is in, which it can't choose. A record
     * under either one counts, so renaming itself gains a plugin nothing.
     *
     * @phpstan-impure
     */
    public function allows(string $pluginName, string $installedAs): bool
    {
        $revoked = PluginTrust::acceptedEntries($this->db);
        $stmt = $this->db->prepare('SELECT source, version FROM plugin_installs WHERE LOWER(plugin_name) = LOWER(?)');
        foreach (array_unique([$pluginName, $installedAs]) as $name) {
            $stmt->execute([$name]);
            $install = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $version = is_array($install) && is_string($install['version'] ?? null) ? $install['version'] : null;
            if (PluginTrust::entryFor($revoked, $name, $version) !== null) {
                return false;
            }
            if (is_array($install) && $install['source'] !== 'upload' && !$this->verification->isVerified($name)) {
                return false;
            }
        }

        return true;
    }
}
