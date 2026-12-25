'use client';

/**
 * Choosing the files for several questions together (WHIT-1875). A step that asks for
 * many attachments otherwise opens the file picker once per question. Here they pick
 * everything once, say which question each file answers, and attach them.
 *
 * A file whose name shares words with a question starts on it. Nothing is uploaded or
 * answered until they press Attach, so a wrong guess costs a change of the list and no
 * more. A question already answered is never offered, so nothing is replaced.
 */

import { useEffect, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';
import type { FileUploader } from '@/components/forms/form-fields';
import { humanSize } from '@/components/forms/form-field-kinds';

/** Offered from this many questions still waiting for a file. */
export const FILES_AT_ONCE_MIN = 2;

export interface FileQuestion {
  key: string;
  label: string;
  /** Every wording a file's name may share words with. */
  names: string[];
  /** How many more files it takes; 0 once answered. */
  room: number;
}

interface Picked {
  id: number;
  file: File;
  /** The question it answers, or null while nobody has said. */
  question: string | null;
  error?: string;
}

const NO_QUESTION = '__none__';

/** Words that say nothing about which question a file answers. */
const EMPTY_WORDS = new Set([
  ...['the', 'and', 'for', 'from', 'with', 'your', 'you', 'this', 'that', 'any', 'all', 'our', 'has', 'have', 'are', 'not', 'please', 'attach', 'upload'],
  ...['file', 'files', 'document', 'documents', 'copy', 'scan', 'image', 'img', 'final', 'new', 'pdf'],
  ...['على', 'إلى', 'الى', 'عن', 'مع', 'هذا', 'هذه', 'التي', 'الذي', 'أرفق', 'إرفاق', 'ملف', 'الملف', 'ملفات', 'نسخة', 'صورة', 'مستند', 'وثيقة', 'نهائي', 'جديد'],
]);

/** The words worth comparing: three letters or more, or a number. */
function wordsOf(text: string): Set<string> {
  return new Set(
    text
      .normalize('NFKC')
      .toLowerCase()
      .split(/[^\p{L}\p{N}]+/u)
      .filter((word) => (word.length >= 3 && !EMPTY_WORDS.has(word)) || /^\d+$/.test(word))
  );
}

/**
 * The question each file's name points to, or null when none does or two do equally
 * well: a wrong guess is worse than an open choice.
 */
export function suggestQuestions(files: string[], questions: FileQuestion[]): Array<string | null> {
  const room = new Map(questions.map((question) => [question.key, question.room]));
  const words = questions.map((question) => ({ key: question.key, words: question.names.map(wordsOf) }));

  return files.map((name) => {
    const inName = wordsOf(name.replace(/\.[^.]+$/, ''));
    const scored = words
      .map((question) => ({
        key: question.key,
        score: Math.max(0, ...question.words.map((set) => [...set].filter((word) => inName.has(word) && !/^\d+$/.test(word)).length)),
        // A number only settles a tie, such as "Appendix 2" beside "Appendix 3".
        numbers: Math.max(0, ...question.words.map((set) => [...set].filter((word) => inName.has(word) && /^\d+$/.test(word)).length)),
      }))
      .filter((entry) => entry.score > 0)
      .sort((a, b) => b.score - a.score || b.numbers - a.numbers);
    const [best, second] = scored;
    if (best === undefined || (second !== undefined && second.score === best.score && second.numbers === best.numbers)) return null;
    const left = room.get(best.key) ?? 0;
    if (left <= 0) return null;
    room.set(best.key, left - 1);

    return best.key;
  });
}

export function FilesAtOnce({
  questions,
  accept,
  upload,
  onAttach,
}: {
  /** The step's file questions, in the order they are asked. */
  questions: FileQuestion[];
  accept: string;
  upload: FileUploader;
  onAttach: (questionKey: string, reference: string) => void;
}) {
  const t = useTranslation('forms');
  const input = useRef<HTMLInputElement>(null);
  const nextId = useRef(1);
  const [picked, setPicked] = useState<Picked[]>([]);
  const [busy, setBusy] = useState(false);
  const [attached, setAttached] = useState(0);
  // The questions as they are now: somebody may answer one while files upload.
  const current = useRef(questions);
  useEffect(() => {
    current.current = questions;
  }, [questions]);

  const open = questions.filter((question) => question.room > 0);
  if (picked.length === 0 && attached === 0 && open.length < FILES_AT_ONCE_MIN) return null;

  const held = (key: string, except: number) => picked.filter((one) => one.question === key && one.id !== except).length;
  // A question answered by hand since then is no longer a place for a file.
  const goesTo = (one: Picked) => open.find((question) => question.key === one.question)?.key ?? null;
  const ready = picked.filter((one) => goesTo(one) !== null);

  function add(files: File[]) {
    const free = open.map((question) => ({ ...question, room: question.room - held(question.key, 0) }));
    const suggested = suggestQuestions(files.map((file) => file.name), free);
    setAttached(0);
    setPicked((before) => [...before, ...files.map((file, at) => ({ id: nextId.current++, file, question: suggested[at] ?? null }))]);
  }

  function change(id: number, next: Partial<Picked>) {
    setPicked((before) => before.map((one) => (one.id === id ? { ...one, ...next } : one)));
  }

  async function attach() {
    setBusy(true);
    let done = 0;
    for (const one of ready) {
      const key = one.question;
      if (key === null) continue;
      try {
        const stored = await upload(one.file);
        if ((current.current.find((question) => question.key === key)?.room ?? 0) <= 0) {
          change(one.id, { question: null });
          continue;
        }
        onAttach(key, stored.reference);
        done += 1;
        setPicked((before) => before.filter((other) => other.id !== one.id));
      } catch (cause) {
        // One bad file doesn't cost the ones that worked.
        change(one.id, {
          error: cause instanceof Error ? cause.message : t('field.uploadFailed', 'That file could not be uploaded. Please try again.'),
        });
      }
    }
    setAttached(done);
    setBusy(false);
  }

  return (
    <section className="space-y-3 rounded-xl border bg-card p-3" aria-label={t('files.title', 'Attach several files together')} data-testid="files-at-once">
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
        <div className="min-w-0 space-y-0.5">
          <p className="text-sm font-medium">{t('files.title', 'Attach several files together')}</p>
          <p className="text-sm text-muted-foreground">
            {t('files.help', 'Choose them all at once, then say which question each one answers.')}
          </p>
        </div>
        <Button type="button" variant="outline" disabled={busy || open.length === 0} onClick={() => input.current?.click()}>
          <Icon name="attach" size={16} aria-hidden />
          {picked.length > 0 ? t('files.more', 'Choose more files') : t('files.choose', 'Choose files')}
        </Button>
        <input
          ref={input}
          type="file"
          multiple
          hidden
          accept={accept}
          data-testid="files-at-once-input"
          onChange={(event) => {
            const files = Array.from(event.target.files ?? []);
            event.target.value = '';
            if (files.length > 0) add(files);
          }}
        />
      </div>

      {picked.length > 0 && (
        <ul className="divide-y border-y">
          {picked.map((one) => (
            <li key={one.id} className="grid gap-2 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-center">
              <p className="min-w-0 text-sm">
                <span className="block truncate" title={one.file.name}>
                  <bdi>{one.file.name}</bdi>
                </span>
                <bdi className="text-xs text-muted-foreground">{humanSize(one.file.size)}</bdi>
              </p>
              <Select
                value={goesTo(one) ?? NO_QUESTION}
                disabled={busy}
                onValueChange={(next) => change(one.id, { question: next === NO_QUESTION ? null : next, error: undefined })}
              >
                <SelectTrigger className="w-full min-w-0" aria-label={t('files.questionFor', 'Question for {name}', { name: one.file.name })}>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value={NO_QUESTION}>{t('files.pickQuestion', 'Choose a question')}</SelectItem>
                  {open.map((question) => (
                    <SelectItem key={question.key} value={question.key} disabled={held(question.key, one.id) >= question.room}>
                      {question.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <Button
                type="button"
                variant="ghost"
                size="sm"
                className="justify-self-start"
                disabled={busy}
                aria-label={t('files.leaveOut', 'Leave out {name}', { name: one.file.name })}
                onClick={() => setPicked((before) => before.filter((other) => other.id !== one.id))}
              >
                {t('field.remove', 'Remove')}
              </Button>
              {one.error !== undefined && (
                <p className="text-sm text-destructive sm:col-span-3" role="alert">
                  {one.error}
                </p>
              )}
            </li>
          ))}
        </ul>
      )}

      {picked.length > 0 && (
        <div className="flex flex-wrap items-center gap-3">
          <Button type="button" variant="outline" disabled={busy || ready.length === 0} onClick={() => void attach()}>
            {busy ? t('field.uploading', 'Uploading…') : t('files.attach', 'Attach to these questions ({count})', { count: ready.length })}
          </Button>
          {!busy && ready.length < picked.length && (
            <p className="text-sm text-muted-foreground">
              {t('files.unplaced', 'Without a question yet: {count}. These are not sent.', { count: picked.length - ready.length })}
            </p>
          )}
        </div>
      )}

      {!busy && attached > 0 && (
        <p className="text-sm" role="status">
          {t('files.done', 'Files attached: {count}. You can see each one under its question.', { count: attached })}
        </p>
      )}
    </section>
  );
}
