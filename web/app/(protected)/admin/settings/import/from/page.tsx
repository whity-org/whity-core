'use client';

/**
 * Settings › Import › Bring in from… (WHIT-1585): exports straight from
 * HubSpot, Odoo or QuickBooks, on the shared import screen. First the tool,
 * then its exports (`?source=hubspot`); each export's columns are already
 * matched, nothing changes until the import runs, and bringing the same file
 * in again never makes anything twice.
 */

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { ImportScreen } from '@/components/import/import-screen';
import { NoAccess } from '@/components/no-access';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { isForbiddenError } from '@/lib/forbidden';
import { importApi, type ImportKind } from '@/lib/import/api';

type Source = 'hubspot' | 'odoo' | 'quickbooks';
const SOURCES: Source[] = ['hubspot', 'odoo', 'quickbooks'];
/** Product names stay as their makers write them, in both languages. */
const TOOL: Record<Source, string> = { hubspot: 'HubSpot', odoo: 'Odoo', quickbooks: 'QuickBooks' };

export default function BringInFromPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const params = useSearchParams();
  const asked = params.get('source');
  const source = SOURCES.find((s) => s === asked) ?? null;
  const [kinds, setKinds] = useState<ImportKind[] | null>(null);
  const [problem, setProblem] = useState<'forbidden' | 'failed' | null>(null);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    if (source !== null) return;
    let live = true;
    importApi
      .kinds('from')
      .then((list) => {
        if (!live) return;
        setKinds(list);
        setProblem(null);
      })
      .catch((e: unknown) => {
        if (live) setProblem(isForbiddenError(e) ? 'forbidden' : 'failed');
      });
    return () => {
      live = false;
    };
  }, [source, reload]);

  const breadcrumb = (
    <Link href="/admin/settings/import" className="hover:underline">
      {t('import.title', 'Import')}
    </Link>
  );

  if (source !== null) {
    return (
      <ImportScreen
        area={`from.${source}`}
        breadcrumb={
          <>
            {breadcrumb}
            <span className="mx-1 text-muted-foreground">/</span>
            <Link href="/admin/settings/import/from" className="hover:underline">
              {t('import.from.title', 'Bring in from another tool')}
            </Link>
          </>
        }
      />
    );
  }

  if (problem === 'forbidden') {
    return <NoAccess area={t('import.area', 'importing')} />;
  }

  const blurb: Record<Source, string> = {
    hubspot: t('import.from.hubspot', 'Contacts, companies and open deals.'),
    odoo: t('import.from.odoo', 'Contacts, products and unpaid invoices and bills.'),
    quickbooks: t('import.from.quickbooks', 'Customers, suppliers, products and services, the chart of accounts and open invoices.'),
  };
  const offered = SOURCES.filter((s) => (kinds ?? []).some((k) => k.area === `from.${s}`));

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={breadcrumb}
        title={t('import.from.title', 'Bring in from another tool')}
        description={t(
          'import.from.description',
          'Use the export files these tools make. {product} already knows their columns, shows what will happen before anything changes, and never makes the same record twice when you bring a file in again.'
        )}
      />

      {problem === 'failed' && (
        <Alert variant="destructive">
          <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
            {t('import.loadFailed', '{product} couldn’t load what you can import.')}
            <Button variant="outline" size="sm" onClick={() => setReload((n) => n + 1)}>
              {t('import.tryAgain', 'Try again')}
            </Button>
          </AlertDescription>
        </Alert>
      )}

      {kinds !== null && offered.length === 0 && (
        <p className="text-muted-foreground">{t('import.nothing', 'There is nothing you can import here. Ask someone who manages the workspace for access.')}</p>
      )}

      {offered.length > 0 && (
        <fieldset className="space-y-3">
          <legend className="mb-2 font-semibold">{t('import.from.which', 'Which tool are you moving from?')}</legend>
          <div className="grid grid-cols-[repeat(auto-fill,minmax(16rem,1fr))] gap-3">
            {offered.map((s) => (
              <button
                key={s}
                type="button"
                onClick={() => router.push(`/admin/settings/import/from?source=${s}`)}
                data-testid={`import-from-${s}`}
                className="rounded-lg border border-border p-4 text-start transition-colors hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
              >
                <span className="block font-semibold" dir="ltr">
                  {TOOL[s]}
                </span>
                <span className="mt-1 block text-sm text-muted-foreground">{blurb[s]}</span>
              </button>
            ))}
          </div>
        </fieldset>
      )}

      <Alert>
        <AlertDescription>
          {t(
            'import.from.order',
            'Bring files in this order: companies and contacts first, then deals, products and accounts, then invoices. Invoices need their customers and suppliers in {product}, and come in as drafts for you to look at.'
          )}
        </AlertDescription>
      </Alert>
    </div>
  );
}
