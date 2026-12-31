'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/**
 * Why the plugin store, an install, an update or turning a plugin on was refused,
 * in the reader’s language (#3480). A store’s own sentence has no code, so it
 * stays as that store wrote it.
 */
export function useStoreRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status) => {
      const details = (answer as { details?: Record<string, unknown> | null } | null | undefined)?.details ?? {};
      const value = (key: string): string => String(details[key] ?? '');
      const pluginGone = t('pluginStore.refused.pluginGone', 'This plugin is no longer here. Load the page again.');
      const badSignature = t('pluginStore.refused.badSignature', 'The signature doesn’t match this package, so it can’t be installed.');
      const words = {
        not_allowed: t('pluginStore.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        operator_only: t('pluginStore.refused.operatorOnly', 'Only whoever runs this {product} can install and change plugins.'),
        choose_workspace: t('pluginStore.refused.chooseWorkspace', 'Open a workspace first, then try again.'),
        not_available: t('pluginStore.refused.notAvailable', 'This isn’t available on this installation.'),

        stores_off: t('pluginStore.refused.storesOff', 'Installing from a store is turned off here.'),
        no_stores: t('pluginStore.refused.noStores', 'No trusted store is set up here, so nothing can be installed from one.'),
        store_address_wrong: t('pluginStore.refused.storeAddressWrong', 'The store’s address isn’t right. It is https:// and the store’s name, with nothing after it.'),
        store_not_trusted: t('pluginStore.refused.storeNotTrusted', 'This store isn’t one of the trusted stores here.'),
        store_unreachable: t('pluginStore.refused.storeUnreachable', 'The store can’t be reached. Try again in a while.'),
        store_refused: t('pluginStore.refused.storeRefused', 'The store refused, or it no longer has this version. Check the connection to the store, or the token.'),
        store_answer_wrong: t('pluginStore.refused.storeAnswerWrong', 'The store’s answer can’t be used. Try again in a while.'),

        connect_first: t('pluginStore.refused.connectFirst', 'Connect this installation to the store first.'),
        purchase_failed: t('pluginStore.licence.buyError', 'The store could not start the purchase.'),
        store_no_sign_in: t('pluginStore.refused.storeNoSignIn', 'This store can’t be connected with Whity ID.'),
        sign_in_untrusted: t('pluginStore.refused.signInUntrusted', 'The store uses a sign-in service that isn’t trusted here.'),
        sign_in_expired: t('pluginStore.refused.signInExpired', 'This sign-in took too long, or it wasn’t started here. Connect again.'),
        sign_in_unavailable: t('pluginStore.refused.signInUnavailable', 'The store’s sign-in service can’t connect installations now.'),
        sign_in_unreachable: t('pluginStore.refused.signInUnreachable', 'Whity ID can’t be reached. Try again in a while.'),
        other_person: t('pluginStore.refused.otherPerson', 'Only the person who started connecting can finish it.'),
        needs_https: t('pluginStore.refused.needsHttps', 'Connecting works only when this installation has an https address.'),
        connect_failed: t('pluginStore.connect.failed', 'Whity ID did not connect this installation.'),

        unsigned: t('pluginStore.refused.unsigned', 'This package isn’t signed by Whity, so it can’t be installed.'),
        list_stale: t('pluginStore.refused.listStale', 'The list of withdrawn plugins here is out of date. Import a new one, then try again.'),
        revoked: t('pluginStore.refused.revoked', 'Whity has withdrawn this version, so it can’t be installed.'),
        expired: t('pluginStore.refused.expired', 'The signature on this package has expired. Try again when the store has a new one.'),
        bad_signature: badSignature,
        mismatch: badSignature,

        package_broken: t('pluginStore.refused.packageBroken', 'This package can’t be read or installed. Get it again, or ask whoever made it.'),
        package_unsafe: t('pluginStore.refused.packageUnsafe', 'This package isn’t safe to install.'),
        package_large: t('pluginStore.refused.packageLarge', 'This package is too large. The most allowed is {max} MB.', { max: Math.floor(Number(details.max_bytes ?? 0) / 1048576) }),
        package_other_plugin: t('pluginStore.refused.packageOtherPlugin', 'The package holds a different plugin, so it wasn’t used.'),
        plugin_incompatible: t('pluginStore.refused.incompatible', 'This plugin doesn’t work with the version installed here ({host}).', { host: value('host') }),
        plugin_installed: t('pluginStore.refused.alreadyInstalled', 'This plugin is already installed.'),
        plugin_here: t('pluginStore.refused.alreadyHere', 'This plugin is already in this workspace.'),
        not_allowed_here: t('pluginStore.refused.notAllowedHere', 'This plugin asks for something a workspace can’t give, so it can’t be installed here.'),
        other_version: t('pluginStore.refused.otherVersion', 'The store sent a different version. Load the page again.'),
        install_failed: t('pluginStore.refused.installFailed', 'The plugin wasn’t installed. Try again, or check the server’s log.'),

        plugin_gone: pluginGone,
        // The same, for a plugin that belongs to one workspace.
        not_found: pluginGone,
        version_withdrawn: t('pluginStore.refused.versionWithdrawn', 'This version was withdrawn for a security reason, so it can’t be turned on.'),
        already_uninstalled: t('pluginStore.refused.alreadyUninstalled', 'This plugin was uninstalled already. Load the page again.'),
        person_only: t('pluginStore.refused.personOnly', 'Only a person signed in here can remove a plugin and its data at once.'),
        plugin_uninstalled: t('pluginStore.refused.uninstalled', 'This plugin was uninstalled. Reinstall it first.'),
        plugin_setup_failed: t('pluginStore.refused.setupFailed', 'The plugin couldn’t set up its data, so it stays off. Check the server’s log.'),
        turn_on_failed: t('plugins.error.enable', 'Failed to enable plugin'),
        change_not_kept: t('pluginStore.refused.changeNotKept', 'The change may not last, because the server couldn’t save it. Try again.'),
        plugin_new_version_loading: t('pluginStore.refused.loading', 'The new version is still loading. Try again in a few seconds.'),
        plugin_operation_in_progress: t('pluginStore.refused.busy', 'Something else is being done to this plugin. Try again in a moment.'),

        not_from_store: t('pluginStore.refused.notFromStore', 'This plugin didn’t come from a store, so it can’t be updated from one.'),
        no_version: t('pluginStore.refused.noVersion', 'The store has no version of this plugin.'),
        up_to_date: t('pluginStore.refused.upToDate', 'This plugin is up to date already.'),
        not_newer: t('pluginStore.refused.notNewer', 'The store’s package isn’t newer than what is installed.'),
        no_update: t('pluginStore.refused.noUpdate', 'No update is waiting for this plugin.'),
        update_gone: t('pluginStore.refused.updateGone', 'This update has to be fetched again. The plugin wasn’t changed.'),
        update_changed: t('pluginUpdate.changed', 'The update changed. Look at it again.'),
        update_failed: t('pluginUpdate.error', 'The update could not be installed.'),
      };

      return refusedText(answer, language, words, fallback, status);
    },
    [language, t]
  );
}
