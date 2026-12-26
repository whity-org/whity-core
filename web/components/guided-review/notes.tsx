'use client';

/**
 * Notes beside the answers (WHIT-1862): the reader's own, saved while they
 * write and shown to nobody else until they send them.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { EasyButton, EasyProblem, EasyText } from '@/components/easy/easy-parts';
import { api } from '@/lib/api/client';

/** The server's own limit: `ReviewNotes::MAX`. */
const MAX_NOTE = 4000;
/** Long enough not to save every letter, short enough that nobody leaves before it. */
const PAUSE_MS = 700;

type Saving = 'saving' | 'saved' | 'failed';

export interface ReviewNotes {
  /** By question. Null while they are read, and for somebody who writes none here. */
  notes: Record<string, string> | null;
  saving: Record<string, Saving>;
  change: (field: string, text: string) => void;
  /** Saves what was typed since, without waiting for the pause. */
  flush: () => void;
}

export function useReviewNotes(routeId: number, wanted: boolean): ReviewNotes {
  const [notes, setNotes] = useState<Record<string, string> | null>(null);
  const [saving, setSaving] = useState<Record<string, Saving>>({});
  // What was typed and not sent yet, and the last write of each question: they never overtake each other.
  const waiting = useRef(new Map<string, { text: string; timer: ReturnType<typeof setTimeout> }>());
  const last = useRef(new Map<string, Promise<void>>());

  useEffect(() => {
    let gone = false;
    if (!wanted) return;
    void (async () => {
      try {
        const { data, response } = await api.GET('/api/v1/routes/{routeId}/notes', { params: { path: { routeId } } });
        if (!gone && response.ok) setNotes((data?.data.notes as Record<string, string> | undefined) ?? {});
      } catch {
        // Reading goes on without them; the ordinary page has a note of its own.
      }
    })();
    return () => {
      gone = true;
    };
  }, [routeId, wanted]);

  const save = useCallback(
    (field: string) => {
      const typed = waiting.current.get(field);
      if (typed === undefined) return;
      clearTimeout(typed.timer);
      waiting.current.delete(field);
      setSaving((now) => ({ ...now, [field]: 'saving' }));
      const before = last.current.get(field) ?? Promise.resolve();
      last.current.set(
        field,
        before.then(async () => {
          let saved = false;
          try {
            saved = (await api.PUT('/api/v1/routes/{routeId}/notes', { params: { path: { routeId } }, body: { field, text: typed.text }, keepalive: true })).response.ok;
          } catch {
            // Said beside the note, which stays on the page.
          }
          // Typed again since: that save says how it went.
          if (!waiting.current.has(field)) setSaving((now) => ({ ...now, [field]: saved ? 'saved' : 'failed' }));
        }),
      );
    },
    [routeId],
  );
  const flush = useCallback(() => [...waiting.current.keys()].forEach(save), [save]);
  const change = useCallback(
    (field: string, text: string) => {
      setNotes((now) => ({ ...now, [field]: text }));
      const typed = waiting.current.get(field);
      if (typed !== undefined) clearTimeout(typed.timer);
      waiting.current.set(field, { text, timer: setTimeout(() => save(field), PAUSE_MS) });
    },
    [save],
  );

  useEffect(() => {
    window.addEventListener('pagehide', flush);
    return () => {
      window.removeEventListener('pagehide', flush);
      flush();
    };
  }, [flush]);

  return { notes: wanted ? notes : null, saving, change, flush };
}

/** The note on one answer: a button until there is one, or somebody wants to write it. */
export function NoteBeside({ field, question, state }: { field: string; question: string; state: ReviewNotes }) {
  const t = useTranslation('documents');
  // The page's own words, beside an answer in the application's language.
  const language = useFormattingLocale() === 'ar' ? 'ar' : 'en';
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);
  const text = state.notes?.[field] ?? '';
  const saving = state.saving[field];
  const shown = open || text !== '' || saving === 'failed';

  useEffect(() => {
    if (open) box.current?.querySelector('textarea')?.focus();
  }, [open]);

  if (state.notes === null) return null;
  return (
    <div ref={box} role="group" aria-label={question} lang={language} dir={language === 'ar' ? 'rtl' : 'ltr'} className="grid content-start gap-2" onFocus={() => text !== '' && setOpen(true)} onBlur={state.flush}>
      {shown ? (
        <>
          <EasyText label={t('easyReview.note', 'Your note')} value={text} onChange={(value) => state.change(field, value)} maxLength={MAX_NOTE} rows={3} />
          {saving === 'failed' ? (
            <>
              <EasyProblem>{t('easyReview.note.failed', 'This note is not saved. Check the internet connection.')}</EasyProblem>
              <EasyButton label={t('subject.retry', 'Try again')} onClick={() => (state.change(field, text), state.flush())} />
            </>
          ) : (
            <p role="status" className="text-sm text-muted-foreground">
              {saving === 'saved' ? t('easyReview.note.saved', 'Saved. Only you see it.') : saving === 'saving' ? t('easyReview.note.saving', 'Saving…') : t('easyReview.note.mine', 'Only you see it.')}
            </p>
          )}
        </>
      ) : (
        <div>
          <EasyButton icon="edit" label={t('easyReview.note.write', 'Write a note')} onClick={() => setOpen(true)} />
        </div>
      )}
    </div>
  );
}
