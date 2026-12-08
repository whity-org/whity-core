'use client';

/**
 * One invoice or credit note in the customer area (WHIT-1416, design section
 * 41 §8.3, CA.15): its lines and totals, what is paid and what is due, and
 * How to pay in the workspace's own words. Pay now comes with a payment
 * plugin (BM.16), not in core. Download PDF saves the invoice as the workspace
 * printed it, in the customer's language (WHIT-1542).
 */

import Link from 'next/link';
import { use, useState } from 'react';
import { api } from '@/lib/api/client';
import { areaHref, useCustomerArea } from '@/lib/customer-area';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { useDateDisplay } from '@whity/features/datetime';
import { useCurrentLanguage, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { LoadState, PageTitle, useAreaLoad } from '@/components/customer-area/area-parts';
import { useBillWords } from '@/components/customer-area/area-rows';
import { DocumentLines, HowToPay, Row } from '@/components/customer-area/document-parts';

type Invoice = components['schemas']['CustomerAreaInvoice'];

export default function CustomerInvoice({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const invoiceId = Number(id);
  const t = useTranslation('customer');
  const dates = useDateDisplay();
  const words = useBillWords();
  const { currentLanguage } = useCurrentLanguage();
  const { handle } = useCustomerArea();
  const [state, retry] = useAreaLoad<Invoice>(
    () => api.GET('/api/v1/customer-area/{handle}/bills/invoices/{id}', { params: { path: { handle, id: invoiceId } } }),
    [handle, invoiceId],
  );
  const [downloading, setDownloading] = useState(false);
  const [downloadProblem, setDownloadProblem] = useState(false);

  const download = async (number: string | null | undefined) => {
    setDownloading(true);
    setDownloadProblem(false);
    try {
      const result = await api.GET('/api/v1/customer-area/{handle}/bills/invoices/{id}/pdf', {
        params: { path: { handle, id: invoiceId } },
        parseAs: 'blob',
      });
      if (!result.response.ok || !(result.data instanceof Blob)) {
        setDownloadProblem(true);
        return;
      }
      const url = URL.createObjectURL(result.data);
      const a = document.createElement('a');
      a.href = url;
      a.download = `${number ?? `invoice-${invoiceId}`}.pdf`;
      a.click();
      URL.revokeObjectURL(url);
    } catch {
      setDownloadProblem(true);
    } finally {
      setDownloading(false);
    }
  };

  return (
    <div className="space-y-5">
      <Link href={areaHref(handle, 'bills')} className="text-sm text-muted-foreground hover:underline">
        {t('doc.back', 'All bills')}
      </Link>
      <LoadState state={state} onRetry={retry} />
      {state.kind === 'ready' && (
        <>
          <PageTitle>
            {words.kind[state.data.kind] ?? words.kind.invoice}{' '}
            <bdi dir="ltr" className="font-mono">
              {state.data.number}
            </bdi>
          </PageTitle>
          <p className="text-muted-foreground">
            {words.status({ kind: state.data.kind as 'invoice', status: state.data.status, overdue: state.data.overdue ?? false, due_minor: state.data.due_minor })}
            {state.data.date ? ` · ${dates.date(state.data.date)}` : ''}
            {state.data.due_date && state.data.due_minor > 0 ? ` · ${t('invoice.dueBy', 'Due by {date}', { date: dates.date(state.data.due_date) ?? '' })}` : ''}
          </p>
          {state.data.number && (
            <div className="space-y-2">
              <Button variant="outline" loading={downloading} disabled={downloading} onClick={() => void download(state.data.number)} data-testid="customer-invoice-pdf">
                <Icon name="download" />
                {t('invoice.downloadPdf', 'Download PDF')}
              </Button>
              {downloadProblem && (
                <p className="text-sm text-destructive" role="alert">
                  {t('invoice.downloadProblem', 'The PDF could not be made just now. Try again in a minute.')}
                </p>
              )}
            </div>
          )}
          <DocumentLines
            lines={state.data.lines.map((l) => ({ description: l.description, quantity: l.quantity, price_minor: l.unit_price_minor ?? 0, discount_bp: l.discount_bp, total_minor: l.total_minor }))}
            currency={state.data.currency}
            subtotal={state.data.subtotal_minor ?? 0}
            tax={state.data.tax_minor ?? 0}
            total={state.data.total_minor}
            pricesIncludeTax={state.data.prices_include_tax ?? false}
            extra={
              <>
                {(state.data.paid_minor ?? 0) > 0 && (
                  <Row label={t('invoice.paid', 'Paid')}>
                    <Money minor={state.data.paid_minor ?? 0} currency={state.data.currency} />
                  </Row>
                )}
                {state.data.due_minor > 0 && (
                  <div className="flex justify-between text-base font-semibold" data-testid="customer-invoice-due">
                    <dt>{t('invoice.toPay', 'To pay')}</dt>
                    <dd>
                      <Money minor={state.data.due_minor} currency={state.data.currency} />
                    </dd>
                  </div>
                )}
              </>
            }
          />
          {state.data.kind === 'invoice' && state.data.due_minor > 0 && (
            <HowToPay text={state.data.how_to_pay} arabic={String(currentLanguage ?? '').startsWith('ar')} />
          )}
        </>
      )}
    </div>
  );
}
