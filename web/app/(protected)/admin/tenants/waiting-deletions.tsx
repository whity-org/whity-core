'use client';

/**
 * Why a deletion waits, for the operator (WHIT-1368): in plain words, since
 * when, and beneath it the tables or files for whoever has to fix it. Shown
 * whatever page or search the list is on.
 */

import Link from 'next/link';
import { IconAlertTriangle } from '@tabler/icons-react';
import type { components } from '@whity/api-client';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { Alert } from '@whity/ui/alert';
import { localizedText } from '@whity/ui/localized-text';

export type WaitingDeletion = components['schemas']['WaitingDeletion'];
type Reason = WaitingDeletion['reasons'][number];

function useReasonText() {
  const t = useTranslation('admin');
  return (code: Reason['code']): string => {
    switch (code) {
      case 'plugin_table':
        return t('tenants.waiting.pluginTable', 'A plugin keeps data in tables it has not described, so Whity can’t tell what may be deleted. Update the plugin that made them, or install it again.');
      case 'files':
        return t('tenants.waiting.files', 'Some files can’t be deleted from the file storage. Check that Whity may delete files there. It tries again every hour.');
      case 'storage':
        return t('tenants.waiting.storage', 'The file storage does not answer. Check its settings. Whity tries again every hour.');
      case 'platform':
        return t('tenants.waiting.platform', 'Other workspaces still sell on its platform. They have to leave it first.');
      case 'payment':
        return t('tenants.waiting.payment', 'A customer’s payment is still in progress.');
      case 'refund':
        return t('tenants.waiting.refund', 'A refund is still in progress.');
      case 'tax_invoice':
        return t('tenants.waiting.taxInvoice', 'An invoice is on its way to the tax authority.');
      case 'renewal':
        return t('tenants.waiting.renewal', 'Something it pays for would be charged again. An owner has to end it at the payment provider first.');
      case 'payment_service':
        return t('tenants.waiting.paymentService', 'The payment service does not answer. Whity tries again every hour.');
      case 'subscription':
        return t('tenants.waiting.subscription', 'It has a subscription, and no payment plugin is on that could stop it. Turn the payment plugin on. If it is gone for good, end the subscription at the payment provider, then say so on the workspace’s page under Plan and billing.');
      case 'kept':
        return t('tenants.waiting.kept', 'An owner had kept it, and a restored backup closed it again. It is not deleted. An owner can open it again from My workspaces.');
      case 'late':
        return t('tenants.waiting.late', 'Its date was over long before Whity looked, as after a restored backup. If it should still go, delete it again from the list.');
      case 'plugin':
        return t('tenants.waiting.plugin', 'A plugin asks to wait.');
      case 'linked_rows':
        return t('tenants.waiting.linkedRows', 'Data of another workspace is tied to data of this one, and would change with it.');
      case 'rows':
        return t('tenants.waiting.rows', 'Some data can’t be deleted, or keeps coming back. Whity tries again every hour.');
      default:
        return t('tenants.waiting.error', 'It stopped with an error. The details are in the server log. Whity tries again every hour.');
    }
  };
}

export function WaitingDeletions({ waiting }: { waiting: WaitingDeletion[] }) {
  const t = useTranslation('admin');
  const language = useLanguageCode();
  const dates = useDateDisplay();
  const reasonText = useReasonText();
  if (waiting.length === 0) return null;

  return (
    <section className="space-y-3" aria-label={t('tenants.waiting.label', 'Deletions that are waiting')}>
      {waiting.map((it) => {
        const name = localizedText(it.names, language, it.nameLanguage, it.name);
        const since = dates.dateTime(it.since);
        const ends = dates.date(it.closesAt);
        return (
          <Alert key={it.id} variant="warning" role="status">
            <IconAlertTriangle aria-hidden />
            <div className="min-w-0 space-y-2">
              <h2 className="text-sm font-semibold">
                {it.ahead
                  ? t('tenants.waiting.aheadTitle', 'Something has to be fixed before {name} can be deleted', { name })
                  : t('tenants.waiting.title', 'Deleting {name} is waiting', { name })}
              </h2>
              {(it.ahead ? ends : since) !== null && (
                <p className="text-xs text-muted-foreground">
                  {it.ahead
                    ? t('tenants.waiting.ends', 'The 14 days end on {date}. There is time to fix this before then.', { date: ends ?? '' })
                    : t('tenants.waiting.since', 'Since {date}', { date: since ?? '' })}
                </p>
              )}
              <ul className="space-y-2">
                {it.reasons.map((reason) => (
                  <li key={reason.code}>
                    <p>{reasonText(reason.code)}</p>
                    {reason.code === 'subscription' && (
                      <Link href={`/admin/tenants/${it.id}`} className="mt-1 inline-block text-sm font-medium underline underline-offset-4">
                        {t('tenants.waiting.openWorkspace', 'Open {name}', { name })}
                      </Link>
                    )}
                    {reason.details.length > 0 && (
                      <p className="mt-1 flex flex-wrap gap-x-2 text-xs text-muted-foreground">
                        <span>{t('tenants.waiting.details', 'For whoever fixes it:')}</span>
                        {reason.details.map((detail) => (
                          <bdi key={detail} className="break-all font-mono">
                            {detail}
                          </bdi>
                        ))}
                        {reason.more > 0 && <span>{t('tenants.waiting.more', 'and {count} more', { count: reason.more })}</span>}
                      </p>
                    )}
                  </li>
                ))}
              </ul>
            </div>
          </Alert>
        );
      })}
    </section>
  );
}
