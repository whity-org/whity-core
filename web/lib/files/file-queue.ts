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
import { newUploadId, serverAnswers, UploadProblem, type SendOptions } from './upload';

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
  /** It failed because there was no connection for minutes, not because of itself. */
  noLine?: boolean;
  /** The reference of the file it takes the place of, once it has arrived. */
  replaces?: string;
  /** They pressed Replace on that file; otherwise another was let go where only one fits. */
  pressed?: boolean;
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
  pressed?: boolean;
}

/** A file is in: the question it is under, its reference, and the one it takes the place of. `pressed` when they chose Replace on it. */
export type Arrived = (slot: string, reference: string, replaces: string | undefined, pressed: boolean) => void;

const AT_ONCE = 2;
/** How long to wait before each new try by itself, when the server answered but couldn't take the file now. */
export const TRY_AGAIN_MS = [1_000, 4_000];
/** The same when this file got no answer although the server can be reached. A weak signal does that to large files. */
export const NO_ANSWER_MS = [2_000, 10_000, 30_000, 60_000];
/** No connection: how long to wait before each new look at it. Nearly five minutes together; then they are asked to try again. */
export const LOOK_AGAIN_MS = [2_000, 5_000, 10_000, 20_000, 30_000, 45_000, 60_000, 60_000, 60_000];
/** The browser says itself that there is no connection: looked at this often for as long as it takes. */
export const OFFLINE_LOOK_MS = 15_000;

const WAITING: ReadonlyArray<PendingFile['state']> = ['checking', 'queued', 'sending', 'held'];
export const waitingIn = (files: readonly PendingFile[], slot?: string): number =>
  files.filter((file) => WAITING.includes(file.state) && (slot === undefined || file.slot === slot)).length;
const EMPTY: QueueState = { files: [], known: {}, notes: {}, offline: false, limitedUntil: null, limitedFar: false };

export class FileQueue {
  private state: QueueState = EMPTY;
  private readonly listeners = new Set<() => void>();
  private readonly stops = new Map<number, AbortController>();
  private readonly uploadIds = new Map<number, string>();
  private readonly tries = new Map<number, number>();
  private readonly unanswered = new Map<number, number>();
  private looks = 0;
  /** One question to the server at a time, for every file that got no answer. */
  private asking: Promise<boolean> | null = null;
  private nextId = 1;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private going = true;
  private send: SendOne | undefined;
  private arrived: Arrived = () => undefined;

  constructor(private readonly reachable: () => Promise<boolean> = serverAnswers) {}

  /** What the page does with a file, as it is now. Set after each draw. */
  use(send: SendOne | undefined, arrived: Arrived): void {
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
    const online = () => this.goOn(true);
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
    return waitingIn(this.state.files, slot);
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
      const entry: PendingFile = { id: this.nextId++, slot: to.slot, file, state: 'checking', share: 0, ...(to.replaces !== undefined ? { replaces: to.replaces, pressed: to.pressed === true } : {}) };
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
    // Nothing waits for the line any more, so the next file starts afresh.
    if (this.state.offline && this.waiting() === 0) this.goOn();
    else this.pump();
  }

  tryAgain(id: number): void {
    // When the line was gone, one press is for every file it kept back.
    const again = this.find(id)?.noLine === true ? this.state.files.filter((one) => one.noLine === true) : this.state.files.filter((one) => one.id === id);
    this.sendAgain(again);
    this.pump();
  }

  /** Try now. However often they press it, that alone never uses up a file's tries. */
  tryNow(): void {
    for (const [id, count] of this.unanswered) this.unanswered.set(id, Math.min(count, NO_ANSWER_MS.length - 1));
    this.goOn();
  }

  /** The connection is back, or the limit has passed. `backOnline`: the browser says so, which also brings back what had been given up. */
  goOn(backOnline = false): void {
    if (this.timer !== null) clearTimeout(this.timer);
    this.timer = null;
    this.looks = 0;
    // Tried at once, whatever the question to the server will say.
    this.asking = null;
    if (backOnline) this.sendAgain(this.state.files.filter((one) => one.noLine === true));
    const limited = this.state.limitedUntil !== null && this.state.limitedUntil > Date.now();
    this.set({
      offline: false,
      limitedUntil: limited ? this.state.limitedUntil : null,
      files: limited ? this.state.files : this.state.files.map((one) => (one.state === 'held' ? { ...one, state: 'queued', share: 0 } : one)),
    });
    if (limited) this.later((this.state.limitedUntil ?? 0) - Date.now(), () => this.goOn());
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
    this.unanswered.delete(id);
  }

  private sendAgain(files: readonly PendingFile[]): void {
    for (const { id } of files) {
      this.tries.delete(id);
      this.unanswered.delete(id);
      this.change(id, { state: 'queued', share: 0, noLine: undefined });
    }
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

  private later(ms: number, then: () => void): void {
    if (this.timer !== null || !this.going) return;
    // A day's limit is longer than a timer should be trusted with; it is looked at again on the way.
    this.timer = setTimeout(() => {
      this.timer = null;
      then();
    }, Math.min(Math.max(ms, 1_000), 3_600_000));
  }

  private pump(): void {
    if (!this.going || this.state.offline || this.state.limitedUntil !== null) {
      if (this.state.offline || this.state.limitedUntil !== null) this.hold();

      return;
    }
    // Nothing new starts until it is known whether there is a line.
    if (this.asking !== null) return;
    // A file that got no answer may be what breaks the line. Such files go last, and never two together,
    // so the one that does it is soon known by itself and the others get past it.
    const count = (id: number) => this.unanswered.get(id) ?? 0;
    let free = AT_ONCE - this.stops.size;
    let doubtful = [...this.stops.keys()].some((id) => count(id) > 0);
    for (const file of this.state.files.filter((one) => one.state === 'queued').sort((one, other) => count(one.id) - count(other.id))) {
      if (free <= 0 || (doubtful && count(file.id) > 0)) break;
      doubtful ||= count(file.id) > 0;
      free -= 1;
      void this.sendOne(file);
    }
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
      this.arrived(entry.slot, stored.reference, entry.replaces, entry.pressed === true);
      this.set({
        files: this.state.files.filter((one) => one.id !== entry.id),
        known: { ...this.state.known, [stored.reference]: { name: stored.filename ?? entry.file.name, size: stored.byte_size, url: now.url, warn: now.warn } },
      });
      this.note(entry.slot, { said: { what: 'attached', name: entry.file.name } });
      // It arrived, so there is a line after all.
      if (this.state.offline) this.goOn();
    } catch (cause) {
      this.stops.delete(entry.id);
      if (this.find(entry.id) === undefined || !this.going) return;
      this.stopped(entry, cause instanceof UploadProblem ? cause : new UploadProblem('refused', cause instanceof Error ? cause.message : ''));
    }
    this.pump();
  }

  private stopped(entry: PendingFile, problem: UploadProblem): void {
    if (problem.why === 'cancelled') return;
    // The server said something, so there is a line after all.
    if (problem.why !== 'unanswered' && this.state.offline) this.goOn();
    if (problem.why === 'refused') {
      this.change(entry.id, { state: 'refused', message: problem.message });
      this.note(entry.slot, { said: { what: 'refused', name: entry.file.name } });
      return;
    }
    if (problem.why === 'limited') {
      this.change(entry.id, { state: 'held', share: 0 });
      this.set({ limitedUntil: Date.now() + problem.retryAfter * 1000, limitedFar: problem.retryAfter > 12 * 3600 });
      this.later(problem.retryAfter * 1000, () => this.goOn());
      return;
    }
    if (problem.why === 'unanswered') {
      this.change(entry.id, { state: 'held' });
      void this.noAnswer(entry);
      return;
    }
    this.soon(entry, this.tries, TRY_AGAIN_MS);
  }

  /** Nothing came back for a file. Is it the line, for all of them, or only this file? */
  private async noAnswer(entry: PendingFile): Promise<void> {
    if (this.state.limitedUntil !== null) return;
    const sure = navigator.onLine === false;
    const answered = !sure && !this.state.offline && (await this.ask());
    if (this.state.limitedUntil !== null) return;
    if (this.find(entry.id)?.state !== 'held') {
      this.pump();
      return;
    }
    if (answered) {
      this.soon(entry, this.unanswered, NO_ANSWER_MS);
      this.pump();
      return;
    }
    // It counts as its try too, or a file that takes the line down each time would go round for ever.
    if (!sure && this.counted(entry, this.unanswered, NO_ANSWER_MS) === null) this.fail(entry);
    if (this.state.offline || this.waiting() === 0) return;
    this.looks = 0;
    this.set({ offline: true });
    this.hold();
    this.lookLater();
  }

  private ask(): Promise<boolean> {
    if (this.asking !== null) return this.asking;
    const asking = this.reachable().finally(() => {
      if (this.asking === asking) this.asking = null;
    });
    this.asking = asking;

    return asking;
  }

  private lookLater(): void {
    const sure = navigator.onLine === false;
    const wait = sure ? OFFLINE_LOOK_MS : LOOK_AGAIN_MS[this.looks];
    if (wait === undefined) {
      this.giveUp();
      return;
    }
    if (!sure) this.looks += 1;
    this.later(wait, () => void this.look());
  }

  private async look(): Promise<void> {
    const answered = navigator.onLine !== false && (await this.ask());
    // Try now, or a file that arrived, was quicker.
    if (!this.going || !this.state.offline || this.timer !== null) return;
    if (answered || this.waiting() === 0) this.goOn();
    else this.lookLater();
  }

  /** No line for minutes: what waited is theirs to try again. */
  private giveUp(): void {
    this.looks = 0;
    const held = this.state.files.filter((one) => one.state === 'held');
    this.set({ offline: false, files: this.state.files.map((one) => (one.state === 'held' ? { ...one, state: 'failed', noLine: true } : one)) });
    for (const file of held) this.note(file.slot, { said: { what: 'failed', name: file.file.name } });
  }

  private fail(entry: PendingFile): void {
    this.change(entry.id, { state: 'failed' });
    this.note(entry.slot, { said: { what: 'failed', name: entry.file.name } });
  }

  /** One more try that came to nothing: how long to wait before the next, or null when that was the last. */
  private counted(entry: PendingFile, counted: Map<number, number>, waits: readonly number[]): number | null {
    const tried = counted.get(entry.id) ?? 0;
    counted.set(entry.id, tried + 1);

    return waits[tried] ?? null;
  }

  /** Tried again by itself after a while, a few times. */
  private soon(entry: PendingFile, counted: Map<number, number>, waits: readonly number[]): void {
    const wait = this.counted(entry, counted, waits);
    if (wait === null) {
      this.fail(entry);
      return;
    }
    this.change(entry.id, { state: 'held' });
    setTimeout(() => {
      if (this.find(entry.id)?.state !== 'held' || this.state.offline || this.state.limitedUntil !== null) return;
      this.change(entry.id, { state: 'queued' });
      this.pump();
    }, wait);
  }
}
