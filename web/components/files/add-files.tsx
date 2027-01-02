'use client';

/**
 * Adding files, the one control for it (WHIT-2078, docs/design/components/TplFileUpload).
 *
 * Drag, paste or choose; each file says how it is and can be taken out. Two go at a
 * time, the rest wait their turn, and a lost connection costs nothing that has arrived.
 * What goes on lives in the page's {@link FileQueue}, so moving to another step or to the
 * other way of filling a form stops nothing. Used on its own, it keeps a queue itself.
 *
 * The answer is the server's reference, never the file. A replaced file stays until the
 * new one has arrived, and a file that was not taken changes no answer.
 */

import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { Sheet, SheetContent, SheetTitle } from '@whity/ui/sheet';
import { useDateDisplay } from '@whity/features/datetime';
import { useRichTranslation, useTranslation } from '@whity/features/i18n';
import { cn } from '@whity/ui/utils';
import { apiFetch } from '@/lib/api/client';
import { acceptOf, kindOf, typeOf, type FileRules } from '@/lib/files/check-file';
import { answerOf, heldIn, isEarlier, KEPT, withFile } from '@/lib/files/answer';
import type { PendingFile, SendOne, Warning } from '@/lib/files/file-queue';
import { usePhone } from '@/lib/use-phone';
import { FileAction, FileFacts, FileList, FileRow, useFileSize, useLeftToRight } from './file-row';
import { placeOn, useFileQueue, usePageFiles, type KnownAttachment, type PageFiles } from './use-file-queue';

const ON_THE_WAY: ReadonlyArray<PendingFile['state']> = ['checking', 'queued', 'sending', 'held'];

/** An iPhone's browser asks "Photo Library, Take Photo, Choose Files" itself. */
const asksItself = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);

export interface AddFilesProps {
  id: string;
  /** The question, or the place, as the page names it. */
  slot: string;
  label: string;
  help?: string | null;
  /** False when the page already shows the question and its help. */
  labelShown?: boolean;
  required: boolean;
  max: number;
  value: unknown;
  onChange: (value: string | string[]) => void;
  /** Used when the page keeps no queue of its own. */
  send?: SendOne;
  rules: FileRules;
  known?: Partial<Record<string, KnownAttachment>>;
  /** Why the question stopped them: it needs a file, or the server refused one. */
  problem?: string;
  /** Beside the button while there is no file, such as using one from another question. */
  beside?: ReactNode;
}

export function AddFiles(props: AddFilesProps) {
  const page = usePageFiles();

  return page !== null ? <Files {...props} page={page} /> : <OnItsOwn {...props} />;
}

function OnItsOwn(props: AddFilesProps) {
  const now = useRef(props);
  useLayoutEffect(() => {
    now.current = props;
  });
  // Kept here as it changes: two files may arrive before the next draw.
  const change = (value: string | string[]) => {
    now.current = { ...now.current, value };
    now.current.onChange(value);
  };
  const { queue, state } = useFileQueue(props.send, (_, reference, replaces) => change(withFile(now.current.value, reference, now.current.max, replaces)));

  return <Files {...props} onChange={change} page={{ queue, state, rules: props.rules, known: props.known ?? {}, all: [], labelOf: () => props.label, valueOf: () => now.current.value }} />;
}

function Files({ id, slot, label, help, labelShown = true, required, max, value, onChange, page, problem, beside }: AddFilesProps & { page: PageFiles }) {
  const t = useTranslation('forms');
  const rich = useRichTranslation('forms');
  const size = useFileSize();
  const apart = useLeftToRight();
  const { time, dateTime } = useDateDisplay();
  const phone = usePhone();
  const { queue, state, rules } = page;
  const input = useRef<HTMLInputElement>(null);
  const section = useRef<HTMLElement>(null);
  const [over, setOver] = useState(false);
  const [asking, setAsking] = useState(false);
  const [notOpened, setNotOpened] = useState<string | null>(null);
  // What the next file chosen takes the place of: an attached one, or a row that was not added.
  const swap = useRef<{ reference?: string; row?: number; pressed?: boolean }>({});
  const latest = useRef(page);
  useLayoutEffect(() => {
    latest.current = page;
  });

  // A file let go beside the card would open in place of the form, and the answers with it.
  useEffect(() => {
    const keep = (event: DragEvent) => {
      if (event.dataTransfer?.types.includes('Files') === true) event.preventDefault();
    };
    window.addEventListener('dragover', keep);
    window.addEventListener('drop', keep);

    return () => {
      window.removeEventListener('dragover', keep);
      window.removeEventListener('drop', keep);
    };
  }, []);

  const held = heldIn(value);
  const here = state.files.filter((file) => file.slot === slot);
  const notes = state.notes[slot] ?? {};
  const taking = new Map(here.filter((file) => file.replaces !== undefined && ON_THE_WAY.includes(file.state)).map((file) => [file.replaces, file]));
  const others = here.filter((file) => file.replaces === undefined || !held.includes(file.replaces) || !ON_THE_WAY.includes(file.state));
  const count = held.length + here.filter((file) => file.state !== 'refused' && file.replaces === undefined).length;
  const room = Math.max(max - count, 0);
  // With one that nothing more is known of, only a new one in its place can be told apart.
  const unknownKept = held.includes(KEPT);
  // One they sent before is out, or another took its place (WHIT-2337).
  const sentIsOut = Object.entries(page.known).some(([reference, file]) => file?.sentUnder?.includes(slot) === true && !held.includes(reference));

  const factsOf = (reference: string) => {
    const mine = state.known[reference];
    const known = page.known[reference];

    return { name: mine?.name ?? known?.filename ?? '', size: mine?.size ?? known?.byte_size ?? 0, url: mine?.url, warn: mine?.warn, address: known?.address };
  };

  function add(files: readonly File[]) {
    const { reference, row, pressed } = swap.current;
    swap.current = {};
    if (files.length === 0) return;
    setNotOpened(null);
    if (row !== undefined) queue.drop(row, true);
    const now = heldIn(page.valueOf(slot));
    // One file only: the new one takes the place of the one that is there, or on its way.
    if (max === 1) for (const file of here) queue.drop(file.id, true);
    const replaces = reference ?? (max === 1 ? now[0] : undefined);
    const to = placeOn(() => latest.current, slot, max, () => heldIn(latest.current.valueOf(slot)));
    if (replaces === undefined) {
      void queue.add(files, to);
      return;
    }
    void queue.add(files.slice(0, 1), { ...to, replaces, pressed }).then(() => (files.length > 1 ? queue.add(files.slice(1), to) : undefined));
  }

  /** Opens the phone's or the computer's own chooser. It is put back to every kind afterwards. */
  function pick(way?: 'camera' | 'photos' | 'files') {
    const box = input.current;
    if (box === null) return;
    box.multiple = max > 1 && swap.current.reference === undefined && way !== 'camera';
    box.accept = way === 'camera' ? 'image/jpeg' : way === 'photos' ? 'image/png,image/jpeg' : way === 'files' ? acceptOf({ ...rules, kinds: rules.kinds.filter((kind) => kind === 'pdf' || kind === 'docx') }) : acceptOf(rules);
    if (way === 'camera') box.setAttribute('capture', 'environment');
    else box.removeAttribute('capture');
    box.click();
    setAsking(false);
  }

  function choose(instead: typeof swap.current = {}) {
    swap.current = instead;
    if (phone && !asksItself()) setAsking(true);
    else pick();
  }

  function remove(reference: string) {
    const at = held.indexOf(reference);
    onChange(answerOf(held.filter((one) => one !== reference), max));
    queue.removed(slot, reference, factsOf(reference).name, at);
    section.current?.focus({ preventScroll: true });
  }

  function undo() {
    const gone = queue.undo(slot);
    if (gone === null || held.includes(gone.reference) || room === 0) return;
    onChange(answerOf([...held.slice(0, gone.at), gone.reference, ...held.slice(gone.at)], Math.max(max, held.length + 1)));
    section.current?.focus({ preventScroll: true });
  }

  async function open(reference: string) {
    const { name, url, address } = factsOf(reference);
    setNotOpened(null);
    const kind = kindOf(name);
    if (url !== undefined) {
      show(url, name, kind === 'docx');
      return;
    }
    if (address === undefined || kind === null) return;
    // Opened by the press itself, or the browser would stop it as a pop-up.
    const beside = kind === 'docx' ? null : window.open('', '_blank');
    try {
      const response = await apiFetch(address);
      if (!response.ok) throw new Error('file');
      const copy = URL.createObjectURL(new Blob([await response.arrayBuffer()], { type: typeOf(kind) }));
      if (beside !== null) beside.location.href = copy;
      else show(copy, name, true);
      // Long enough for the other window to have read it.
      window.setTimeout(() => URL.revokeObjectURL(copy), 60_000);
    } catch {
      beside?.close();
      setNotOpened(name);
    }
  }

  function warning(reference: string, warn: Warning) {
    return (
      <p className="flex items-start gap-1.5 text-warning-text">
        <Icon name="alert" size={16} className="mt-1 shrink-0" aria-hidden />
        <span>
          {warn.kind === 'locked'
            ? t('files.locked', 'This file asks for a password, so the people who read your form may not be able to open it. Add a copy without a password if you can.')
            : t('files.elsewhere', 'This is the same file as under “{question}”. Is that what you want?', { question: page.labelOf(warn.slot) })}
        </span>
      </p>
    );
  }

  function attached(reference: string) {
    const { name, size: bytes, url, warn, address } = factsOf(reference);
    const earlier = isEarlier(reference);
    const twice = warn?.kind === 'elsewhere';

    return (
      <FileRow
        key={reference}
        name={name}
        url={url}
        tone={warn !== undefined ? 'warning' : 'plain'}
        testId={`${id}-attached`}
        status={
          <FileFacts name={name} size={bytes}>
            <span className="inline-flex items-center gap-1 font-medium text-success-text">
              <Icon name="check" size={16} aria-hidden />
              {earlier ? t('files.sentBefore', 'Sent before, stays as it is') : t('review.attached', 'Attached')}
            </span>
          </FileFacts>
        }
        actions={
          twice ? (
            <>
              <FileAction label={t('files.useInBoth', 'Yes, use it in both')} name={name} onClick={() => queue.accept(reference)} />
              <FileAction label={t('files.another', 'Choose another')} name={name} onClick={() => choose({ reference, pressed: true })} />
            </>
          ) : (
            <>
              {(url !== undefined || (address !== undefined && kindOf(name) !== null)) && <FileAction label={t('files.open', 'Open')} name={name} onClick={() => void open(reference)} />}
              {(max === 1 || earlier) && <FileAction label={t('files.replace', 'Replace')} name={name} onClick={() => choose({ reference, pressed: true })} />}
              {reference !== KEPT && <FileAction label={t('field.remove', 'Remove')} name={name} onClick={() => remove(reference)} />}
            </>
          )
        }
      >
        {warn !== undefined && warning(reference, warn)}
      </FileRow>
    );
  }

  function why(file: PendingFile): string {
    switch (file.refused) {
      case 'large':
        return t('files.why.large', 'This file is {size}. The most is {most}. Scan it at a lower quality, or split it into smaller files.', { size: size(file.file.size), most: size(rules.maxBytes) });
      case 'kind':
        return t('files.why.kind', 'This kind of file can’t be added here. Save it as a PDF, then add the PDF.');
      case 'heic':
        return t('files.why.heic', 'This is an iPhone photo (HEIC), which can’t be added here. Add a screenshot of it instead, or save it as JPG.');
      case 'empty':
        return t('files.why.empty', 'This file is empty. Open it to check, save it again, then add it.');
      case 'locked':
        return t('files.why.locked', 'This file asks for a password, so it can’t be added here. Save a copy without a password, then add the copy.');
      case 'damaged':
        return t('files.why.damaged', 'We couldn’t read this file. It may be damaged. Open it to check, save it again, then add it.');
      default:
        return file.message !== undefined && file.message !== '' ? file.message : t('field.uploadFailed', 'That file could not be uploaded. Please try again.');
    }
  }

  function pending(file: PendingFile) {
    const { name, size: bytes } = file.file;
    const common = { name, url: file.url, testId: `${id}-${file.state}` };
    const cancel = <FileAction label={t('files.cancel', 'Cancel')} name={name} onClick={() => queue.drop(file.id)} />;

    if (file.state === 'refused') {
      return (
        <FileRow
          key={file.id}
          {...common}
          tone="problem"
          actions={
            <>
              <FileAction label={t('files.another', 'Choose another')} name={name} onClick={() => choose({ row: file.id, ...(file.replaces !== undefined && held.includes(file.replaces) ? { reference: file.replaces, pressed: file.pressed } : {}) })} />
              <FileAction label={t('files.clear', 'Clear')} name={name} onClick={() => queue.drop(file.id, true)} />
            </>
          }
        >
          <p className="text-error-text">{t('files.notAdded', 'Not added')}</p>
          <p>{why(file)}</p>
        </FileRow>
      );
    }
    if (file.state === 'failed') {
      return (
        <FileRow
          key={file.id}
          {...common}
          tone="problem"
          actions={
            <>
              <FileAction label={t('files.tryAgain', 'Try again')} name={name} onClick={() => queue.tryAgain(file.id)} />
              <FileAction label={t('field.remove', 'Remove')} name={name} onClick={() => queue.drop(file.id)} />
            </>
          }
        >
          <p className="flex items-start gap-1.5 text-error-text">
            <Icon name="alert" size={16} className="mt-1 shrink-0" aria-hidden />
            <span>{t('files.notArrived', 'This one didn’t arrive. Your other files and answers are safe.')}</span>
          </p>
        </FileRow>
      );
    }
    if (file.state === 'checking' || file.state === 'queued') {
      return (
        <FileRow key={file.id} {...common} status={<FileFacts size={bytes}>{t('files.next', 'Next in line')}</FileFacts>} actions={cancel} />
      );
    }
    const percent = Math.min(Math.round(file.share * 100), 100);
    const stopped = file.state === 'held';

    return (
      <FileRow
        key={file.id}
        {...common}
        actions={cancel}
        status={
          <>
            <div role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent} aria-label={name} className="my-1 h-1.5 overflow-hidden rounded-full bg-muted">
              <span className={cn('block h-full rounded-full transition-[width] duration-300 ease-linear motion-reduce:transition-none', stopped ? 'bg-input' : 'bg-primary')} style={{ width: `${percent}%` }} />
            </div>
            <p className="text-xs text-muted-foreground max-sm:text-sm">
              {stopped
                ? state.offline
                  ? t('files.waitingConnection', 'Waiting for your connection')
                  : state.limitedUntil !== null
                    ? t('files.waitingTurn', 'Waiting to go on')
                    : t('files.tryingAgain', 'Trying again')
                : t('files.adding', 'Adding, {percent} · {done} of {size}', { percent: apart(`${percent}%`), done: size(bytes * file.share), size: size(bytes) })}
            </p>
          </>
        }
      />
    );
  }

  const limits = t('files.kinds', 'PDF, Word, PNG or JPG');
  const most = size(rules.maxBytes);
  const limitsId = `${id}-limits`;
  const waiting = here.some((file) => file.state === 'held');
  const resumes = state.limitedUntil;
  const resumesAt = resumes === null ? null : (state.limitedFar ? dateTime : time)(new Date(resumes).toISOString());
  const tag = required ? t('guided.required', 'Required') : t('files.optional', 'Optional');
  const chooseButton = (
    <Button type="button" variant="outline" data-choose-files="" aria-describedby={limitsId} className="max-sm:min-h-12 max-sm:text-base" onClick={() => choose()}>
      <Icon name={phone ? 'plus' : 'folder'} size={20} aria-hidden />
      {count > 0 ? t('files.addMore', 'Add more files') : max > 1 ? t('files.choose', 'Choose files') : t('files.chooseOne', 'Choose a file')}
    </Button>
  );
  const said = notes.said;

  return (
    <section
      ref={section}
      role="group"
      tabIndex={-1}
      aria-labelledby={`${id}-label`}
      data-testid={`${id}-files`}
      className="space-y-2.5 text-sm outline-none max-sm:text-base"
      onDragOver={(event) => {
        if (!event.dataTransfer.types.includes('Files')) return;
        event.preventDefault();
        if (!over && !unknownKept) setOver(true);
      }}
      onDragLeave={(event) => {
        if (!(event.relatedTarget instanceof Node) || !event.currentTarget.contains(event.relatedTarget)) setOver(false);
      }}
      onDrop={(event) => {
        event.preventDefault();
        setOver(false);
        swap.current = {};
        if (!unknownKept) add(Array.from(event.dataTransfer.files));
      }}
      onPaste={(event) => {
        const files = Array.from(event.clipboardData.files);
        if (files.length === 0 || unknownKept) return;
        event.preventDefault();
        swap.current = {};
        add(files);
      }}
    >
      <div>
        <div className={cn('flex flex-wrap items-baseline justify-between gap-x-3', !labelShown && 'justify-end')}>
          <label
            id={`${id}-label`}
            htmlFor={id}
            className={labelShown ? 'min-w-0 font-medium' : 'sr-only'}
            // The words of the question lead to its button. They don't open a window by themselves.
            onClick={(event) => {
              event.preventDefault();
              section.current?.querySelector<HTMLElement>('[data-choose-files]')?.focus();
            }}
          >
            {label}
          </label>
          {(labelShown || (max > 1 && count > 0)) && (
            <span className="text-xs text-muted-foreground max-sm:text-sm" data-testid={`${id}-count`}>
              {max > 1 && count > 0 && t('files.count', '{count} of {max}', { count, max })}
              {max > 1 && count > 0 && labelShown && ' · '}
              {labelShown && tag}
            </span>
          )}
        </div>
        {labelShown && help != null && help !== '' && <p className="text-muted-foreground">{help}</p>}
      </div>

      {problem !== undefined && (
        <p className="flex items-start gap-1.5 text-error-text" role="alert">
          <Icon name="alert" size={16} className="mt-1 shrink-0" aria-hidden />
          <span>{problem}</span>
        </p>
      )}
      {waiting && state.offline && (
        <Note tone="warning" action={{ label: t('files.tryNow', 'Try now'), onClick: () => queue.tryNow(), outline: true }}>
          {t('files.offline', 'No connection. We carry on by ourselves when it is back. Keep this page open.')}
        </Note>
      )}
      {waiting && resumes !== null && (
        <Note tone="warning">
          {resumesAt !== null
            ? t('files.limited', 'Many files were added in a short time. The rest go on by themselves at {time}. Keep this page open. What you added is safe.', { time: resumesAt })
            : t('files.limitedSoon', 'Many files were added in a short time. The rest go on by themselves a little later. Keep this page open. What you added is safe.')}
        </Note>
      )}
      {notes.again !== undefined && (
        <Note tone="info" action={{ label: t('files.ok', 'OK'), onClick: () => queue.hide(slot) }}>
          {rich('files.again', '<0>{name}</0> is already here, so we didn’t add it twice.', { name: notes.again }, [<bdi key="name" />])}
        </Note>
      )}
      {notes.left !== undefined && (
        <Note tone="warning" action={{ label: t('files.ok', 'OK'), onClick: () => queue.hide(slot) }}>
          {t('files.noRoom', 'There was no room for these, so they were not added:')}{' '}
          {notes.left.map((name, at) => (
            <span key={at}>
              {at > 0 && t('files.comma', ', ')}
              <bdi>{name}</bdi>
            </span>
          ))}
        </Note>
      )}
      {notes.gone !== undefined && (
        <Note action={{ label: t('fill.undo', 'Undo'), onClick: undo }}>
          {notes.gone.name === '' ? t('files.removedOne', 'File removed') : rich('files.removed', '<0>{name}</0> removed', { name: notes.gone.name }, [<bdi key="name" />])}
        </Note>
      )}
      {notOpened !== null && (
        <Note tone="warning" action={{ label: t('files.ok', 'OK'), onClick: () => setNotOpened(null) }}>
          {t('files.notOpened', 'The file did not open. Check your connection and try again.')}
        </Note>
      )}

      {held.length + here.length > 0 && (
        <FileList label={label}>
          {held.map((reference) => {
            const next = taking.get(reference);

            return next !== undefined ? pending(next) : attached(reference);
          })}
          {others.map(pending)}
        </FileList>
      )}
      {sentIsOut && (
        <p role="status" className="text-muted-foreground" data-testid={`${id}-sent-stays`}>
          {t('files.sentStays', 'The earlier file stays with what you sent before. Reviewers can still open it.')}
        </p>
      )}

      {over ? (
        <div className="grid min-h-36 place-content-center justify-items-center gap-2.5 rounded-card border-2 border-dashed border-primary bg-primary-tint p-4 font-semibold text-primary-tint-foreground">
          <Icon name="upload" size={24} aria-hidden />
          {t('files.letGo', 'Let go to add the files')}
        </div>
      ) : unknownKept ? null : room > 0 && count > 0 ? (
        <div className="grid items-center gap-3 rounded-card border-2 border-dashed border-input px-4 py-3 sm:grid-cols-[minmax(0,1fr)_auto]">
          <p id={limitsId}>
            <span className="block font-medium">{room === 1 ? t('files.roomOne', 'You can add 1 more file') : t('files.roomMany', 'You can add {count} more files', { count: room })}</span>
            <span className="text-xs text-muted-foreground max-sm:text-sm">{t('files.eachUpTo', '{kinds}, each up to {size}', { kinds: limits, size: most })}</span>
          </p>
          {chooseButton}
        </div>
      ) : room > 0 ? (
        <div className={cn('grid gap-2.5 rounded-card border-2 border-dashed p-4 sm:justify-items-center sm:py-5 sm:text-center', problem !== undefined ? 'border-error-text' : 'border-input')}>
          <Icon name="upload" size={24} className="text-muted-foreground max-sm:hidden" aria-hidden />
          <p className="max-sm:hidden">{max > 1 ? t('files.dragMany', 'Drag files here, paste them, or') : t('files.dragOne', 'Drag a file here, paste it, or')}</p>
          <div className="grid gap-2 sm:flex sm:flex-wrap sm:justify-center">
            {chooseButton}
            {here.length === 0 && beside}
          </div>
          <p id={limitsId} className="text-xs text-muted-foreground max-sm:text-sm">
            {limits}{' '}
            <br />
            {max > 1 ? t('files.upToMany', 'Up to {count} files, each up to {size}', { count: max, size: most }) : t('files.upToOne', 'One file, up to {size}', { size: most })}
          </p>
        </div>
      ) : max > 1 ? (
        <Note>{t('files.full', 'That’s all {max} files. Remove one to add another.', { max })}</Note>
      ) : null}

      <input
        ref={input}
        id={id}
        type="file"
        hidden
        multiple={max > 1}
        accept={acceptOf(rules)}
        data-testid={`${id}-input`}
        onChange={(event) => {
          const files = Array.from(event.target.files ?? []);
          // Emptied, so the same file can be chosen again.
          event.target.value = '';
          add(files);
        }}
      />
      {/* What just happened, for somebody who can't see the list change. */}
      <p role="status" data-private="" className="sr-only">
        {said === undefined
          ? ''
          : said.what === 'attached'
            ? t('files.said.attached', '{name} attached', { name: said.name })
            : said.what === 'removed'
              ? t('files.said.removed', '{name} removed', { name: said.name })
              : said.what === 'failed'
                ? t('files.said.failed', '{name} didn’t arrive', { name: said.name })
                : said.what === 'refused'
                  ? t('files.said.refused', '{name} was not added', { name: said.name })
                  : t('files.said.adding', 'Adding {name}', { name: said.name })}
      </p>

      <Sheet open={asking} onOpenChange={setAsking}>
        <SheetContent side="bottom" showCloseButton={false} aria-describedby={undefined} className="gap-1 rounded-t-dialog text-base">
          <SheetTitle className="pb-1 text-lg font-semibold">{t('files.sheet.title', 'Add files')}</SheetTitle>
          <Way icon="camera" title={t('files.sheet.camera', 'Take a photo')} note={t('files.sheet.cameraNote', 'Of a paper or a certificate')} onClick={() => pick('camera')} />
          <Way icon="image" title={t('files.sheet.photos', 'Choose photos')} note={t('files.sheet.photosNote', 'From this phone')} onClick={() => pick('photos')} />
          <Way icon="folder" title={t('files.choose', 'Choose files')} note={t('files.sheet.filesNote', 'PDF or Word')} onClick={() => pick('files')} />
          <Button type="button" variant="outline" className="mt-2 min-h-12 text-base" onClick={() => setAsking(false)}>
            {t('files.cancel', 'Cancel')}
          </Button>
        </SheetContent>
      </Sheet>
    </section>
  );
}

/** Shows a copy in this browser's memory in a window of its own; a Word file is handed over with its name. */
function show(url: string, name: string, download: boolean) {
  if (!download) {
    window.open(url, '_blank', 'noopener');
    return;
  }
  const link = document.createElement('a');
  link.href = url;
  link.download = name;
  link.click();
}

const TONES = { plain: 'bg-muted', warning: 'bg-warning-tint text-warning-text', info: 'bg-primary-tint text-primary-tint-foreground' };

function Note({ tone = 'plain', action, children }: { tone?: keyof typeof TONES; action?: { label: string; onClick: () => void; outline?: boolean }; children: ReactNode }) {
  return (
    <div role="status" className={cn('flex flex-wrap items-center gap-x-2.5 gap-y-1 rounded-control px-3.5 py-2.5', TONES[tone])}>
      <p className="min-w-0 flex-[1_1_14rem] [overflow-wrap:anywhere]">{children}</p>
      {action !== undefined && (
        <Button
          type="button"
          variant={action.outline === true ? 'outline' : 'ghost'}
          size="sm"
          className={cn('text-sm max-sm:min-h-12 max-sm:text-base', action.outline !== true && 'text-link')}
          onClick={action.onClick}
        >
          {action.label}
        </Button>
      )}
    </div>
  );
}

function Way({ icon, title, note, onClick }: { icon: 'camera' | 'image' | 'folder'; title: string; note: string; onClick: () => void }) {
  return (
    <button
      type="button"
      className="flex min-h-15 items-center gap-3.5 rounded-control px-2 py-2 text-start outline-none hover:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
      onClick={onClick}
    >
      <Icon name={icon} size={24} className="shrink-0 text-primary" aria-hidden />
      <span>
        <span className="block">{title}</span>
        <span className="block text-sm text-muted-foreground">{note}</span>
      </span>
    </button>
  );
}

/** Beside Send, while files are still on their way. */
export function FilesOnTheWay({ waiting }: { waiting: boolean }) {
  const t = useTranslation('forms');

  return (
    <p role="status" className="text-sm text-muted-foreground max-sm:text-base" data-testid="files-on-the-way">
      {waiting
        ? t('files.sendWaits', 'We send your answers as soon as your files are in.')
        : t('files.stillAdding', 'Files are still being added. You can carry on filling in the form.')}
    </p>
  );
}
