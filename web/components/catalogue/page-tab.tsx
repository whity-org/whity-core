'use client';

/**
 * The public menu page (register SU.1): whether customers can open it, its
 * address to give out, and a code to print for the tables.
 */

import { useState } from 'react';
import QRCode from 'react-qr-code';
import { catalogueApi } from '@/lib/catalogue/api';
import type { MenuBasics } from '@/lib/catalogue/use-menu-basics';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { SwitchRow } from './switch-row';
import { useCatalogueErrorText } from './use-catalogue-refusal';

export function PageTab({ basics, canManage, onChanged }: { basics: MenuBasics; canManage: boolean; onChanged: () => Promise<void> }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const { addToast } = useToast();
  const [busy, setBusy] = useState(false);
  const { menu_page_enabled: on, menu_page_url: link } = basics.settings;

  const turn = async (next: boolean) => {
    setBusy(true);
    try {
      await catalogueApi.updateSettings(next);
      await onChanged();
      addToast(next ? t('catalogue.page.turnedOn', 'Your menu page is on') : t('catalogue.page.turnedOff', 'Your menu page is off'), 'success');
    } catch (e) {
      addToast(catalogueErrorText(e), 'error');
    } finally {
      setBusy(false);
    }
  };
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link ?? '');
      addToast(t('catalogue.page.copied', 'Copied'), 'success');
    } catch {
      addToast(t('catalogue.page.copyFailed', 'It could not be copied. Select it and copy it yourself.'), 'error');
    }
  };

  return (
    <Card className="max-w-2xl" data-testid="menu-page">
      <CardHeader>
        <CardTitle>{t('catalogue.page.title', 'Your menu page')}</CardTitle>
        <CardDescription>{t('catalogue.page.hint', 'Anybody with the address sees what is on sale, with prices and your opening hours, in your logo and colours. They can’t order on it yet.')}</CardDescription>
      </CardHeader>
      <CardContent className="grid gap-4">
        <SwitchRow
          label={t('catalogue.page.on', 'Customers can open it')}
          hint={canManage ? undefined : t('catalogue.page.ask', 'Ask someone who changes this workspace’s settings to change this.')}
          checked={on}
          disabled={!canManage || busy || (link === null && !on)}
          onChange={(next) => void turn(next)}
          testId="menu-page-on"
        />
        {link === null ? (
          <p className="m-0 text-sm text-muted-foreground">{t('catalogue.page.noHandle', 'Choose this workspace’s @handle first: the page’s address comes from it.')}</p>
        ) : (
          on && (
            <>
              <p className="m-0 rounded-control border border-border bg-muted px-3 py-2 font-mono text-sm break-all text-foreground select-all" dir="ltr" data-testid="menu-page-url">
                {link}
              </p>
              <div className="flex flex-wrap gap-2">
                <Button variant="outline" onClick={() => void copy()}>
                  <Icon name="copy" />
                  {t('catalogue.page.copy', 'Copy')}
                </Button>
                <Button variant="outline" asChild>
                  <a href={link} target="_blank" rel="noopener noreferrer">
                    <Icon name="external" />
                    {t('catalogue.page.open', 'Open it')}
                  </a>
                </Button>
              </div>
              <div className="grid justify-items-start gap-2">
                <span className="text-sm font-medium text-foreground">{t('catalogue.page.qr', 'For the tables and the counter')}</span>
                {/* Dark on light in both themes: a phone camera reads it reliably and it prints the same. */}
                <QRCode value={link} size={168} bgColor="#FFFFFF" fgColor="#000000" className="rounded p-3" style={{ background: '#FFFFFF', boxSizing: 'content-box' }} aria-label={t('catalogue.page.qrLabel', 'Code that opens your menu page')} />
              </div>
            </>
          )
        )}
      </CardContent>
    </Card>
  );
}
