'use client';

/**
 * One splash screen (WHIT-1804, docs/design/52-splash-screens.md section 4):
 * fields only, in English and Arabic, with the same card beside them as people
 * will see it. Texts and choices wait in the save bar; a picture is kept as soon
 * as it is chosen. The numbers are totals: nobody's name is here or in the API.
 */
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import { useRef, useState } from 'react';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { DatePicker } from '@whity/ui/date-picker';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { Icon } from '@whity/ui/icon';
import { Input } from '@whity/ui/input';
import { KpiStrip } from '@whity/ui/kpi-strip';
import { AreaError } from '@whity/ui/page-states';
import { SaveBar } from '@whity/ui/save-bar';
import { Textarea } from '@whity/ui/textarea';
import { ViewToggle } from '@whity/ui/view-toggle';
import { useIsDarkMode } from '@whity/ui/utils';
import { DEFAULT_PRODUCT_NAME, useLanguageCode, useTranslation } from '@whity/features/i18n';
import { PageHeader } from '@whity/ui/page-header';
import { outsideHost, type SplashTexts } from '@/components/splash/splash-card';
import { AccessDenied } from '@/components/ui/access-denied';
import { useFetch } from '@/hooks/useFetch';
import { isoDay } from '@/lib/accounting/api';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { useBranding } from '@/lib/branding-context';
import { ForbiddenError } from '@/lib/forbidden';
import { useToast } from '@/lib/toast-context';
import { SYSTEM_TENANT_ID } from '../../settings-shared';
import { Choice, Field } from '../fields';
import { KindChoice } from '../kind-choice';
import { SplashPreview } from '../splash-preview';
import { StateBadge } from '../state-badge';
import { SPLASHES_HREF, splashState, useSplashWords, type Splash, type SplashSettings } from '../splash-shared';

type Language = 'en' | 'ar';
type Draft = Pick<Splash, 'kind' | 'notice_for' | 'reason' | 'reach' | 'role_ids' | 'place' | 'texts' | 'link' | 'starts_on' | 'ends_on'>;
type Asking = 'publish' | 'end' | 'delete' | null;

const LIMITS: Record<keyof SplashTexts, number> = { heading: 60, body: 240, button: 30, alt: 160 };
const FIELDS = ['kind', 'notice_for', 'reason', 'reach', 'role_ids', 'place', 'texts', 'link', 'starts_on', 'ends_on'] as const;

export default function SplashScreenPage() {
  const id = Number(useParams<{ id: string }>().id);
  const t = useTranslation('admin');
  const { data, loading, forbidden, error, refetch } = useFetch<{ splash: Splash | null; settings: SplashSettings }>(async () => {
    const [one, settings] = await Promise.all([
      api.GET('/api/v1/splashes/{id}', { params: { path: { id } } }),
      api.GET('/api/v1/splashes/settings'),
    ]);
    if (one.response.status === 403) throw new ForbiddenError();
    if (one.response.status !== 404 && !one.data) throw new Error('failed');
    if (!settings.data) throw new Error('failed');
    return { splash: one.data?.data ?? null, settings: settings.data.data };
  }, [id]);

  if (forbidden) {
    return <AccessDenied description={t('splashes.accessDenied', 'Ask a workspace admin for the permission to make splash screens.')} />;
  }
  if (error || (data && data.splash === null)) {
    return (
      <AreaError
        message={error ? t('splashes.loadFailed', 'The splash screens could not be loaded') : t('splashes.gone', 'This splash screen is not here any more.')}
        retryLabel={t('splashes.retry', 'Try again')}
        onRetry={() => void refetch()}
      />
    );
  }
  if (loading || !data?.splash) return <div className="h-64 animate-pulse rounded-card bg-muted" aria-busy="true" />;
  return <Editor key={id} loaded={data.splash} settings={data.settings} />;
}

function Editor({ loaded, settings }: { loaded: Splash; settings: SplashSettings }) {
  const t = useTranslation('admin');
  const reader = useLanguageCode() ?? 'en';
  const router = useRouter();
  const { addToast } = useToast();
  const { user } = useAuth();
  const { siteName, productName = DEFAULT_PRODUCT_NAME } = useBranding();
  const isDark = useIsDarkMode();
  const operator = user?.tenant_id === SYSTEM_TENANT_ID;

  const say = useSplashWords(operator);

  const [splash, setSplash] = useState(loaded);
  const [draft, setDraft] = useState<Partial<Draft>>({});
  const [language, setLanguage] = useState<Language>(reader === 'ar' ? 'ar' : 'en');
  const [wrong, setWrong] = useState<Record<string, string>>({});
  const [problem, setProblem] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [sending, setSending] = useState(false);
  const [asking, setAsking] = useState<Asking>(null);
  const [previewing, setPreviewing] = useState(false);
  const file = useRef<HTMLInputElement>(null);

  const now: Splash = { ...splash, ...draft };
  const changed = FIELDS.filter((field) => field in draft && JSON.stringify(draft[field]) !== JSON.stringify(splash[field]));
  const dirty = changed.length > 0;
  const state = splashState(splash, isoDay(new Date()));
  // One that ended by its last day may still get a later one; one ended by hand may not. The server says which.
  const ended = splash.status === 'ended';
  const words = now.texts[language];
  const other: Language = language === 'en' ? 'ar' : 'en';
  const started = (code: Language) => Object.values(now.texts[code]).some((text) => text.trim() !== '');

  const update = (patch: Partial<Draft>) => {
    setDraft((before) => ({ ...before, ...patch }));
    setWrong({});
    setProblem(null);
  };
  const write = (field: keyof SplashTexts, text: string) => update({ texts: { ...now.texts, [language]: { ...words, [field]: text } } });

  /** Shows what the server refused, in the language that needs it. */
  const refused = (body: unknown) => {
    const { message, fields } = say.refusal(body);
    setProblem(message);
    setWrong(fields);
    const texts = Object.keys(fields).filter((field) => field.startsWith('texts.'));
    if (texts.length > 0 && !texts.some((field) => field.startsWith(`texts.${language}.`))) setLanguage(other);
  };
  const accept = (next: Splash) => {
    setSplash(next);
    setWrong({});
    setProblem(null);
  };

  const save = async () => {
    setSaving(true);
    const body = Object.fromEntries(changed.map((field) => [field, now[field]]));
    const result = await api.PATCH('/api/v1/splashes/{id}', { params: { path: { id: splash.id } }, body });
    setSaving(false);
    if (!result.data) return refused(result.error);
    accept(result.data.data);
    setDraft({});
    addToast(t('splashes.saved', 'Saved'), 'success');
  };

  const send = async (chosen: File | undefined) => {
    if (!chosen) return;
    setSending(true);
    const body = new FormData();
    body.append('file', chosen);
    const result = await api.POST('/api/v1/splashes/{id}/picture', {
      params: { path: { id: splash.id } },
      body,
      bodySerializer: (form: unknown) => form as FormData,
    } as never);
    setSending(false);
    const made = result as { data?: { data: Splash }; error?: unknown };
    if (!made.data) return refused(made.error);
    accept(made.data.data);
  };

  const act = async (what: 'publish' | 'end' | 'copy') => {
    const params = { params: { path: { id: splash.id } } };
    const result =
      what === 'publish'
        ? await api.POST('/api/v1/splashes/{id}/publish', params)
        : what === 'end'
          ? await api.POST('/api/v1/splashes/{id}/end', params)
          : await api.POST('/api/v1/splashes/{id}/copy', params);
    setAsking(null);
    if (!result.data) return refused(result.error);
    if (what === 'copy') {
      router.push(`${SPLASHES_HREF}/${result.data.data.id}`);
      return;
    }
    accept(result.data.data);
    addToast(what === 'publish' ? t('splashes.published', 'Published') : t('splashes.endedNow', 'Ended. Nobody sees it any more.'), 'success');
  };

  const remove = async () => {
    const result = await api.DELETE('/api/v1/splashes/{id}', { params: { path: { id: splash.id } } });
    setAsking(null);
    if (!result.data) return refused(result.error);
    addToast(t('splashes.deleted', 'Deleted'), 'success');
    router.push(SPLASHES_HREF);
  };

  const host = outsideHost(now.link);
  const textField = (field: keyof SplashTexts, label: string, hint?: string) => {
    const name = `texts.${language}.${field}`;
    const shared = {
      id: `splash-${field}`,
      value: words[field],
      maxLength: LIMITS[field],
      dir: language === 'ar' ? 'rtl' : 'ltr',
      lang: language,
      disabled: ended,
      'aria-invalid': wrong[name] !== undefined,
      'aria-describedby': `splash-${field}-hint`,
    } as const;
    return (
      <Field
        id={shared.id}
        label={label}
        error={wrong[name]}
        hint={hint ?? t('splashes.left', '{used} of {max} characters', { used: String(words[field].length), max: String(LIMITS[field]) })}
      >
        {field === 'body' ? (
          <Textarea {...shared} rows={3} onChange={(event) => write(field, event.target.value)} />
        ) : (
          <Input {...shared} onChange={(event) => write(field, event.target.value)} />
        )}
      </Field>
    );
  };
  const day = (field: 'starts_on' | 'ends_on', label: string, hint: string) => (
    <DatePicker
      label={label}
      value={now[field] ?? undefined}
      onChange={(date) => update({ [field]: date ? isoDay(date) : null })}
      placeholder={t('splashes.day.none', 'No date')}
      helperText={hint}
      errorText={wrong[field]}
      disabled={ended}
      clearLabel={t('splashes.day.clear', 'Clear the date')}
      clearButtonLabel={t('splashes.day.clear', 'Clear the date')}
      todayLabel={t('splashes.day.today', 'Today')}
      previousMonthLabel={t('splashes.day.previous', 'Previous month')}
      nextMonthLabel={t('splashes.day.next', 'Next month')}
    />
  );
  const who = say.who(now, settings.roles);
  const reaches = operator ? say.reaches(now.kind, settings.hidden_in) : null;
  const preview = (startOn: 'computer' | 'phone') => (
    <div className="grid gap-3">
      <SplashPreview
        startOn={startOn}
        language={language}
        dark={isDark}
        texts={now.texts}
        from={operator ? productName : siteName}
        link={now.link}
        pictureUrl={now.picture_url}
        required={now.kind === 'required'}
      />
      <div className="grid gap-1 text-sm" data-testid="splash-seen-by">
        <p>{t('splashes.seenBy', 'Seen by: {who}.', { who })}</p>
        {reaches !== null && <p className="text-muted-foreground">{reaches}</p>}
      </div>
    </div>
  );

  return (
    <div className="@container/page space-y-6 pb-16">
      <PageHeader
        title={<bdi>{say.name(splash)}</bdi>}
        badge={<StateBadge state={state} splash={splash} />}
        breadcrumb={
          <Link href={SPLASHES_HREF} className="text-sm text-link hover:underline">
            {t('splashes.title', 'Splash screens')}
          </Link>
        }
        action={
          <div className="flex flex-wrap gap-2">
            {splash.status !== 'published' && (
              <Button variant="outline" onClick={() => setAsking('delete')}>
                {t('splashes.delete', 'Delete')}
              </Button>
            )}
            {splash.status !== 'draft' && (
              <Button variant="outline" onClick={() => void act('copy')}>
                {t('splashes.copy', 'Copy to a new draft')}
              </Button>
            )}
            {splash.status === 'published' && (
              <Button variant="outline" onClick={() => setAsking('end')}>
                {t('splashes.end', 'End it now')}
              </Button>
            )}
            {splash.status === 'draft' && !dirty && (
              <Button onClick={() => setAsking('publish')} data-testid="splash-publish">
                {t('splashes.publish', 'Publish')}
              </Button>
            )}
          </div>
        }
      />

      {problem !== null && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}

      {splash.status !== 'draft' && (
        <div className="space-y-2">
          <KpiStrip
            className="grid-cols-2 @min-[40rem]:grid-cols-4"
            items={[
              { label: t('splashes.col.shown', 'Shown to'), value: String(splash.numbers.shown) },
              { label: t('splashes.col.opened', 'Opened'), value: String(splash.numbers.opened) },
              { label: t('splashes.col.dismissed', 'Dismissed'), value: String(splash.numbers.dismissed) },
              { label: t('splashes.col.later', 'Later'), value: String(splash.numbers.later) },
            ]}
          />
          <p className="text-xs text-muted-foreground">{t('splashes.numbers.hint', 'People, not times. Nobody can see who.')}</p>
        </div>
      )}

      <div className="grid items-start gap-8 @min-[44rem]:grid-cols-[minmax(0,1fr)_minmax(0,20rem)] @min-[60rem]:grid-cols-[minmax(0,1fr)_minmax(0,26rem)]">
        <div className="@container grid min-w-0 gap-5">
          {operator && <KindChoice splash={now} wrong={wrong} disabled={ended} onChange={update} />}
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div className="grid gap-1.5">
              <span className="text-sm font-medium">{t('splashes.writeIn', 'Write in')}</span>
              <ViewToggle
                showLabels
                label={t('splashes.writeIn', 'Write in')}
                value={language}
                onChange={setLanguage}
                options={[
                  { value: 'en', label: 'English' },
                  { value: 'ar', label: 'العربية' },
                ]}
              />
            </div>
            <Button variant="outline" className="@min-[44rem]/page:hidden" onClick={() => setPreviewing(true)}>
              {t('splashes.preview', 'Preview')}
            </Button>
          </div>
          {started('en') !== started('ar') && (
            <p className="text-sm text-muted-foreground">
              {started('en')
                ? t('splashes.only.en', 'Only written in English. People who read Arabic will see it in English.')
                : t('splashes.only.ar', 'Only written in Arabic. People who read English will see it in Arabic.')}
            </p>
          )}

          {textField('heading', t('splashes.field.heading', 'Heading'))}
          {textField('body', t('splashes.field.body', 'Text'))}

          <Field
            id="splash-picture"
            group
            label={t('splashes.field.picture', 'Picture')}
            error={wrong.picture ?? wrong.file}
            hint={t(
              'splashes.field.pictureHint',
              'PNG, JPEG or WebP, up to 5 MB. Best at 1200 × 900, without words in it. Nothing confidential: its address opens without signing in.'
            )}
          >
            <div className="flex flex-wrap items-center gap-3">
              {now.picture_url !== null && (
                // eslint-disable-next-line @next/next/no-img-element -- an uploaded picture, served as it is
                <img src={now.picture_url} alt="" className="h-20 w-28 rounded-control border border-border object-cover" />
              )}
              <input
                ref={file}
                type="file"
                accept="image/png,image/jpeg,image/webp"
                className="sr-only"
                tabIndex={-1}
                aria-hidden="true"
                data-testid="splash-file"
                onChange={(event) => {
                  void send(event.target.files?.[0]);
                  event.target.value = '';
                }}
              />
              <Button
                variant="outline"
                loading={sending}
                disabled={ended}
                aria-describedby="splash-picture-hint"
                onClick={() => file.current?.click()}
              >
                <Icon name="image" size={16} />
                {now.picture_url === null ? t('splashes.picture.choose', 'Choose a picture') : t('splashes.picture.change', 'Change the picture')}
              </Button>
            </div>
          </Field>
          {textField(
            'alt',
            t('splashes.field.alt', 'What the picture shows'),
            t('splashes.field.altHint', 'Read aloud to people who can’t see it. Needed to publish.')
          )}

          <div className="grid gap-5 @min-[32rem]:grid-cols-2">
            {textField('button', t('splashes.field.button', 'Button'))}
            <Field
              id="splash-link"
              label={t('splashes.field.link', 'The button opens')}
              error={wrong.link}
              hint={
                host !== null
                  ? t('splashes.field.linkOutside', 'Opens {host} in a new tab. The card says so.', { host: `\u2068${host}\u2069` })
                  : t('splashes.field.linkHint', 'A page in {product}, such as /calendar, or an https address.')
              }
            >
              <Input
                id="splash-link"
                dir="ltr"
                inputMode="url"
                value={now.link}
                disabled={ended}
                aria-invalid={wrong.link !== undefined}
                aria-describedby="splash-link-hint"
                onChange={(event) => update({ link: event.target.value })}
              />
            </Field>
            <Choice
              id="splash-reach"
              label={t('splashes.col.who', 'Who sees it')}
              value={now.reach}
              disabled={ended}
              onChange={(reach) => update({ reach })}
              options={
                operator
                  ? [
                      ['all', t('splashes.who.everywhere', 'All staff of every workspace')],
                      ['admins', t('splashes.who.admins', 'People who run each workspace')],
                    ]
                  : [
                      ['all', t('splashes.who.all', 'All staff')],
                      ['roles', t('splashes.who.roles', 'Some roles')],
                    ]
              }
            />
            <Choice
              id="splash-place"
              label={t('splashes.place', 'When several are waiting')}
              value={now.place}
              disabled={ended}
              onChange={(place) => update({ place })}
              options={[
                ['first', t('splashes.place.first', 'This one first')],
                ['usual', t('splashes.place.usual', 'Usual place')],
                ['last', t('splashes.place.last', 'This one last')],
              ]}
            />
          </div>
          {now.reach === 'roles' && (
            <fieldset className="grid gap-1 rounded-card border border-border bg-card p-4" aria-describedby={wrong.role_ids ? 'splash-roles-error' : undefined}>
              <legend className="px-1 text-sm font-medium">{t('splashes.roles', 'Roles')}</legend>
              {settings.roles.map((role) => (
                <label key={role.id} className="flex min-h-10 items-center gap-3 text-sm">
                  <Checkbox
                    checked={now.role_ids.includes(role.id)}
                    disabled={ended}
                    onCheckedChange={(on) => update({ role_ids: on === true ? [...now.role_ids, role.id] : now.role_ids.filter((x) => x !== role.id) })}
                  />
                  <bdi>{role.name}</bdi>
                </label>
              ))}
              {wrong.role_ids && (
                <p id="splash-roles-error" className="text-xs text-error-text">
                  {wrong.role_ids}
                </p>
              )}
            </fieldset>
          )}
          <div className="grid gap-5 @min-[32rem]:grid-cols-2">
            {day('starts_on', t('splashes.day.from', 'First day'), t('splashes.day.fromHint', 'As soon as it is published, when empty.'))}
            {day('ends_on', t('splashes.day.until', 'Last day'), t('splashes.day.untilHint', 'Until you end it, when empty.'))}
          </div>
        </div>

        <section aria-label={t('splashes.preview', 'Preview')} className="sticky top-(--shell-top) hidden min-w-0 pt-2 @min-[44rem]:block">
          {preview('computer')}
        </section>
      </div>

      <SaveBar
        dirty={dirty}
        summary={
          splash.status === 'published'
            ? t('splashes.savePublished', 'People who dismissed it don’t see changes.')
            : t('splashes.saveDraft', 'You have changes that aren’t saved.')
        }
        discardLabel={t('splashes.discard', 'Discard')}
        saveLabel={t('splashes.save', 'Save changes')}
        saving={saving}
        onDiscard={() => {
          setDraft({});
          setWrong({});
          setProblem(null);
        }}
        onSave={save}
      />

      <Dialog open={previewing} onOpenChange={setPreviewing}>
        <DialogContent closeLabel={t('splashes.close', 'Close')} aria-describedby={undefined}>
          <DialogHeader>
            <DialogTitle>{t('splashes.preview', 'Preview')}</DialogTitle>
          </DialogHeader>
          {preview('phone')}
        </DialogContent>
      </Dialog>

      <ConfirmAction
        open={asking === 'publish'}
        onOpenChange={(open) => setAsking(open ? 'publish' : null)}
        variant="default"
        title={t('splashes.publishAsk', 'Publish this splash screen?')}
        description={[
          t('splashes.publishWhat', 'Seen by: {who}. Each person sees it at their next sign-in, until they dismiss it. You can end it at any time.', { who }),
          reaches,
        ]
          .filter(Boolean)
          .join(' ')}
        confirmLabel={t('splashes.publish', 'Publish')}
        cancelLabel={t('splashes.cancel', 'Cancel')}
        onConfirm={() => act('publish')}
      />
      <ConfirmAction
        open={asking === 'end'}
        onOpenChange={(open) => setAsking(open ? 'end' : null)}
        title={t('splashes.endAsk', 'End this splash screen now?')}
        description={t('splashes.endWhat', 'Nobody sees it any more. You can’t publish it again, but you can copy it to a new draft.')}
        confirmLabel={t('splashes.end', 'End it now')}
        cancelLabel={t('splashes.cancel', 'Cancel')}
        onConfirm={() => act('end')}
      />
      <ConfirmAction
        open={asking === 'delete'}
        onOpenChange={(open) => setAsking(open ? 'delete' : null)}
        title={t('splashes.deleteAsk', 'Delete this splash screen?')}
        description={t('splashes.deleteWhat', 'Its words, picture and numbers are removed for good.')}
        confirmLabel={t('splashes.delete', 'Delete')}
        cancelLabel={t('splashes.cancel', 'Cancel')}
        onConfirm={remove}
      />
    </div>
  );
}
