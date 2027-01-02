'use client';

import { useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { useTextsReady } from '@/hooks/use-texts-ready';
import { templateSetupPath } from '@/lib/workspace-template';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { Button } from '@whity/ui/button';
import { Card } from '@whity/ui/card';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { PageHeader } from '@whity/ui/page-header';
import { Switch } from '@whity/ui/switch';
import { Icon } from '@whity/ui/icon';
import { iconNames, type IconName } from '@whity/ui/icon-map';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { useHomePath, useRefreshBranding, useWorkspaceCurrency } from '@/lib/branding-context';
import { useToast } from '@/lib/toast-context';
import { startCurrencies, startTimeZone } from '@/lib/workspace-start';
import { FieldSelect } from '@/components/field-select';
import { DEMO_SETUP_DAYS, demoTemplateKey, forgetDemoSetup, pendingDemoSetup, takeDemoProblem, tellAlreadySetUp } from '@/lib/demo-setup';
import { moneyText, parseMoney } from '@whity/ui/money/currency';
import { TemplatePlan } from '@/components/workspace-templates/template-plan';

type Template = components['schemas']['WorkspaceTemplateCard'];

/**
 * Start from a template (WHIT-1195, SDK 1.116): offered right after a
 * workspace is created, and from Settings › Plugins any time after (owner,
 * 2026-11-17: adopt mode, it only adds what is missing). Each card says what the template sets up and, when it
 * comes with a paid plugin, that the plugin can be tried free. Choosing one
 * asks once (examples on or off, and its theme when it has one: SDK 1.131,
 * TH.23), shows what it adds from a dry run (WHIT-1429, decision WT.1:
 * each part with Will be added, Already there, or Can't add and why),
 * applies it as the person, and opens its guided setup. Start blank is
 * always last.
 *
 * Someone who built a company in the website's demo (WHIT-1860) finds its
 * ready setup already open, with the look and the write-off limit they chose
 * there switched on. They confirm it like any other; nothing is set before.
 *
 * No card for this screen yet: brand ask brand-ask-workspace-templates.md §1.
 * Built from TplWelcomeWorkspace and PluginCard.
 */
export default function TemplatePickerPage() {
  const t = useTranslation('admin');
  const textsReady = useTextsReady('admin');
  const language = useLanguageCode();
  const router = useRouter();
  const homePath = useHomePath();
  const { data, loading, error, refetch } = useFetch(async () => {
    const { data: body, error: failed, response } = await api.GET('/api/v1/workspace/templates');
    // Someone who may not set this workspace up: the server refuses the list and the setup alike.
    if (response?.status === 403) return null;
    if (failed || !body) throw new Error(t('templates.loadError', 'The templates could not be loaded.'));
    // Only for a workspace that is still being started.
    const waiting = pendingDemoSetup();
    const demo = body.data.offerPicker ? waiting : null;
    const notice = waiting === null ? takeDemoProblem() : demo === null && tellAlreadySetUp() ? ('already-set-up' as const) : null;
    // What nobody has chosen yet, so it can be set right from the start.
    const { data: settings } = await api.GET('/api/v1/settings').catch(() => ({ data: undefined }));
    // Only while nothing is dated or priced here: later, a change would alter what is already said.
    const overridden = body.data.mayStart ? (settings?.data.overridden ?? null) : null;
    return { ...body.data, overridden, demo, notice, demoTheme: demo?.theme ? await findTheme(demo.theme) : null };
  }, []);
  // Undefined until the person opens or closes one: then the demo's is open.
  const [picked, setPicked] = useState<Template | null | undefined>(undefined);
  const demo = data?.demo ?? null;
  const demoTheme = data?.demoTheme ?? null;
  const preselected = demo
    ? (data?.templates.find((template) => template.key === demoTemplateKey(demo)) ??
      data?.templates.find((template) => template.key === 'blank') ??
      null)
    : null;
  const chosen = picked === undefined ? preselected : picked;
  const [useLimit, setUseLimit] = useState(true);
  const currency = useWorkspaceCurrency();
  const refreshBranding = useRefreshBranding();
  const { addToast } = useToast();
  const zone = startTimeZone();
  const asksCurrency = data?.overridden != null && !data.overridden.includes('billing.default_currency');
  const currencies = startCurrencies(zone, currency);
  const [pricesIn, setPricesIn] = useState<string | null>(null);
  const [examples, setExamples] = useState(true);
  const [useTheme, setUseTheme] = useState(true);
  const [applying, setApplying] = useState(false);
  const [applyError, setApplyError] = useState<string | null>(null);

  async function apply(template: Template) {
    setApplying(true);
    setApplyError(null);
    try {
      // First of all: the services are priced, and the hours read, by these.
      const start = {
        ...(data?.overridden != null && !data.overridden.includes('timezone') && zone !== null ? { timezone: zone } : {}),
        ...(asksCurrency ? { 'billing.default_currency': pricesIn ?? currencies[0] } : {}),
      };
      if (template.key !== 'blank' && Object.keys(start).length > 0 && !(await saved(api.PATCH('/api/v1/settings', { body: { settings: start } })))) {
        setApplyError(t('templates.applyError', 'The template could not be set up. Try again, or start blank.'));
        return;
      }
      const { response } = await api.POST('/api/v1/workspace/templates/{key}/apply', {
        params: { path: { key: template.key } },
        body: { examples: template.hasExamples ? examples : false, theme: template.theme && !demoTheme ? useTheme : false },
      });
      if (!response.ok) {
        setApplyError(t('templates.applyError', 'The template could not be set up. Try again, or start blank.'));
        return;
      }
      if (demo) {
        forgetDemoSetup();
        await applyDemo();
      }
      router.push(template.hasSetup || template.offer ? templateSetupPath(template.key) : homePath);
      // The theme is drawn by the layout: fetch it again so the new look shows.
      if (template.theme && useTheme) router.refresh();
    } catch {
      // Lost halfway: setting it up again only adds what is missing (WHIT-1956).
      setApplyError(t('templates.dropped', 'The connection dropped before it finished. Press Set it up again: it only adds what is missing.'));
    } finally {
      setApplying(false);
    }
  }

  /** The demo's look and limit, after the setup itself: one that fails is said, and the rest stands. */
  async function applyDemo() {
    if (demoTheme && useTheme && !(await saved(api.PATCH('/api/v1/settings', { body: { settings: { branding_theme: demoTheme.id } } })))) {
      addToast(t('templates.demo.themeFailed', 'Your workspace is set up, but the look could not be saved. Choose it in Branding.'), 'warning', 8000);
    }
    if (demoTheme && useTheme) void refreshBranding();
    if (
      demo?.limit &&
      useLimit &&
      !(await saved(api.PATCH('/api/v1/inventory/settings', { body: { approve_adjustments_above: String(demo.limit) } })))
    ) {
      addToast(t('templates.demo.limitFailed', 'Your workspace is set up, but the write-off limit could not be saved.'), 'warning', 8000);
    }
  }

  function close() {
    // Turned down: it doesn't open again by itself.
    if (demo) forgetDemoSetup();
    setPicked(null);
  }

  if (loading || !textsReady) {
    return (
      <LoadingRows
        label={textsReady ? t('templates.loading', 'Loading the templates') : ''}
        headers={[textsReady ? t('templates.template', 'Template') : '']}
      />
    );
  }
  // Always a way on: a sign-in can lead here while the server isn't answering (WHIT-1956).
  const toHome = (
    <Button asChild variant="outline">
      <Link href={homePath}>{t('templates.home', 'Go to the home page')}</Link>
    </Button>
  );
  if (error) {
    return (
      <div className="space-y-4">
        <AreaError message={error} retryLabel={t('plugins.tryAgain', 'Try again')} onRetry={() => void refetch()} />
        <div className="flex justify-center">{toHome}</div>
      </div>
    );
  }
  if (!data) {
    return (
      <div className="mx-auto max-w-md space-y-4 px-4 py-16 text-center" data-testid="template-no-access">
        <p className="text-foreground">{t('templates.noAccess', 'This workspace is set up by the people who manage its settings. You can start working right away.')}</p>
        {toHome}
      </div>
    );
  }

  return (
    <div className="mx-auto max-w-5xl space-y-6 px-4 pb-16 md:px-0">
      <PageHeader
        title={t('templates.title', 'How will you use {product}?')}
        description={t(
          'templates.description',
          'Pick the one closest to your business. It sets up the basics in a minute, free. It only adds what is missing, and you can change everything later.',
        )}
      />
      {data.notice ? (
        <Alert data-testid="demo-setup-notice">
          <AlertDescription>
            {data.notice === 'already-set-up'
              ? t(
                  'templates.demo.alreadySetUp',
                  'This workspace is already set up, so what you built in the demo was not added. You can still pick a ready setup here: it only adds what is missing.',
                )
              : t('templates.demo.expired', 'What you built in the demo was kept for {days} days, and that time has passed. Pick the ready setup closest to it.', {
                  days: DEMO_SETUP_DAYS,
                })}
          </AlertDescription>
        </Alert>
      ) : null}
      <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {data.templates.map((template) => (
          <li key={template.key}>
            <TemplateCard template={template} onChoose={() => setPicked(template)} />
          </li>
        ))}
      </ul>
      {toHome}

      <Dialog open={chosen !== null} onOpenChange={(open) => !open && !applying && close()}>
        {chosen ? (
          <DialogContent>
            <DialogHeader>
              <DialogTitle>{chosen.name}</DialogTitle>
              <DialogDescription>{chosen.summary}</DialogDescription>
            </DialogHeader>
            <div className="max-h-[60vh] space-y-4 overflow-y-auto">
              {demo && picked === undefined ? (
                <p className="text-sm text-foreground" data-testid="demo-setup-note">
                  {demoTemplateKey(demo) === chosen.key && chosen.key !== 'blank'
                    ? t('templates.demo.note', 'This is the closest ready setup to the company you built. Nothing is set up until you confirm.')
                    : t('templates.demo.noteBlank', 'There is no ready setup for the company you built yet, so it starts empty. Go back to see the others.')}
                </p>
              ) : null}
              {chosen.key !== 'blank' && asksCurrency ? (
                <div className="space-y-1.5">
                  <label htmlFor="template-currency" className="block text-sm font-medium text-foreground">
                    {t('templates.currency', 'Your prices are in')}
                  </label>
                  <FieldSelect
                    id="template-currency"
                    value={pricesIn ?? currencies[0]}
                    onChange={setPricesIn}
                    options={currencies.map((code) => ({ value: code, label: currencyName(code, language ?? 'en') }))}
                  />
                </div>
              ) : null}
              {chosen.hasExamples ? (
                <label className="flex items-start gap-3 text-sm">
                  <Switch checked={examples} onCheckedChange={setExamples} />
                  <span>
                    <span className="block text-foreground">{t('templates.examples', 'Add example customers and bookings')}</span>
                    <span className="block text-muted-foreground">
                      {t('templates.examplesHint', 'To see how it works. Remove them in one click when you are ready.')}
                    </span>
                  </span>
                </label>
              ) : null}
              {demoTheme ? (
                <label className="flex items-start gap-3 text-sm">
                  <Switch checked={useTheme} onCheckedChange={setUseTheme} />
                  <span>
                    <span className="block text-foreground">
                      {t('templates.demo.theme', 'Use the look you chose: {name}', { name: demoTheme.name[language ?? 'en'] ?? demoTheme.name.en ?? demoTheme.id })}
                    </span>
                    <span className="block text-muted-foreground">
                      {t('templates.demo.themeHint', 'Its colours, shapes and fonts. Change it any time in Branding.')}
                    </span>
                  </span>
                </label>
              ) : chosen.theme ? (
                <label className="flex items-start gap-3 text-sm">
                  <Switch checked={useTheme} onCheckedChange={setUseTheme} />
                  <span>
                    <span className="block text-foreground">
                      {t('templates.theme', 'Use its look: {name}', { name: chosen.theme.name ?? chosen.theme.id })}
                    </span>
                    <span className="block text-muted-foreground">
                      {t('templates.themeHint', 'Colours, shapes and fonts made for this kind of business. Change it any time in Branding.')}
                    </span>
                  </span>
                </label>
              ) : null}
              {demo?.limit ? (
                <label className="flex items-start gap-3 text-sm">
                  <Switch checked={useLimit} onCheckedChange={setUseLimit} />
                  <span>
                    <span className="block text-foreground">
                      {t('templates.demo.limit', 'Ask for approval to write off stock worth more than {amount}', {
                        amount: `\u2066${moneyText(parseMoney(String(demo.limit), currency), currency)}\u2069`,
                      })}
                    </span>
                    <span className="block text-muted-foreground">
                      {t('templates.demo.limitHint', 'The stock changes only after someone approves it.')}
                    </span>
                  </span>
                </label>
              ) : null}
              {chosen.key !== 'blank' ? (
                <WhatThisAdds
                  templateKey={chosen.key}
                  examples={chosen.hasExamples ? examples : false}
                  theme={chosen.theme && !demoTheme ? useTheme : false}
                />
              ) : (
                <SetsUp lines={chosen.setsUp} />
              )}
              {applyError ? (
                <Alert variant="destructive">
                  <AlertDescription>{applyError}</AlertDescription>
                </Alert>
              ) : null}
            </div>
            <DialogFooter>
              <Button variant="outline" disabled={applying} onClick={close}>
                {t('templates.back', 'Back')}
              </Button>
              <Button disabled={applying} onClick={() => void apply(chosen)}>
                {applying ? t('templates.applying', 'Setting it up…') : t('templates.apply', 'Set it up')}
              </Button>
            </DialogFooter>
          </DialogContent>
        ) : null}
      </Dialog>
    </div>
  );
}

/** "Jordanian Dinar (JOD)", in the reader's language. */
function currencyName(code: string, language: string): string {
  try {
    const name = new Intl.DisplayNames([language], { type: 'currency' }).of(code);
    return name && name !== code ? `${name} (${code})` : code;
  } catch {
    return code;
  }
}

/** Whether a save went through; a dropped connection counts as not. */
async function saved(request: Promise<{ response: Response }>): Promise<boolean> {
  try {
    return (await request).response.ok;
  } catch {
    return false;
  }
}

/** The theme when this workspace can use it, else null: then it is not offered. */
async function findTheme(id: string) {
  try {
    const { data } = await api.GET('/api/v1/themes');
    return data?.data.themes.find((theme) => theme.id === id) ?? null;
  } catch {
    return null;
  }
}

function TemplateCard({ template, onChoose }: { template: Template; onChoose: () => void }) {
  const t = useTranslation('admin');
  const icon: IconName = template.icon && (iconNames as readonly string[]).includes(template.icon) ? (template.icon as IconName) : 'template';

  return (
    <Card interactive className="h-full">
      <button
        type="button"
        onClick={onChoose}
        className="flex h-full w-full flex-col gap-3 p-5 text-start focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
      >
        <span className="flex items-center gap-3">
          <span className="flex size-10 items-center justify-center rounded-md bg-primary-tint text-primary">
            <Icon name={icon} size={20} />
          </span>
          <span className="text-base font-semibold text-foreground">{template.name}</span>
        </span>
        <span className="text-sm text-muted-foreground">{template.summary}</span>
        <SetsUp lines={template.setsUp.slice(0, 5)} />
        {template.offer && template.offer.trialDays > 0 ? (
          <span className="mt-auto text-xs text-muted-foreground">
            {t('templates.offers', 'Offers {plugin} · {days}-day free trial', { plugin: template.offer.pluginName, days: template.offer.trialDays })}
          </span>
        ) : null}
      </button>
    </Card>
  );
}

/**
 * What choosing it would add here, from the dry run: nothing is saved until
 * Set it up (WT.1). Asked again when the switches change.
 */
function WhatThisAdds({ templateKey, examples, theme }: { templateKey: string; examples: boolean; theme: boolean }) {
  const t = useTranslation('admin');
  const { data, loading, error } = useFetch(async () => {
    const { data: body, error: failed } = await api.POST('/api/v1/workspace/templates/{key}/preview', {
      params: { path: { key: templateKey } },
      body: { examples, theme },
    });
    if (failed || !body) throw new Error(t('templates.plan.loadError', 'What it adds could not be worked out. You can still set it up.'));
    return body.data.items ?? [];
  }, [templateKey, examples, theme]);

  return (
    <section className="space-y-2" aria-live="polite">
      <h3 className="text-sm font-semibold text-heading">{t('templates.plan.title', 'What this adds')}</h3>
      {loading ? (
        <p className="text-sm text-muted-foreground">{t('templates.plan.loading', 'Working out what it adds…')}</p>
      ) : error || !data ? (
        <p className="text-sm text-muted-foreground">{error}</p>
      ) : (
        <TemplatePlan items={data} only={['add', 'keep', 'skip']} />
      )}
    </section>
  );
}

function SetsUp({ lines }: { lines: string[] }) {
  const t = useTranslation('admin');

  return (
    <div className="space-y-1">
      <span className="block text-xs text-muted-foreground">{t('templates.setsUp', 'Sets up:')}</span>
      <ul className="space-y-1 text-sm text-foreground">
        {lines.map((line) => (
          <li key={line} className="flex items-start gap-2">
            <Icon name="check" className="mt-0.5 text-success" />
            <span>{line}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}
