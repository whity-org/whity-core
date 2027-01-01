/**
 * The files a page is adding (WHIT-2078): checked, sent two at a time, held while there
 * is no connection or the limit is met, and sent again when they didn't arrive.
 *
 * It belongs to the page, not to one question, so a file goes on while the person moves
 * to another step. A file that has arrived leaves the queue: the page holds its
 * reference, and `known` remembers its name, size and a copy to open. Nothing is kept
 * in the browser: closing the page forgets it.
 */

import { checkFile, kindOf, typeOf, type FileRules, type Refused } from './check-file';
import { newUploadId, UploadProblem, type SendOptions } from './upload';

export interface StoredFile {
  reference: string;
  filename: string | null;
  byte_size: number;
}

export type SendOne<T extends StoredFile = StoredFile> = (file: File, options?: SendOptions) => Promise<T>;

export interface PendingFile {
  id: number;
  /** The question, or the place on the page, it goes to. */
  slot: string;
  file: File;
  state: 'checking' | 'queued' | 'sending' | 'held' | 'failed' | 'refused';
  /** From 0 to 1. */
  share: number;
  /** Why the page refused it, or the server's own sentence. */
  refused?: Refused;
  message?: string;
  /** The reference of the file it takes the place of, once it has arrived. */
  replaces?: string;
  warn?: Warning;
  url?: string;
}

/** What to say about a file that is attached all the same. */
export type Warning = { kind: 'locked' } | { kind: 'elsewhere'; slot: string };

export interface KnownFile {
  name: string;
  size: number;
  /** A copy in this page, to open or to show small. */
  url?: string;
  warn?: Warning;
}

export interface SlotNotes {
  /** Already here, so not added twice. */
  again?: string;
  /** No room for these. */
  left?: string[];
  /** Taken out a moment ago. */
  gone?: { name: string; reference: string; at: number };
  /** The last thing that happened, for a screen reader. */
  said?: { what: 'attached' | 'removed' | 'failed' | 'refused' | 'added'; name: string };
}

export interface QueueState {
  files: readonly PendingFile[];
  known: Readonly<Record<string, KnownFile>>;
  notes: Readonly<Record<string, SlotNotes>>;
  /** There is no connection, and files wait for it. */
  offline: boolean;
  /** When files can go on again, once the limit was met (milliseconds). */
  limitedUntil: number | null;
  /** That is so far off that the day has to be said too. */
  limitedFar: boolean;
}

export interface AddTo {
  slot: string;
  max: number;
  /** The references the question holds now. */
  held: () => readonly string[];
  /** What the page knows of a file that came from somewhere else, such as a draft. */
  look?: (reference: string) => { name: string; size: number } | undefined;
  /** The other questions' files, to notice the same one there. */
  elsewhere?: () => ReadonlyArray<{ slot: string; reference: string }>;
  rules: FileRules;
  replaces?: string;
}

const AT_ONCE = 2;
/** How long to wait before each new try by itself, when a file didn't arrive although there is a connection. */
export const TRY_AGAIN_MS = [1_000, 4_000];
/** With no connection: looked at again this often too, because a browser may not notice that it came back. */
export const LOOK_AGAIN_MS = 15_000;

const WAITING: ReadonlyArray<PendingFile['state']> = ['checking', 'queued', 'sending', 'held'];
const EMPTY: QueueState = { files: [], known: {}, notes: {}, offline: false, limitedUntil: null, limitedFar: false };

export class FileQueue {
  private state: QueueState = EMPTY;
  private readonly listeners = new Set<() => void>();
  private readonly stops = new Map<number, AbortController>();
  private readonly uploadIds = new Map<number, string>();
  private readonly tries = new Map<number, number>();
  private nextId = 1;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private going = true;
  private send: SendOne | undefined;
  private arrived: (slot: string, reference: string, replaces: string | undefined) => void = () => undefined;

  /** What the page does with a file, as it is now. Set after each draw. */
  use(send: SendOne | undefined, arrived: (slot: string, reference: string, replaces: string | undefined) => void): void {
    this.send = send;
    this.arrived = arrived;
  }

  readonly subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);

    return () => this.listeners.delete(listener);
  };

  readonly snapshot = (): QueueState => this.state;

  /** The page is open: it goes on when the connection is back. Returns how to stop. */
  start(): () => void {
    this.going = true;
    const online = () => this.goOn();
    window.addEventListener('online', online);

    return () => {
      this.going = false;
      window.removeEventListener('online', online);
      if (this.timer !== null) clearTimeout(this.timer);
      this.timer = null;
      for (const stop of this.stops.values()) stop.abort();
      for (const file of this.state.files) if (file.url !== undefined) URL.revokeObjectURL(file.url);
      for (const file of Object.values(this.state.known)) if (file.url !== undefined) URL.revokeObjectURL(file.url);
      this.state = EMPTY;
    };
  }

  /** Files that are on their way, in every question or in one. */
  waiting(slot?: string): number {
    return this.state.files.filter((file) => WAITING.includes(file.state) && (slot === undefined || file.slot === slot)).length;
  }

  async add(files: readonly File[], to: AddTo): Promise<void> {
    if (files.length === 0) return;
    this.note(to.slot, { again: undefined, left: undefined, gone: undefined });
    for (const file of files) {
      const same = (one: { name: string; size: number } | undefined) => one !== undefined && one.name === file.name && one.size === file.size;
      const pending = (one: PendingFile) => one.state !== 'refused' && same(one.file);
      const known = (reference: string) => this.state.known[reference] ?? to.look?.(reference);
      if (to.held().some((reference) => reference !== to.replaces && same(known(reference))) || this.state.files.some((one) => one.slot === to.slot && pending(one))) {
        this.note(to.slot, { again: file.name });
        continue;
      }
      // Its place is taken before it is read, so files chosen together can't all take the last one.
      const taken = to.held().length + this.state.files.filter((one) => one.slot === to.slot && one.state !== 'refused' && one.replaces === undefined).length;
      if (to.replaces === undefined && taken >= to.max) {
        this.note(to.slot, { left: [...(this.state.notes[to.slot]?.left ?? []), file.name] });
        continue;
      }
      const other = to.elsewhere?.().find((one) => one.slot !== to.slot && same(known(one.reference)))?.slot
        ?? this.state.files.find((one) => one.slot !== to.slot && pending(one))?.slot;
      const entry: PendingFile = { id: this.nextId++, slot: to.slot, file, state: 'checking', share: 0, ...(to.replaces !== undefined ? { replaces: to.replaces } : {}) };
      this.set({ files: [...this.state.files, entry] });
      this.note(to.slot, { said: { what: 'added', name: file.name } });
      const found = await checkFile(file, to.rules);
      if (!this.going || this.find(entry.id) === undefined) continue;
      if (found.refused !== undefined) {
        this.change(entry.id, { state: 'refused', refused: found.refused });
        this.note(to.slot, { said: { what: 'refused', name: file.name } });
        continue;
      }
      const kind = kindOf(file.name);
      this.change(entry.id, {
        state: 'queued',
        // A copy of a type we choose, so opening it can't run anything.
        url: kind === null ? undefined : URL.createObjectURL(new Blob([file], { type: typeOf(kind) })),
        warn: found.locked === true ? { kind: 'locked' } : other !== undefined ? { kind: 'elsewhere', slot: other } : undefined,
      });
      this.pump();
    }
  }

  /** Cancel, Clear, or Remove on a file that hasn't arrived. `quietly` when another takes its place. */
  drop(id: number, quietly = false): void {
    const file = this.find(id);
    if (file === undefined) return;
    this.stops.get(id)?.abort();
    if (file.url !== undefined) URL.revokeObjectURL(file.url);
    this.forget(id);
    this.set({ files: this.state.files.filter((one) => one.id !== id) });
    if (!quietly) this.note(file.slot, { said: { what: 'removed', name: file.file.name } });
    this.pump();
  }

  tryAgain(id: number): void {
    this.tries.delete(id);
    this.change(id, { state: 'queued', share: 0 });
    this.pump();
  }

  /** Try now, the connection is back, or the limit has passed. */
  goOn(): void {
    if (this.timer !== null) clearTimeout(this.timer);
    this.timer = null;
    const limited = this.state.limitedUntil !== null && this.state.limitedUntil > Date.now();
    this.set({
      offline: false,
      limitedUntil: limited ? this.state.limitedUntil : null,
      files: limited ? this.state.files : this.state.files.map((one) => (one.state === 'held' ? { ...one, state: 'queued', share: 0 } : one)),
    });
    if (limited) this.later((this.state.limitedUntil ?? 0) - Date.now());
    else this.pump();
  }

  /** Taken out of the answer. The page puts it back with what `undo` returns. */
  removed(slot: string, reference: string, name: string, at: number): void {
    this.note(slot, { again: undefined, left: undefined, gone: { name, reference, at }, said: { what: 'removed', name } });
  }

  undo(slot: string): { reference: string; at: number } | null {
    const gone = this.state.notes[slot]?.gone ?? null;
    this.note(slot, { gone: undefined });

    return gone;
  }

  hide(slot: string): void {
    this.note(slot, { again: undefined, left: undefined });
  }

  /** "Yes, use it in both." */
  accept(reference: string): void {
    const file = this.state.known[reference];
    if (file !== undefined) this.set({ known: { ...this.state.known, [reference]: { ...file, warn: undefined } } });
  }

  private find(id: number): PendingFile | undefined {
    return this.state.files.find((one) => one.id === id);
  }

  private forget(id: number): void {
    this.stops.delete(id);
    this.uploadIds.delete(id);
    this.tries.delete(id);
  }

  private set(next: Partial<QueueState>): void {
    this.state = { ...this.state, ...next };
    for (const listener of this.listeners) listener();
  }

  private change(id: number, next: Partial<PendingFile>): void {
    this.set({ files: this.state.files.map((one) => (one.id === id ? { ...one, ...next } : one)) });
  }

  private note(slot: string, next: SlotNotes): void {
    this.set({ notes: { ...this.state.notes, [slot]: { ...this.state.notes[slot], ...next } } });
  }

  private later(ms: number): void {
    if (this.timer !== null || !this.going) return;
    // A day's limit is longer than a timer should be trusted with; it is looked at again on the way.
    this.timer = setTimeout(() => this.goOn(), Math.min(Math.max(ms, 1_000), 3_600_000));
  }

  private pump(): void {
    if (!this.going || this.state.offline || this.state.limitedUntil !== null) {
      if (this.state.offline || this.state.limitedUntil !== null) this.hold();

      return;
    }
    const free = AT_ONCE - this.stops.size;
    for (const file of this.state.files.filter((one) => one.state === 'queued').slice(0, Math.max(free, 0))) void this.sendOne(file);
  }

  /** Everything that hasn't started waits with the one that was stopped. */
  private hold(): void {
    this.set({ files: this.state.files.map((one) => (one.state === 'queued' ? { ...one, state: 'held' } : one)) });
  }

  private async sendOne(entry: PendingFile): Promise<void> {
    const send = this.send;
    if (send === undefined) return;
    const stop = new AbortController();
    this.stops.set(entry.id, stop);
    const id = this.uploadIds.get(entry.id) ?? newUploadId();
    this.uploadIds.set(entry.id, id);
    this.change(entry.id, { state: 'sending', share: 0 });
    try {
      const stored = await send(entry.file, {
        id,
        signal: stop.signal,
        onProgress: (share) => {
          // Whole steps only, so a fast connection doesn't redraw the page hundreds of times.
          if (Math.floor(share * 50) !== Math.floor((this.find(entry.id)?.share ?? 0) * 50)) this.change(entry.id, { share });
        },
      });
      const now = this.find(entry.id);
      this.forget(entry.id);
      if (now === undefined || !this.going) return;
      // In one go, so no draw shows the file twice or not at all.
      this.arrived(entry.slot, stored.reference, entry.replaces);
      this.set({
        files: this.state.files.filter((one) => one.id !== entry.id),
        known: { ...this.state.known, [stored.reference]: { name: stored.filename ?? entry.file.name, size: stored.byte_size, url: now.url, warn: now.warn } },
      });
      this.note(entry.slot, { said: { what: 'attached', name: entry.file.name } });
    } catch (cause) {
      this.stops.delete(entry.id);
      if (this.find(entry.id) === undefined || !this.going) return;
      this.stopped(entry, cause instanceof UploadProblem ? cause : new UploadProblem('refused', cause instanceof Error ? cause.message : ''));
    }
    this.pump();
  }

  private stopped(entry: PendingFile, problem: UploadProblem): void {
    if (problem.why === 'cancelled') return;
    if (problem.why === 'refused') {
      this.change(entry.id, { state: 'refused', message: problem.message });
      this.note(entry.slot, { said: { what: 'refused', name: entry.file.name } });
      return;
    }
    if (problem.why === 'limited') {
      this.change(entry.id, { state: 'held', share: 0 });
      this.set({ limitedUntil: Date.now() + problem.retryAfter * 1000, limitedFar: problem.retryAfter > 12 * 3600 });
      this.later(problem.retryAfter * 1000);
      return;
    }
    if (navigator.onLine === false) {
      this.change(entry.id, { state: 'held' });
      this.set({ offline: true });
      this.later(LOOK_AGAIN_MS);
      return;
    }
    const tried = this.tries.get(entry.id) ?? 0;
    const wait = TRY_AGAIN_MS[tried];
    if (wait === undefined) {
      this.change(entry.id, { state: 'failed' });
      this.note(entry.slot, { said: { what: 'failed', name: entry.file.name } });
      return;
    }
    this.tries.set(entry.id, tried + 1);
    this.change(entry.id, { state: 'held' });
    setTimeout(() => {
      if (this.find(entry.id)?.state !== 'held' || this.state.offline || this.state.limitedUntil !== null) return;
      this.change(entry.id, { state: 'queued' });
      this.pump();
    }, wait);
  }
}
