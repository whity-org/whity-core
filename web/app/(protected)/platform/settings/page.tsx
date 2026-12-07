'use client';

/**
 * Platform › Settings (design section 45 §4.1, §4.2, MK.5): open or pause the
 * platform, the page to share, its name and words, who can join and what they
 * are asked. The save bar is the page's main button; opening and pausing act at
 * once, with a question before pausing.
 */

import { useState } from 'react';
import { FieldSelect } from '@/components/field-select';
import { Labelled, Problem, useLocalName, usePlatformErrorText } from '@/components/platform/bits';
import { NamesFields, namesBody, namesOf } from '@/components/platform/fields';
import { PlatformPage, usePlatform } from '@/components/platform/platform-frame';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { api } from '@/lib/api/client';
import { PLATFORM_RULES, platformApi, sellPath, type Platform, type PlatformUpdate } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useTranslation } from '@whity/features/i18n';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { CopyBlock } from '@whity/ui/copy-block';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { SaveBar } from '@whity/ui/save-bar';
import { Textarea } from '@whity/ui/textarea';

const NONE = '__none';

interface Draft {
  name: { en: string; ar: string };
  about: { en: string; ar: string };
  joinMode: Platform['join_mode'];
  formId: number | null;
  currency: string;
}

function draftOf(platform: Platform): Draft {
  return { name: namesOf(platform.name), about: namesOf(platform.about), joinMode: platform.join_mode, formId: platform.signup_form_id, currency: platform.currency };
}

export default function PlatformSettingsPage() {
  const t = useTranslation('admin');
  const localName = useLocalName();
  const toast = useToast();
  const errorText = usePlatformErrorText();
  const { has } = useCapabilities();
  const { platform, refetch } = usePlatform();
  const canChange = has(PLATFORM_RULES);
  const saved = draftOf(platform);
  const [draft, setDraft] = useState<Draft | null>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [pausing, setPausing] = useState(false);
  // Whoever sets the rules may not read forms: then only the chosen one is kept.
  const forms = useFetch(async () => {
    const { data } = await api.GET('/api/v1/forms', { params: { query: { status: 'published' } } });
    return ((data as { data?: { id: number; name: Record<string, string> }[] } | undefined)?.data ?? []) as { id: number; name: Record<string, string> }[];
  }, []);

  const current = draft ?? saved;
  const change = (patch: Partial<Draft>) => setDraft({ ...current, ...patch });
  const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);
  const dirty = !same(current, saved);

  const send = async (body: PlatformUpdate, message: string) => {
    setBusy(true);
    setProblem(null);
    try {
      await platformApi.update(body);
      toast.addToast(message, 'success');
      refetch();
      return true;
    } catch (e) {
      setProblem(errorText(e));
      return false;
    } finally {
      setBusy(false);
    }
  };
  const save = async () => {
    const name = namesBody(current.name);
    if (name === null) {
      setProblem(t('marketplace.needName', 'Write a name in English or Arabic.'));
      return;
    }
    const body: PlatformUpdate = {
      ...(same(current.name, saved.name) ? {} : { name }),
      ...(same(current.about, saved.about) ? {} : { about: { en: current.about.en.trim() || null, ar: current.about.ar.trim() || null } }),
      ...(current.joinMode === saved.joinMode ? {} : { join_mode: current.joinMode }),
      ...(current.formId === saved.formId ? {} : { signup_form_id: current.formId }),
      ...(current.currency === saved.currency ? {} : { currency: current.currency.trim().toUpperCase() }),
    };
    if (await send(body, t('marketplace.saved', 'Saved.'))) setDraft(null);
  };

  const open = platform.status === 'live';
  const address = `${typeof window === 'undefined' ? '' : window.location.origin}${sellPath(platform.handle)}`;
  const joining: { value: Draft['joinMode']; label: string; hint: string }[] = [
    { value: 'approval', label: t('marketplace.join.approval', 'They apply, and you decide'), hint: t('marketplace.join.approvalHint', 'Each one waits for a person on Waiting for you.') },
    { value: 'open', label: t('marketplace.join.open', 'They join at once'), hint: t('marketplace.join.openHint', 'One that left or was removed still waits for a person.') },
    { value: 'closed', label: t('marketplace.join.closed', 'Only by invitation'), hint: t('marketplace.join.closedHint', 'Your page says so, and nobody can apply.') },
  ];

  return (
    <PlatformPage tab="settings" description={t('marketplace.settings.description', 'Your platform’s name, its page, and who can join.')}>
      <Card>
        <CardHeader>
          <CardTitle className="flex flex-wrap items-center gap-3">
            {t('marketplace.settings.open', 'Open to vendors')}
            <Badge variant={open ? 'success' : 'outline'} data-testid="platform-status">
              {open ? t('marketplace.platform.live', 'Open') : platform.status === 'draft' ? t('marketplace.platform.draft', 'Not open yet') : t('marketplace.platform.paused', 'Paused')}
            </Badge>
          </CardTitle>
          <CardDescription>
            {open
              ? t('marketplace.settings.openBody', 'Share this page with workspaces that want to sell.')
              : t('marketplace.settings.closedBody', 'Nobody can join and its page is off. Vendors you already have keep selling.')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {open && <CopyBlock value={address} copyLabel={t('marketplace.copy', 'Copy')} copiedLabel={t('marketplace.copied', 'Copied')} />}
          <div className="flex flex-wrap gap-2">
            {open && (
              <Button asChild variant="outline">
                <a href={sellPath(platform.handle)} target="_blank" rel="noreferrer">
                  {t('marketplace.settings.see', 'See the page')}
                </a>
              </Button>
            )}
            {canChange &&
              (open ? (
                <Button variant="outline" onClick={() => setPausing(true)} data-testid="platform-pause">
                  {t('marketplace.platform.pause', 'Pause')}
                </Button>
              ) : (
                // While something is unsaved, Save is the page's main button.
                <Button
                  variant={dirty ? 'outline' : 'default'}
                  loading={busy}
                  onClick={() => void send({ status: 'live' }, t('marketplace.platform.opened', 'Your platform is open.'))}
                  data-testid="platform-open"
                >
                  {t('marketplace.platform.open', 'Open the platform')}
                </Button>
              ))}
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t('marketplace.settings.words', 'Name and words')}</CardTitle>
          <CardDescription>{t('marketplace.settings.wordsBody', 'Vendors and customers see these, with your workspace’s logo and colour.')}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <NamesFields id="platform-name" value={current.name} onChange={(name) => change({ name })} disabled={!canChange} />
          <div className="grid gap-4 sm:grid-cols-2">
            <Labelled id="about-en" label={t('marketplace.about.en', 'What vendors read first, in English')}>
              <Textarea id="about-en" dir="ltr" lang="en" rows={4} maxLength={2000} value={current.about.en} onChange={(e) => change({ about: { ...current.about, en: e.target.value } })} disabled={!canChange} />
            </Labelled>
            <Labelled id="about-ar" label={t('marketplace.about.ar', 'What vendors read first, in Arabic')}>
              <Textarea id="about-ar" dir="rtl" lang="ar" rows={4} maxLength={2000} value={current.about.ar} onChange={(e) => change({ about: { ...current.about, ar: e.target.value } })} disabled={!canChange} />
            </Labelled>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle id="join-title">{t('marketplace.settings.join', 'Who can join')}</CardTitle>
        </CardHeader>
        <CardContent className="space-y-5">
          <RadioGroup aria-labelledby="join-title" value={current.joinMode} onValueChange={(v) => change({ joinMode: v as Draft['joinMode'] })} disabled={!canChange} className="gap-3">
            {joining.map((mode) => (
              <label key={mode.value} className="flex items-start gap-3">
                <RadioGroupItem value={mode.value} className="mt-1" data-testid={`join-${mode.value}`} />
                <span>
                  <span className="block font-medium">{mode.label}</span>
                  <span className="block text-sm text-muted-foreground">{mode.hint}</span>
                </span>
              </label>
            ))}
          </RadioGroup>
          <div className="max-w-md">
            <Labelled
              id="signup-form"
              label={t('marketplace.settings.form', 'What you ask them')}
              help={t('marketplace.settings.formHint', 'One of your published forms. You read the answers before you decide.')}
            >
              <FieldSelect
                id="signup-form"
                value={current.formId === null ? NONE : String(current.formId)}
                onChange={(v) => change({ formId: v === NONE ? null : Number(v) })}
                disabled={!canChange || current.joinMode === 'closed'}
                options={[
                  { value: NONE, label: t('marketplace.settings.noForm', 'Nothing') },
                  ...(forms.data ?? []).map((form) => ({ value: String(form.id), label: localName(form.name) })),
                  ...(current.formId !== null && !forms.data?.some((form) => form.id === current.formId)
                    ? [{ value: String(current.formId), label: t('marketplace.settings.otherForm', 'The form chosen now') }]
                    : []),
                ]}
              />
            </Labelled>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t('marketplace.settings.currency', 'Currency')}</CardTitle>
          <CardDescription>{t('marketplace.settings.currencyBody', 'What the prices of your plans are in. It can’t change once you have a plan.')}</CardDescription>
        </CardHeader>
        <CardContent className="max-w-48">
          <Input
            id="platform-currency"
            dir="ltr"
            label={t('marketplace.settings.currencyCode', 'Three-letter code')}
            maxLength={3}
            value={current.currency}
            onChange={(e) => change({ currency: e.target.value.toUpperCase() })}
            disabled={!canChange}
          />
        </CardContent>
      </Card>

      <Problem>{problem}</Problem>
      <SaveBar
        dirty={dirty && canChange}
        summary={t('marketplace.settings.unsaved', 'You have changes that aren’t saved.')}
        discardLabel={t('marketplace.settings.discard', 'Discard')}
        saveLabel={t('marketplace.save', 'Save changes')}
        saving={busy}
        onDiscard={() => {
          setDraft(null);
          setProblem(null);
        }}
        onSave={() => void save()}
      />
      <ConfirmAction
        open={pausing}
        onOpenChange={setPausing}
        title={t('marketplace.platform.pauseTitle', 'Pause your platform?')}
        description={t('marketplace.platform.pauseBody', 'Nobody new can join and its page goes off. Your vendors keep selling. You can open it again any time.')}
        confirmLabel={t('marketplace.platform.pause', 'Pause')}
        cancelLabel={t('action.cancel', 'Cancel')}
        variant="default"
        onConfirm={async () => {
          await send({ status: 'paused' }, t('marketplace.platform.pausedDone', 'Your platform is paused.'));
          setPausing(false);
        }}
      />
    </PlatformPage>
  );
}
