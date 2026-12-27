'use client';

/**
 * Notes under the answers (WHIT-1862): the reader's own, saved while they
 * write and shown to nobody else until they send them.
 */
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { EasyButton, EasyProblem } from '@/components/easy/easy-parts';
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
  /** The same, and done once all of it is saved. */
  settled: () => Promise<void>;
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
  const settled = useCallback(async () => {
    flush();
    await Promise.all(last.current.values());
  }, [flush]);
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

  return { notes: wanted ? notes : null, saving, change, flush, settled };
}

/** Who reads a note, said under it. */
export interface NoteWords {
  saved: string;
  before: string;
}

/** The yellow card every note stands in. */
export const NOTE_CARD = 'grid gap-2 rounded-card border border-warning bg-warning-tint p-4 text-base';

/** The reader's own note on one answer. */
export function OwnNote({ field, state, words, focus }: { field: string; state: ReviewNotes; words: NoteWords; focus: boolean }) {
  const t = useTranslation('documents');
  // The page's own words, under an answer in the application's language.
  const language = useFormattingLocale() === 'ar' ? 'ar' : 'en';
  const id = useId();
  const box = useRef<HTMLTextAreaElement>(null);
  const text = state.notes?.[field] ?? '';
  const saving = state.saving[field];

  useEffect(() => {
    if (focus) box.current?.focus();
  }, [focus]);

  return (
    <div lang={language} dir={language === 'ar' ? 'rtl' : 'ltr'} data-slot="own-note" className={NOTE_CARD} onBlur={state.flush}>
      <label htmlFor={id} className="font-semibold">
        {t('easyReview.note', 'Your note')}
      </label>
      <textarea
        ref={box}
        id={id}
        rows={Math.min(8, Math.max(2, Math.ceil(text.length / 70) + (text.match(/\n/g)?.length ?? 0)))}
        dir="auto"
        value={text}
        maxLength={MAX_NOTE}
        aria-describedby={`${id}-saved`}
        onChange={(event) => state.change(field, event.target.value)}
        className="w-full rounded-control border border-input bg-card px-4 py-3 text-base outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring"
      />
      {saving === 'failed' ? (
        <>
          <EasyProblem>{t('easyReview.note.failed', 'This note is not saved. Check the internet connection.')}</EasyProblem>
          <EasyButton label={t('subject.retry', 'Try again')} onClick={() => (state.change(field, text), state.flush())} />
        </>
      ) : (
        <p id={`${id}-saved`} role="status" className="text-sm">
          {text.trim() === '' ? words.before : saving === 'saving' ? t('easyReview.note.saving', 'Saving…') : words.saved}
        </p>
      )}
    </div>
  );
}
