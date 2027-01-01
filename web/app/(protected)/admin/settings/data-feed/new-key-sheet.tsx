'use client';

import { useAdminResponseRefusal } from '@/components/admin/use-admin-refusal';
import { useState } from 'react';
import { apiFetch } from '@/lib/api/client';
import { Input } from '@/components/ui/input';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { CopyBlock } from '@whity/ui/copy-block';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import {
  ScreenshotPlaceholder,
  TOOLS,
  datasetTitle,
  toolName,
  toolSteps,
  usePhoneWidth,
  type Expiry,
  type FeedOverview,
  type MadeKey,
} from './feed-shared';

/**
 * New key (WHIT-1470, design section 43 §7.1): a name, the datasets (all the
 * person can see, or a choice) and the expiry; then, once, the feed address
 * and the key with Copy, and the steps for each tool in tabs.
 *
 * A side sheet on a computer, a bottom sheet on a phone. On a phone the steps
 * say the tool runs on a computer (§7.4).
 */
export function NewKeySheet({
  open,
  overview,
  onOpenChange,
  onMade,
}: {
  open: boolean;
  overview: FeedOverview;
  onOpenChange: (open: boolean) => void;
  onMade: () => void;
}) {
  const t = useTranslation('admin');
  const errorText = useAdminResponseRefusal();
  const language = useLanguageCode();
  const phone = usePhoneWidth();
  const [name, setName] = useState('');
  const [choose, setChoose] = useState(false);
  const [picked, setPicked] = useState<string[]>([]);
  const [expiry, setExpiry] = useState<Expiry>('1y');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [made, setMade] = useState<MadeKey | null>(null);

  const readable = overview.datasets.filter((d) => d.readable);

  const reset = () => {
    setName('');
    setChoose(false);
    setPicked([]);
    setExpiry('1y');
    setError(null);
    setMade(null);
  };

  const close = (next: boolean) => {
    if (!next) reset();
    onOpenChange(next);
  };

  const create = async () => {
    setSaving(true);
    setError(null);
    const response = await apiFetch('/api/v1/feed/keys', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ name: name.trim(), datasets: choose ? picked : '*', expiry }),
    });
    setSaving(false);
    if (!response.ok) {
      setError(await errorText(response, t('dataFeed.new.failed', 'The key could not be made. Try again.')));
      return;
    }
    const body = (await response.json()) as { data: MadeKey };
    setMade(body.data);
    onMade();
  };

  const expiryLabel = (value: Expiry): string =>
    value === '90d'
      ? t('dataFeed.expiry.days90', '90 days')
      : value === '1y'
        ? t('dataFeed.expiry.year', '1 year')
        : t('dataFeed.expiry.never', 'Never');

  return (
    <Sheet open={open} onOpenChange={close}>
      <SheetContent
        side={phone ? 'bottom' : 'right'}
        closeLabel={t('dataFeed.new.close', 'Close')}
        className={
          phone
            ? 'max-h-[90dvh] overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))]'
            : 'w-full overflow-y-auto sm:max-w-xl'
        }
        data-testid="data-feed-new-key"
      >
        <SheetHeader>
          <SheetTitle>{made === null ? t('dataFeed.new.title', 'New key') : t('dataFeed.made.title', 'Your key is ready')}</SheetTitle>
          <SheetDescription>
            {made === null
              ? t('dataFeed.new.description', 'A key lets one tool read this workspace’s figures with your permissions.')
              : t('dataFeed.made.description', 'Copy the address and the key into your tool, then follow its steps.')}
          </SheetDescription>
        </SheetHeader>

        {made === null ? (
          <div className="space-y-5 px-4 pb-4">
            <label className="block space-y-1.5">
              <span className="text-sm font-medium">{t('dataFeed.new.name', 'Name')}</span>
              <Input
                value={name}
                maxLength={120}
                placeholder={t('dataFeed.new.namePlaceholder', 'Finance Power BI')}
                onChange={(e) => setName(e.target.value)}
                data-testid="data-feed-new-name"
              />
            </label>

            <fieldset className="space-y-2">
              <legend className="text-sm font-medium">{t('dataFeed.new.datasets', 'Datasets')}</legend>
              <label className="flex items-center gap-2 text-sm">
                <input type="radio" name="feed-datasets" checked={!choose} onChange={() => setChoose(false)} />
                {t('dataFeed.new.datasetsAll', 'All I can see')}
              </label>
              <label className="flex items-center gap-2 text-sm">
                <input type="radio" name="feed-datasets" checked={choose} onChange={() => setChoose(true)} />
                {t('dataFeed.new.datasetsChoose', 'Choose')}
              </label>
              {choose && (
                <div className="space-y-1.5 ps-6">
                  {readable.map((dataset) => (
                    <label key={dataset.name} className="flex items-center gap-2 text-sm">
                      <input
                        type="checkbox"
                        checked={picked.includes(dataset.name)}
                        onChange={(e) =>
                          setPicked((now) => (e.target.checked ? [...now, dataset.name] : now.filter((n) => n !== dataset.name)))
                        }
                      />
                      <span>{datasetTitle(dataset, language)}</span>
                      <code dir="ltr" className="text-xs text-muted-foreground">{dataset.name}</code>
                    </label>
                  ))}
                </div>
              )}
            </fieldset>

            <fieldset className="space-y-2">
              <legend className="text-sm font-medium">{t('dataFeed.new.expiry', 'Expires after')}</legend>
              {overview.expiries.map((value) => (
                <label key={value} className="flex items-center gap-2 text-sm">
                  <input type="radio" name="feed-expiry" checked={expiry === value} onChange={() => setExpiry(value)} />
                  {expiryLabel(value)}
                </label>
              ))}
            </fieldset>

            {error !== null && (
              <Alert variant="destructive">
                <AlertDescription>{error}</AlertDescription>
              </Alert>
            )}

            <SheetFooter className="px-0">
              <Button variant="outline" onClick={() => close(false)}>
                {t('dataFeed.new.cancel', 'Cancel')}
              </Button>
              <Button
                onClick={create}
                disabled={saving || name.trim() === '' || (choose && picked.length === 0)}
                data-testid="data-feed-create"
              >
                {t('dataFeed.new.create', 'Create')}
              </Button>
            </SheetFooter>
          </div>
        ) : (
          <div className="space-y-5 px-4 pb-4">
            <CopyBlock
              caption={t('dataFeed.made.address', 'Feed address')}
              value={made.address}
              copyLabel={t('dataFeed.copy', 'Copy')}
              copiedLabel={t('dataFeed.copied', 'Copied')}
              data-testid="data-feed-address"
            />
            <CopyBlock
              caption={t('dataFeed.made.key', 'Key')}
              value={made.secret}
              copyLabel={t('dataFeed.copy', 'Copy')}
              copiedLabel={t('dataFeed.copied', 'Copied')}
              data-testid="data-feed-secret"
            />
            <Alert>
              <AlertDescription>{t('dataFeed.made.once', 'Copy it now. You won’t see it again.')}</AlertDescription>
            </Alert>
            <p className="text-sm text-muted-foreground">
              {t('dataFeed.made.userName', 'When the tool asks how to sign in, choose Basic and type key as the user name.')}
            </p>
            {phone && (
              <p className="text-sm text-muted-foreground" data-testid="data-feed-phone-note">
                {t('dataFeed.made.computer', 'These tools run on a computer. Send yourself the address, and copy the key there.')}
              </p>
            )}
            <ToolTabs t={t} />
            <SheetFooter className="px-0">
              <Button onClick={() => close(false)} data-testid="data-feed-done">
                {t('dataFeed.made.done', 'Done')}
              </Button>
            </SheetFooter>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}

function ToolTabs({ t }: { t: TranslateFn }) {
  return (
    <Tabs defaultValue="powerbi">
      <TabsList className="flex h-auto w-full flex-wrap justify-start">
        {TOOLS.map((tool) => (
          <TabsTrigger key={tool} value={tool}>
            {toolName(tool, t)}
          </TabsTrigger>
        ))}
      </TabsList>
      {TOOLS.map((tool) => (
        <TabsContent key={tool} value={tool} className="space-y-3 pt-3">
          <ol className="list-decimal space-y-2 ps-5 text-sm">
            {toolSteps(tool, t).map((step) => (
              <li key={step}>{step}</li>
            ))}
          </ol>
          <ScreenshotPlaceholder tool={tool} t={t} />
        </TabsContent>
      ))}
    </Tabs>
  );
}
