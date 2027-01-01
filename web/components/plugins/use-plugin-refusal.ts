'use client';

import { useTranslation } from '@whity/features/i18n';
import { useStoreRefusal } from './use-store-refusal';

/**
 * Why a workspace's plugin stayed as it was, or its trial didn't start, in the
 * reader's language and with the names people know (#3480). `shown` gives
 * another plugin's name; without it the plugin's own short name stands.
 */
export function usePluginRefusal(): (name: string, body: unknown, fallback: string, status: number, shown?: (plugin: string) => string) => string {
  const t = useTranslation('admin');
  const refusal = useStoreRefusal();

  return (name, body, fallback, status, shown = (plugin) => plugin) => {
    const details = (body as { details?: { reason?: unknown; plugin?: unknown; plugins?: unknown } } | null | undefined)?.details ?? {};
    const other = shown(String(details.plugin ?? ''));
    switch (details.reason) {
      case 'trial_unavailable':
        return t('plugins.refused.trial', 'There is no trial left for {name} in this workspace.', { name });
      case 'offer_gone':
      case 'setup_gone':
        return t('plugins.refused.offerGone', 'This trial is no longer offered here. Load the page again.');
      case 'always_on':
        return t('plugins.refused.alwaysOn', '{name} is on for every workspace, so it can’t be switched here.', { name });
      case 'needs_purchase':
        return t('plugins.refused.needsPurchase', '{name} needs a plan that includes it, a purchase or a trial first.', { name });
      case 'required_by':
        return t('plugins.refused.requiredBy', 'Other plugins need {name}. Turn these off first: {others}.', {
          name,
          others: (Array.isArray(details.plugins) ? details.plugins : []).map((plugin) => shown(String(plugin))).join(' · '),
        });
      case 'dependency_unavailable':
        return t('plugins.refused.dependencyUnavailable', '{name} needs {other}, which workspaces here can’t use.', { name, other });
      case 'dependency_needs_purchase':
        return t('plugins.refused.dependencyFirst', '{name} needs {other} first. Get {other}, then try again.', { name, other });
      default:
        return refusal(body, fallback, status);
    }
  };
}
