'use client';

/**
 * Filling a PUBLISHED form as a signed-in member.
 *
 * WHY THERE ARE TWO FILL PAGES. A published form is not necessarily a public
 * one. Opening a form to the world is a deliberate, separate act — so a form
 * that is merely published needs an address its own people can use, and that
 * address is this one. `/f/{slug}` is the other case: a link deliberately
 * handed to somebody with no account.
 *
 * WHAT DIFFERS BESIDES WHO MAY OPEN IT. Prefill. A signed-in member's saved
 * details resolve here and seed the answers, which is exactly what must NOT
 * happen anonymously — so the two pages call different endpoints rather than
 * one endpoint behaving differently depending on who asked. Any field the
 * server could not resolve a prefill for is reported rather than silently left
 * blank, because "we tried to fill this and could not" and "this was never
 * meant to be filled" look identical once the box is empty.
 *
 * WHIT-920: `?edit={submission}` changes a submission that was sent back to
 * this person and sends it again (`PUT /api/v1/me/form-submissions/{id}`), and
 * `?from={submission}` starts a new one with the answers of an earlier one (a
 * submission that was not approved). Both seed the answers from the person's
 * own submission. What they change in a returned one is kept until they send it
 * (WHIT-2110); a new one started from an earlier one keeps no draft.
 */

import { use, useEffect, useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Icon } from '@whity/ui/icon';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { useUsualAnswer, type FormBannerValue } from '@whity/features/forms';
import { Button } from '@whity/ui/button';
import { useDirection } from '@/lib/direction-context';
import { api } from '@/lib/api/client';
import { fetchAllPagesTyped } from '@/lib/api/fetch-all-pages';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useTranslation } from '@whity/features/i18n';
import { useLocalizedUnits, type UnitNames } from '@/hooks/useLocalizedUnits';
import { useDateDisplay } from '@whity/features/datetime';
import {
  type Answer, type KnownFiles, type LocalizedText, type ReferenceOption, type UploadedFileRef
} from '@/components/forms/form-fields';
import type { TableRow } from '@/components/forms/form-field-kinds';
import { FormFill, formContentLanguage, type FillableField, type FormSectionSpec } from '@/components/forms/form-fill';
import { FormHeading } from '@/components/forms/form-heading';
import { MY_SUBMISSIONS_PATH } from '@/lib/form-return';
import { ContentDirection } from '@whity/ui/content-direction';
import { useRefusalMessage, type RefusalBody } from '@/components/forms/form-refusals';
import { behindReason, DraftUnreadError, useFormDraft } from '@/components/forms/use-form-draft';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { useGuidedTest } from '@/components/forms/use-guided-test';
import type { SuggestedMarks, Suggestions } from '@/components/forms/suggestions';
import { localizedText } from '@whity/ui/localized-text';

/** A unit from `GET /api/ous`, reduced to what the `ou_ref` picker reads. */
type UnitRow = UnitNames & { id: number; ou_type_key?: string | null };

interface RenderedForm {
  form: {
    id: number;
    name: LocalizedText | string | null;
    description: string | null;
    description_i18n?: LocalizedText | [] | null;
    submit_label?: LocalizedText | null;
    /** The heading and picture written for the person filling it in (WHIT-944). */
    title?: LocalizedText | null;
    banner?: FormBannerValue | null;
    status: string;
    /** WHIT-1970: how many working days an answer usually takes; null when the office has not said. */
    usual_answer_days?: number | null;
    public_enabled?: boolean;
    public_url?: string | null;
  };
  fields: FillableField[];
  sections: FormSectionSpec[];
  prefill: Record<string, unknown>;
  unresolved_prefill: Array<{ field_key: string }>;
  accepts_submissions: boolean;
  /** WHIT-1688: the guided way (beta) is offered. */
  guided_mode?: boolean;
  /** WHIT-1707: the server says which version this person gets. */
  guided_test?: boolean;
  /** WHIT-1710: suggested and quick answers in the guided way. */
  suggestions?: Suggestions;
}

/** WHIT-920: the parts of the person's own submission that seed the answers. */
interface OwnSubmission {
  data: Record<string, unknown> | [];
  progress?: { can_resubmit: boolean; notes: Array<{ kind: string; note: string }> } | null;
}

function positiveId(raw: string | null): number | null {
  return raw !== null && /^\d+$/.test(raw) && Number(raw) > 0 ? Number(raw) : null;
}

/** A table answer as its rows hold it: text and ticks, with a person's id as text. */
function rowsFrom(value: unknown[]): TableRow[] {
  return value
    .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null && !Array.isArray(row))
    .map((row) =>
      Object.fromEntries(
        Object.entries(row).flatMap(([column, cell]) =>
          typeof cell === 'string' || typeof cell === 'boolean' ? [[column, cell]] : typeof cell === 'number' ? [[column, String(cell)]] : []
        )
      )
    );
}

/**
 * Earlier answers as the fill page holds them. A signature is left out: whoever signed
 * signs the changed answers again. A file is `true` on an edit, which the server reads
 * as the one already attached, and left out of a new submission.
 */
function answersFrom(data: Record<string, unknown> | [], fileKeys: Set<string>, editing: boolean): Record<string, Answer> {
  const out: Record<string, Answer> = {};
  if (Array.isArray(data)) return out;
  for (const [key, value] of Object.entries(data)) {
    if (fileKeys.has(key)) {
      if (editing && value === true) out[key] = true;
      continue;
    }
    if (typeof value === 'string' || typeof value === 'boolean') out[key] = value;
    else if (typeof value === 'number') out[key] = String(value);
    else if (Array.isArray(value) && value.every((item) => typeof item === 'string')) out[key] = value as string[];
    else if (Array.isArray(value)) out[key] = rowsFrom(value);
  }
  return out;
}

export default function FillFormPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const { dir } = useDirection();
  const preferArabic = dir === 'rtl';
  const t = useTranslation('forms');
  const usual = useUsualAnswer();
  const refusalMessage = useRefusalMessage();
  const { hasPermission, loading: capabilitiesLoading } = useCapabilities();
  const { time, dateTime } = useDateDisplay();
  const guidedTest = useGuidedTest(async (report, keepalive) => {
    const { data, response } = await api.POST('/api/v1/me/forms/{id}/guided-test', {
      params: { path: { id: Number(id) } },
      body: report,
      keepalive,
    });
    if (!response.ok) throw new Error(String(response.status));

    return data?.data?.version ?? null;
  });
  // WHIT-920: which submission seeds the answers, and whether this sends it again.
  const searchParams = useSearchParams();
  // Null outside the app router (a test rendering the page on its own).
  const editId = positiveId(searchParams?.get('edit') ?? null);
  const fromId = editId === null ? positiveId(searchParams?.get('from') ?? null) : null;
  const seedId = editId ?? fromId;
  const draft = useFormDraft(id, editId);
  // A new submission started from an earlier one keeps no draft: it would replace one of this form.
  const keeps = fromId === null;
  const touched = useRef(false);
  // Bumped to read again what another open page saved.
  const [round, setRound] = useState(0);
  // What was asked for each time it came back, the newest last.
  const [changesAsked, setChangesAsked] = useState<string[]>([]);
  // Fail-closed while loading, so nothing is asked until this is known. Latched, because
  // a later refresh of the permissions mustn't refetch the form and reseed the answers.
  const [capabilitiesKnown, setCapabilitiesKnown] = useState(false);
  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- a latch on outside state
    if (!capabilitiesLoading) setCapabilitiesKnown(true);
  }, [capabilitiesLoading]);
  const mayListUnits = hasPermission('ous:read');
  // What the workspace already knows, which Start over goes back to.
  const prefilled = useRef<Record<string, Answer>>({});
  const stepRef = useRef(0);

  const [rendered, setRendered] = useState<RenderedForm | null>(null);
  // Which failure, not its wording: the words are chosen when they are drawn, so a
  // language loading late can't refetch the form and reseed the answers below.
  const [loadError, setLoadError] = useState<'notOpened' | 'loadFailed' | 'notSentBack' | 'draftUnread' | null>(null);
  // They chose to fill it in without the saved answers that could not be read. Nothing is saved then.
  const [withoutSaved, setWithoutSaved] = useState(false);
  const [loading, setLoading] = useState(true);
  const [answers, setAnswers] = useState<Record<string, Answer>>({});
  const [marks, setMarks] = useState<SuggestedMarks>({});
  // The title and description show in full at the form's start only.
  const [atStart, setAtStart] = useState(true);
  const [submitted, setSubmitted] = useState(false);
  const [reference, setReference] = useState<string | null>(null);
  const [unitRows, setUnitRows] = useState<UnitRow[]>([]);
  const localizedUnits = useLocalizedUnits(unitRows);
  // The kind travels with the option so a field constrained to `ou_type` can
  // narrow this one list rather than refetching.
  const units = useMemo<ReferenceOption[]>(
    () => localizedUnits.map((ou) => ({ value: String(ou.id), label: ou.name, type: ou.ou_type_key ?? null })),
    [localizedUnits]
  );
  const [restored, setRestored] = useState(false);
  const [askingToStartOver, setAskingToStartOver] = useState(false);
  // WHIT-1762: when the draft they came back to was last saved.
  const [restoredAt, setRestoredAt] = useState<string | null>(null);
  // Names and sizes of attached files, from the draft and from this visit's uploads.
  const [knownFiles, setKnownFiles] = useState<KnownFiles>({});
  const [startStep, setStartStep] = useState(0);
  // Bumped by Start over, so the steps begin again too.
  const [attempt, setAttempt] = useState(0);
  // Where this person fills it in: `/forms` with `forms:submit`, or `/me/forms` when
  // the form was opened to members and they hold nothing else.
  const [apiBase, setApiBase] = useState('/api/v1/forms');

  // The unit list for any `ou_ref` field. Fetched by the PAGE rather than by the
  // field, because whether this reader may see a list of the tenant's units is a
  // question about the reader, not about the field — and the public page
  // deliberately never asks it.
  const asksForUnit = rendered?.fields.some((field) => field.field_type === 'ou_ref') ?? false;
  useEffect(() => {
    if (!asksForUnit || !mayListUnits) return;
    let cancelled = false;

    api.GET('/api/v1/ous')
      .then(({ data, response }) => {
        if (!response.ok) return;
        const body = (data ?? {}) as {
          data?: Array<Partial<UnitRow>>;
        };
        if (cancelled) return;
        setUnitRows(
          (body.data ?? []).filter((ou): ou is UnitRow =>
            typeof ou.id === 'number' && typeof ou.name === 'string')
        );
      })
      .catch(() => {
        // A missing list leaves the picker empty and the field refusable by the
        // server; it must not take the whole form down with it.
      });

    return () => {
      cancelled = true;
    };
  }, [asksForUnit, mayListUnits]);

  // The people for any person question or person column (WHIT-1162), for a reader
  // who may list the workspace's people. Same reasoning as the units above.
  const mayListPeople = hasPermission('users:read');
  const asksForPerson =
    rendered?.fields.some(
      (field) => field.field_type === 'profile_ref' || (field.validation?.columns ?? []).some((column) => column.type === 'profile_ref')
    ) ?? false;
  const [people, setPeople] = useState<ReferenceOption[]>([]);
  useEffect(() => {
    if (!asksForPerson || !mayListPeople) return;
    let cancelled = false;

    fetchAllPagesTyped<{ id: number; name: string }>((query) => api.GET('/api/v1/users', { params: { query } }))
      .then((result) => {
        if (cancelled) return;
        setPeople(
          result.items
            .filter((person) => typeof person.id === 'number' && typeof person.name === 'string' && person.name !== '')
            .map((person) => ({ value: String(person.id), label: person.name }))
        );
      })
      .catch(() => {
        // As with units: an empty picker, and the server refuses what it must.
      });

    return () => {
      cancelled = true;
    };
  }, [asksForPerson, mayListPeople]);

  useEffect(() => {
    if (!capabilitiesKnown) return;
    let cancelled = false;
    const mayFillAnyForm = hasPermission('forms:submit');

    const renderAt = (base: string) =>
      base === '/api/v1/forms'
        ? api.GET('/api/v1/forms/{id}/render', { params: { path: { id: Number(id) } } })
        : api.GET('/api/v1/me/forms/{id}/render', { params: { path: { id: Number(id) } } });

    // Without `forms:submit` the first address would only refuse them. The fallback
    // stays for somebody whose permission changed after this page learned it.
    renderAt(mayFillAnyForm ? '/api/v1/forms' : '/api/v1/me/forms')
      .then(async (firstResult) => {
        const first = firstResult.response;
        let result = firstResult;
        if (mayFillAnyForm && first.status === 403) {
          result = await renderAt('/api/v1/me/forms');
        }
        const response = result.response;
        if (!cancelled && response.ok && (!mayFillAnyForm || first.status === 403)) {
          setApiBase('/api/v1/me/forms');
        }
        const body = ((result.data ?? result.error ?? {}) as unknown) as { data?: RenderedForm; error?: string };
        if (cancelled) return;
        if (!response.ok || !body.data) {
          // Only a 404 or a permission refusal reaches here, and neither says
          // more than this to the person looking at it.
          setLoadError('notOpened');

          return;
        }

        // Seed from the server's resolved prefill. Only strings are seeded: a
        // prefill that arrived as some other shape is a mismatch between the
        // source and the field, and guessing a coercion would put a value in
        // front of somebody as though they had entered it.
        const seed: Record<string, Answer> = {};
        // On an edit, the files already on the submission.
        const attached: Record<string, Answer> = {};
        for (const [key, value] of Object.entries(body.data.prefill ?? {})) {
          if (typeof value === 'string' && value !== '') seed[key] = value;
        }

        // WHIT-920: the person's own earlier answers, over the prefill. A file is
        // not carried: a new submission attaches its own, and an edit keeps the
        // one already attached unless a new one is given.
        if (seedId !== null) {
          const ownResult = await api.GET('/api/v1/me/form-submissions/{id}', { params: { path: { id: Number(seedId) } } });
          const own = ownResult.response;
          const ownBody = ((ownResult.data ?? ownResult.error ?? {}) as unknown) as { data?: OwnSubmission };
          if (cancelled) return;
          if (!own.ok || ownBody.data === undefined || (editId !== null && ownBody.data.progress?.can_resubmit !== true)) {
            setLoadError(editId !== null ? 'notSentBack' : 'notOpened');
            return;
          }
          const fileKeys = new Set(body.data.fields.filter((f) => f.field_type === 'file').map((f) => f.field_key));
          const earlier = answersFrom(ownBody.data.data, fileKeys, editId !== null);
          Object.assign(seed, earlier);
          for (const [key, value] of Object.entries(earlier)) if (value === true && fileKeys.has(key)) attached[key] = true;
          const asked = (ownBody.data.progress?.notes ?? []).filter((note) => note.kind === 'sent_back');
          setChangesAsked(asked.map((note) => note.note));
        }

        prefilled.current = seed;
        // Prefill first, then whatever was already typed — a draft is a
        // later statement of intent than a default, so it wins.
        const accepts = body.data.accepts_submissions;
        const [saved] = await Promise.all([
          accepts && keeps && !withoutSaved ? draft.load() : null,
          accepts && round === 0 && body.data.guided_test === true ? guidedTest.ask(seedId !== null) : null,
        ]);
        if (cancelled) return;
        // Changes are kept whole, so an answer they emptied stays empty. A new form's draft
        // goes over the prefill.
        setAnswers(saved !== null && editId !== null ? { ...attached, ...saved.answers } : { ...seed, ...(saved?.answers ?? {}) });
        touched.current = false;
        if (round > 0) setAttempt((current) => current + 1);
        setMarks(saved?.marks ?? {});
        setKnownFiles(saved?.files ?? {});
        setRestored(saved !== null);
        setRestoredAt(saved?.savedAt ?? null);
        stepRef.current = saved?.step ?? 0;
        setStartStep(stepRef.current);
        setRendered(body.data);
      })
      .catch((error: unknown) => {
        if (!cancelled) setLoadError(error instanceof DraftUnreadError ? 'draftUnread' : 'loadFailed');
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
    // `draft` and `hasPermission` change identity freely. Only the form, and learning the
    // permissions, are reasons to load it again.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id, capabilitiesKnown, round]);

  // Keep the draft current, but only once they have changed something: opening a form
  // isn't starting one. File answers go in too (WHIT-1684): an upload is spent only when
  // a submission claims it, the server keeps only this person's unsent uploads on this
  // form, and the daily sweep leaves alone the files a draft still names.
  function keepDraft(next: Record<string, Answer>, step: number, nextMarks: SuggestedMarks) {
    if (!keeps) return;
    draft.schedule(next, step, nextMarks);
  }

  function changeAnswers(next: Record<string, Answer>, nextMarks: SuggestedMarks, byPerson: boolean) {
    if (byPerson) guidedTest.answered();
    touched.current = true;
    setAnswers(next);
    setMarks(nextMarks);
    keepDraft(next, stepRef.current, nextMarks);
  }

  function changeStep(step: number) {
    stepRef.current = step;
    // Only reading a returned submission changes nothing in it.
    if (editId === null || touched.current) keepDraft(answers, step, marks);
  }

  function startOver() {
    setAskingToStartOver(false);
    void draft.discard();
    setAnswers(prefilled.current);
    setMarks({});
    setKnownFiles({});
    setRestored(false);
    setRestoredAt(null);
    stepRef.current = 0;
    setStartStep(0);
    setAttempt((current) => current + 1);
  }

  /** What the other open page saved, in place of what is here. */
  function showOther() {
    draft.takeTheirs();
    setRound((current) => current + 1);
  }

  /** Reads the saved answers again, or goes on without them. */
  function openAgain(without: boolean) {
    setWithoutSaved(without);
    setLoadError(null);
    setLoading(true);
    setRound((current) => current + 1);
  }

  function labelOf(fieldKey: string): string {
    const field = rendered?.fields.find((candidate) => candidate.field_key === fieldKey);

    return (field !== undefined ? localizedText(field.label, preferArabic ? 'ar' : 'en') : '') || fieldKey;
  }

  /**
   * Upload one file and hand back the reference the `file` answer will carry.
   *
   * MULTIPART via FormData, and the `Content-Type` header is deliberately NOT
   * set: the browser has to write it itself so it can include the boundary it
   * generated. Setting it by hand produces a body no parser can read, with a
   * header that says it should be readable.
   *
   * `X-Requested-With` because this call carries the session cookie, and
   * CsrfGuard requires the custom header on any state-changing request with an
   * ambient credential. A cross-site page cannot set it without a preflight the
   * origin allowlist refuses.
   *
   * THROWS the refusal in the reader's language. The server is the only party that
   * knows the size ceiling and the accepted kinds, and it sends them as a reason
   * and numbers for {@link useRefusalMessage} to word.
   */
  async function uploadAttachment(file: File): Promise<UploadedFileRef> {
    const body = new FormData();
    body.append('file', file);

    const upload = {
      params: { path: { id: Number(id) } },
      body,
      bodySerializer: (b: unknown) => b as FormData,
    } as never;
    const { data: uploaded, error: uploadError, response } =
      apiBase === '/api/v1/forms'
        ? await api.POST('/api/v1/forms/{id}/uploads', upload)
        : await api.POST('/api/v1/me/forms/{id}/uploads', upload);
    const payload = ((uploaded ?? uploadError ?? {}) as unknown) as RefusalBody & { data?: UploadedFileRef };
    if (!response.ok || payload.data === undefined) {
      throw new Error(
        refusalMessage(payload, labelOf, t('field.uploadFailed', 'That file could not be uploaded. Please try again.'))
      );
    }

    const stored = payload.data;
    setKnownFiles((known) => ({ ...known, [stored.reference]: { filename: stored.filename, byte_size: stored.byte_size } }));

    return stored;
  }

  /** Resolves with a refusal, or null once the server has the answers. */
  async function submitAnswers(toSend: Record<string, Answer>, suggested?: { kept: number; changed: number }): Promise<RefusalBody | null> {
    // No save may land after this and bring the draft back. The server drops the draft
    // as it takes the answers.
    await Promise.all([draft.pause(), guidedTest.beforeSubmit(suggested)]);
    // WHIT-920: an edit sends the sent-back submission again rather than a new one.
    // The client sends the CSRF header (`X-Requested-With`) a cookie-authenticated write needs.
    const payload = { body: { data: toSend, ...(editId !== null ? draft.place() : {}) } as never };
    const sent =
      editId !== null
        ? await api.PUT('/api/v1/me/form-submissions/{id}', { params: { path: { id: Number(editId) } }, ...payload })
        : apiBase === '/api/v1/forms'
          ? await api.POST('/api/v1/forms/{id}/submissions', { params: { path: { id: Number(id) } }, ...payload })
          : await api.POST('/api/v1/me/forms/{id}/submissions', { params: { path: { id: Number(id) } }, ...payload });
    const response = sent.response;
    const body = ((sent.data ?? sent.error ?? {}) as unknown) as RefusalBody & { data?: { reference?: string | null } };
    if (!response.ok) {
      const why = editId === null ? null : behindReason(response.status, body);
      if (why !== null) draft.setBehind(why);
      draft.resume();

      return body;
    }

    setReference(body.data?.reference ?? null);
    draft.forget();
    guidedTest.finished();
    setSubmitted(true);

    return null;
  }

  if (loading) {
    return (
      <Card>
        <CardContent className="py-10 text-center text-sm text-muted-foreground">{t('fill.loading', 'Loading…')}</CardContent>
      </Card>
    );
  }

  if (loadError === 'draftUnread') {
    return (
      <Card>
        <CardHeader role="alert">
          <CardTitle>{t('fill.draftUnread.title', 'Your saved answers could not be opened')}</CardTitle>
          <CardDescription>
            {t('fill.draftUnread', 'If you started this form before, your answers are safe. Try again in a moment. You can also fill it in without them, but then nothing is saved until you send it.')}
          </CardDescription>
          <div className="flex flex-wrap gap-2 pt-2">
            <Button type="button" onClick={() => openAgain(false)}>{t('fill.draftUnread.retry', 'Try again')}</Button>
            <Button type="button" variant="outline" onClick={() => openAgain(true)}>{t('fill.draftUnread.without', 'Fill it in without them')}</Button>
          </div>
        </CardHeader>
      </Card>
    );
  }

  if (loadError !== null || rendered === null) {
    return (
      <Card>
        <CardHeader>
          <CardTitle>{t('fill.notAvailable', 'This form is not available')}</CardTitle>
          <CardDescription>
            {loadError === 'loadFailed'
              ? t('fill.loadFailed', 'This form could not be loaded. Check your connection and try again.')
              : loadError === 'notSentBack'
                ? t('fill.notSentBack', 'This submission is not waiting for your changes, so it cannot be edited now.')
                : t('fill.notOpened', 'This form could not be opened.')}
          </CardDescription>
        </CardHeader>
      </Card>
    );
  }

  const title =
    localizedText(rendered.form.title ?? null, preferArabic ? 'ar' : 'en') || localizedText(rendered.form.name, preferArabic ? 'ar' : 'en') || t('fill.untitled', 'Form');
  const translatedDescription = Array.isArray(rendered.form.description_i18n) ? null : rendered.form.description_i18n;
  const description = localizedText(translatedDescription, preferArabic ? 'ar' : 'en') || rendered.form.description;
  const submitLabel = localizedText(rendered.form.submit_label, preferArabic ? 'ar' : 'en') || t('fill.send', 'Send');
  // WHIT-1379: the form reads in its own language's direction; the page around it keeps the interface's.
  const lastSaved = dateTime(draft.savedAt ?? restoredAt);
  const content = formContentLanguage(rendered.form, rendered.fields, rendered.sections ?? [], preferArabic);

  if (submitted) {
    return (
      <Card>
        <CardHeader>
          <CardTitle>{editId !== null ? t('fill.resentTitle', 'Sent again') : t('fill.sentMemberTitle', 'Submitted')}</CardTitle>
          <CardDescription>
            {editId !== null
              ? t('fill.resent', 'Your changes to {title} were sent. It appears under your own submissions.', { title })
              : t('fill.sentMember', '{title} was recorded. It appears under your own submissions.', { title })}
          </CardDescription>
          {reference !== null && (
            <p className="text-sm font-medium">{t('fill.reference', 'Your reference: {reference}', { reference })}</p>
          )}
          {editId === null && usual(rendered.form.usual_answer_days) !== null && <p className="text-sm">{usual(rendered.form.usual_answer_days)}</p>}
          <div className="pt-2">
            <Button asChild variant="outline">
              <Link href="/admin/x/my-form-submissions">{t('fill.viewSubmissions', 'View your submissions')}</Link>
            </Button>
          </div>
        </CardHeader>
      </Card>
    );
  }

  return (
    <div className="mx-auto w-full max-w-2xl space-y-4">
      {/* Clipped, not hidden: a hidden edge would stop the form's bars from sticking. */}
      <Card className="overflow-clip">
        <FormHeading atStart={atStart} title={title} description={description} banner={rendered.form.banner} content={content} />

        <CardContent>
          {!rendered.accepts_submissions ? (
            <p className="py-6 text-sm text-muted-foreground">
              {t('fill.notAcceptingMember', 'This form is not accepting responses. Only a published form can be filled in.')}
            </p>
          ) : (
            <div className="space-y-6">
              {seedId !== null && (
                <div className="space-y-1 rounded-xl border border-border/60 bg-card p-3 text-sm shadow-2xs">
                  <p>
                    {editId !== null
                      ? `${t('fill.editing', 'You are changing a submission that was sent back to you. Files you attached stay unless you attach new ones.')} ${t('fill.editing.saved', 'Your changes are saved as you go. Nobody else sees them until you send.')}`
                      : t('fill.startingFrom', 'Your earlier answers are filled in. Change what you need and send it as a new submission.')}
                  </p>
                  {changesAsked.length > 0 && (
                    <>
                      <h2 className="pt-2 font-semibold">{t('fill.whatToChange', 'What to change')}</h2>
                      <p dir="auto" className="break-words whitespace-pre-line">{changesAsked[changesAsked.length - 1]}</p>
                    </>
                  )}
                  {changesAsked.length > 1 && (
                    <details className="pt-2">
                      <summary className="cursor-pointer text-muted-foreground max-sm:py-3">{t('fill.whatWasAsked', 'What was asked before')}</summary>
                      {changesAsked.slice(0, -1).reverse().map((note, n) => (
                        <p key={n} dir="auto" className="pt-2 break-words whitespace-pre-line">{note}</p>
                      ))}
                    </details>
                  )}
                </div>
              )}
              {restored && (
                <div className="flex items-center justify-between gap-3 rounded-xl border border-border/60 bg-card p-3 text-sm shadow-2xs">
                  <span className="text-muted-foreground">
                    {editId !== null
                      ? t('fill.changesRestored', 'Your changes from before are back. They are not sent yet.')
                      : t('fill.draftRestored', 'You started this earlier. Your answers are back, so you can carry on.')}
                    {lastSaved !== null && ` ${t('fill.lastSaved', 'Last saved: {when}.', { when: lastSaved })}`}
                  </span>
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={() => setAskingToStartOver(true)}
                  >
                    {editId !== null ? t('fill.backToSent', 'Go back to what I sent') : t('fill.startOver', 'Start over')}
                  </Button>
                  {/* WHIT-2070: it removes answers and files for good, so it asks, as Delete draft does. */}
                  <ConfirmAction
                    open={askingToStartOver}
                    onOpenChange={setAskingToStartOver}
                    title={editId !== null ? t('fill.backToSent.title', 'Go back to what you sent?') : t('fill.startOver.title', 'Start this form over?')}
                    description={
                      editId !== null
                        ? t('fill.backToSent.body', 'The changes and files you have not sent are removed. This can’t be undone.')
                        : t('fill.startOver.body', 'The answers and files you have not sent are removed. This can’t be undone.')
                    }
                    confirmLabel={editId !== null ? t('fill.backToSent.confirm', 'Go back') : t('fill.startOver', 'Start over')}
                    cancelLabel={editId !== null ? t('fill.backToSent.keep', 'Keep my changes') : t('fill.startOver.keep', 'Keep my answers')}
                    onConfirm={startOver}
                  />
                </div>
              )}

              {rendered.unresolved_prefill.length > 0 && (
                <p className="text-xs text-muted-foreground">
                  {t(
                    'fill.unresolvedPrefill',
                    'Some questions could not be filled in from your saved details ({fields}). Please complete them yourself.',
                    { fields: rendered.unresolved_prefill.map((entry) => labelOf(entry.field_key)).join(', ') }
                  )}
                </p>
              )}

              <ContentDirection content={content}>
                <FormFill
                  key={attempt}
                  fields={rendered.fields}
                  sections={rendered.sections ?? []}
                  answers={answers}
                  onAnswersChange={changeAnswers}
                  // An earlier submission's answers are the person's own: nothing is suggested over them.
                  suggestions={seedId === null ? rendered.suggestions : undefined}
                  suggestedMarks={marks}
                  preferArabic={preferArabic}
                  references={{ ou_ref: units, profile_ref: people }}
                  upload={uploadAttachment}
                  knownFiles={knownFiles}
                  onAtStart={setAtStart}
                  leave={{ href: MY_SUBMISSIONS_PATH, saved: keeps && !withoutSaved && draft.behind === null && !draft.failed }}
                  guidedAvailable={rendered.guided_mode === true}
                  version={guidedTest.version}
                  onVersionChange={guidedTest.switched}
                  onPlaceChange={guidedTest.placed}
                  resuming={restored}
                  submitLabel={submitLabel}
                  submit={submitAnswers}
                  initialStep={startStep}
                  onStepChange={changeStep}
                  comeBack={
                    seedId === null && !withoutSaved && !draft.failed ? (
                      <>
                        {t('fill.comeBack', 'You don’t have to finish now. Your answers are saved as you go, and you can come back to this step another day.')}
                        {lastSaved !== null && ` ${t('fill.lastSaved', 'Last saved: {when}.', { when: lastSaved })}`}
                      </>
                    ) : undefined
                  }
                  footer={
                    draft.behind === 'not_sent_back' ? (
                      <p role="alert">{t('fill.behind.sent', 'This was sent again or withdrawn on another page. What you change here is not saved.')}</p>
                    ) : draft.behind !== null ? (
                      <div role="alert" className="space-y-2 rounded-xl border border-border bg-card p-3 text-foreground">
                        <p>{t('fill.behind', 'You also changed this on another page or device. What you change here is not saved until you choose.')}</p>
                        <div className="flex flex-wrap gap-2">
                          <Button type="button" variant="outline" onClick={showOther}>
                            {t('fill.behind.theirs', 'Show the other changes')}
                          </Button>
                          <Button type="button" variant="outline" onClick={() => void draft.keepMine()}>
                            {t('fill.behind.mine', 'Keep what is on this page')}
                          </Button>
                        </div>
                      </div>
                    ) : withoutSaved ? (
                      t('fill.draftUnread.notSaved', 'What you write here is not saved until you send it.')
                    ) : draft.failed && draft.retrying ? (
                      t('fill.draftRetrying', 'Your last changes could not be saved yet. We keep trying, so leave this page open.')
                    ) : draft.failed ? (
                      editId !== null
                        ? t('fill.changesFailed', 'Your changes could not be saved. Keep this page open. You can still send them.')
                        : t('fill.draftFailed', 'Your draft could not be saved. You can still send the form.')
                    ) : draft.savedAt !== null ? (
                      <span className="inline-flex items-center gap-1.5">
                        <Icon name="check" size={16} />
                        {editId !== null
                          ? t('fill.changesSaved', 'Saved at {time}', { time: time(draft.savedAt) ?? '' })
                          : t('fill.draftSaved', 'Draft saved at {time}', { time: time(draft.savedAt) ?? '' })}
                      </span>
                    ) : undefined
                  }
                />
              </ContentDirection>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
