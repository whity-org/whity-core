'use client';

import * as React from 'react';

import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { DocEditor, type SaveState } from '@whity/ui/editor/doc-editor';
import { isActive, type EditorAgentChoice, type EditorAgentRequest, type EditorAgents } from '@whity/ui/editor/agents';
import type { EditorCollab, RailSuggestion, RailThread } from '@whity/ui/editor/collab';
import type { Actor, DocumentKind, EditorMode, ResolvedDocumentTheme, SavedBlock, WhityDocument } from '@whity/ui/editor/contract';
import type { FieldDef } from '@whity/ui/editor/fields';
import { themedLetterhead } from '@whity/ui/editor/page-view';
import type { EditorServices, FieldPreview } from '@whity/ui/editor/services';
import { charactersOver } from '@whity/ui/text-limit';
import { useTranslation } from '../i18n';
import { useTextLimit } from '../i18n/use-text-limit';
import { useEditorLabels } from './editor-labels';
import { IssueBar } from './issue-bar';
import { PrintLabelsDialog } from './print-labels-dialog';
import { RecordPicker } from './record-picker';
import { ThemePicker } from './theme-picker';
import { TITLE_MAX, type DocumentEditorAdapter, type RecordChoice, type TemplateSetup, type ThemeChoice } from './types';

/**
 * Issuing mode (editor M4c): the screen opened to issue a document rather than
 * to author one. On a template it shows the PUBLISHED version, read-only, with
 * the preview on; on a letter (a copy made by "Edit before issuing") it edits
 * and autosaves as usual with the preview on, so each edit shows as it will
 * print. Either way the issuing bar carries the record, the template's own
 * fields and Issue.
 */
export interface IssueOptions {
  /** The record to issue for (`type:id`), when the person came with one. */
  record?: string | null;
  /** The document was issued: go to its record page. */
  onIssued: (documentId: number) => void;
  /** "Edit before issuing" made a letter: open it in issuing mode with the same record. */
  onEditCopy: (copyId: string, record: string | null) => void;
}

/** The kinds Whity Render prints, which have fields, a published version and a PDF (E.7, E.9). */
const PRINTED: DocumentKind[] = ['template', 'letter', 'report', 'label'];

/** How long typing has to pause before the draft saves. */
const SAVE_DELAY_MS = 800;
/** After a failed save, wait this long, doubling up to a minute, before trying again. */
const RETRY_FIRST_MS = 2000;
const RETRY_MAX_MS = 60000;
/** Comments and suggestions are polled this often while the editor is open (M5). */
const COLLAB_POLL_MS = 10000;
/** M6: while a request waits or runs, its status is polled this often (the run "streams" in place). */
const AGENT_POLL_MS = 2000;

/** Open suggestions in the server's id order. */
function byId<T extends { id: string }>(list: T[]): T[] {
  return [...list].sort((a, b) => Number(a.id) - Number(b.id) || a.id.localeCompare(b.id));
}
function upsert<T extends { id: string }>(list: T[], items: T[]): T[] {
  const map = new Map(list.map((x) => [x.id, x]));
  for (const item of items) map.set(item.id, item);
  return byId([...map.values()]);
}

/** A save the server refused, with its reason for the person. */
class SaveRefused extends Error {}

/** A title the server would refuse: it stays in its field, and everything else saves without it. */
const titleTooLong = (title: string) => charactersOver(title, TITLE_MAX) > 0;

function time(d: Date): string {
  return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
}

/**
 * The block editor on a stored document (editor M2): loads it, autosaves the
 * draft a moment after typing stops, and shows the save state in the header.
 *
 * Saves are optimistic (DocumentSourcesApiHandler): each one names the version
 * it was made against. When someone else saved in between, nothing is
 * overwritten: saving stops, the person's edits stay on screen, and a bar says
 * what happened with one way forward (load the newer version). Live merging of
 * concurrent edits comes with collaboration (E.3).
 *
 * A title that is too long doesn't hold up the rest (WHIT-2315): saves leave it
 * out until it is shortened, and nothing but the person changes it meanwhile.
 *
 * A printed kind (a template, letter, report or label sheet) is the Document
 * designer (A33, editor M4): it opens in the page view with the letterhead and
 * merge fields, previews with a record, and is published through the check.
 */
export function DocumentEditorScreen({
  id,
  adapter,
  canEdit,
  onBack,
  path,
  onCommandPalette,
  issue,
  canSuggest = false,
  canComment = false,
  canManageLibrary = false,
  me,
  headerActions,
}: {
  id: string;
  adapter: DocumentEditorAdapter;
  canEdit: boolean;
  /** documents:suggest: Suggesting mode (E.10). */
  canSuggest?: boolean;
  /** documents:comment: start threads, reply, resolve and reopen. */
  canComment?: boolean;
  /** E.22: manages the workspace library of saved blocks (offers "Everyone in the workspace"). */
  canManageLibrary?: boolean;
  /** The person at the keyboard, for their own cards. */
  me?: Actor & { kind: 'person' };
  onBack?: () => void;
  /** The host's own buttons in the header; on a phone they are under More. */
  headerActions?: React.ReactNode;
  path?: string;
  onCommandPalette?: () => void;
  /** Open in issuing mode (M4c). */
  issue?: IssueOptions;
}) {
  const t = useTranslation('documents');
  const labels = useEditorLabels();
  const [doc, setDoc] = React.useState<WhityDocument | null>(null);
  const [loadError, setLoadError] = React.useState(false);
  const [save, setSave] = React.useState<SaveState | undefined>(undefined);
  const [conflict, setConflict] = React.useState(false);
  /** Why the server refused the last save, when it said so. */
  const [refusedWhy, setRefusedWhy] = React.useState<string | null>(null);
  // Undefined: the editor picks (Editing with write, else Suggesting, else Viewing, E.10).
  const [mode, setMode] = React.useState<EditorMode | undefined>(undefined);
  const [loadCount, setLoadCount] = React.useState(0);
  const [services, setServices] = React.useState<EditorServices | undefined>(undefined);
  const [template, setTemplate] = React.useState<TemplateSetup | null>(null);
  // E.44: the draft's theme (or, issuing from a template, the published version's frozen one).
  const [theme, setTheme] = React.useState<ResolvedDocumentTheme | null>(null);
  // WHIT-785: the themes the picker offers; empty until loaded (or without `listThemes`).
  const [themeChoices, setThemeChoices] = React.useState<ThemeChoice[]>([]);
  React.useEffect(() => {
    let live = true;
    adapter
      .listThemes?.()
      .then((list) => {
        if (live) setThemeChoices(list);
      })
      .catch(() => {});
    return () => {
      live = false;
    };
  }, [adapter]);
  const [preview, setPreview] = React.useState<FieldPreview | null>(null);
  const [previewRecord, setPreviewRecord] = React.useState<string | null>(null);
  const [pickerFor, setPickerFor] = React.useState<'preview' | 'pdf' | null>(null);
  const [printingLabels, setPrintingLabels] = React.useState(false);
  const [publishedVersion, setPublishedVersion] = React.useState<number | null>(null);
  // Issuing mode (M4c).
  const issuingMode = !!issue;
  const issueRecord = issue?.record ?? null;
  const [ownValues, setOwnValues] = React.useState<Record<string, string>>({});
  const [issuing, setIssuing] = React.useState(false);
  const [copying, setCopying] = React.useState(false);
  const [refusal, setRefusal] = React.useState<{ message: string; missing: string[] } | null>(null);
  const [notPublished, setNotPublished] = React.useState(false);
  const previewStarted = React.useRef(false);
  // M5: comments and suggestions.
  const [suggestions, setSuggestions] = React.useState<RailSuggestion[]>([]);
  const [threads, setThreads] = React.useState<RailThread[]>([]);
  const [revision, setRevision] = React.useState(0);
  const cursor = React.useRef<string | null>(null);
  const collabOn = !!adapter.loadCollab;

  const version = React.useRef(0);
  const pending = React.useRef<WhityDocument | null>(null);
  const timer = React.useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const saving = React.useRef(false);
  const conflictRef = React.useRef(false);
  const retryDelay = React.useRef(RETRY_FIRST_MS);
  /** The title on the screen while it is too long to save. */
  const unsavedTitle = React.useRef<string | null>(null);
  /** That title, for when the newer version replaces the document it was typed in. */
  const keptTitle = React.useRef<{ id: string; title: string } | null>(null);

  React.useEffect(() => {
    let live = true;
    setDoc(null);
    setLoadError(false);
    setNotPublished(false);
    previewStarted.current = false;
    adapter
      .load(id)
      .then(async (loaded) => {
        let document = loaded.document;
        let resolved = loaded.resolvedTheme ?? null;
        // Issuing from a template issues its published version, so that is what shows.
        if (issuingMode && document.kind === 'template' && adapter.loadVersion) {
          if (document.publishedVersion == null) {
            if (live) setNotPublished(true);
          } else {
            const { resolvedTheme: frozen, ...content } = await adapter.loadVersion(id, document.publishedVersion);
            document = { ...document, ...content, status: 'published' };
            // It prints with the theme it was published with (E.44).
            if (frozen) resolved = frozen;
          }
        }
        if (!live) return;
        setTheme(resolved);
        version.current = loaded.version;
        conflictRef.current = false;
        setConflict(false);
        setRefusedWhy(null);
        const kept = keptTitle.current?.id === id ? keptTitle.current.title : null;
        keptTitle.current = null;
        setDoc(kept === null ? document : { ...document, title: kept });
        setPublishedVersion(loaded.document.publishedVersion ?? null);
        setSave(undefined);
      })
      .catch(() => live && setLoadError(true));
    return () => {
      live = false;
    };
  }, [adapter, id, loadCount, issuingMode]);

  React.useEffect(() => {
    // A failure leaves the rich blocks without live data; the text still loads and saves.
    let live = true;
    setServices(undefined);
    adapter.loadServices?.(id).then(
      (next) => live && setServices(next),
      () => live && setServices({}),
    );
    return () => {
      live = false;
    };
  }, [adapter, id]);

  // Templates: the record type's fields, the letterhead and print colour.
  const printed = doc ? PRINTED.includes(doc.kind) && !!adapter.loadTemplate : false;
  const recordType = doc?.recordType ?? null;
  React.useEffect(() => {
    if (!printed || !adapter.loadTemplate) return;
    let live = true;
    adapter.loadTemplate(recordType).then(
      (next) => live && setTemplate(next),
      () => live && setTemplate(null)
    );
    return () => {
      live = false;
    };
  }, [adapter, printed, recordType]);

  const flush = React.useCallback(async () => {
    const next = pending.current;
    if (!next || saving.current || conflictRef.current) return;
    pending.current = null;
    saving.current = true;
    setSave({ state: 'saving' });
    try {
      // A label sheet's grid and sheet size are saved with it (E.43), and a template's own fields.
      const sheet = next.kind === 'label' ? { page: next.page, labels: next.labels } : {};
      const own = next.ownFields ? { ownFields: next.ownFields } : {};
      // E.44: the theme the picker chose (null follows the workspace default); untouched, it isn't sent.
      const themed = next.theme !== undefined ? { theme: next.theme } : {};
      const titled = titleTooLong(next.title) ? {} : { title: next.title };
      const result = await adapter.save(id, { ...titled, blocks: next.blocks, ...sheet, ...own, ...themed }, version.current);
      if (!result.ok && !result.conflict) throw new SaveRefused(result.refused);
      retryDelay.current = RETRY_FIRST_MS;
      setRefusedWhy(null);
      if (result.ok) {
        version.current = result.version;
        // The saved row's theme: a change of theme or of the workspace shows at once.
        if (result.resolvedTheme) setTheme(result.resolvedTheme);
        // The status bar's "Last edited" follows the save, not the load.
        setDoc((prev) =>
          prev ? { ...prev, updatedAt: result.updatedAt, updatedBy: result.updatedBy ?? prev.updatedBy } : prev
        );
        setSave({ state: 'saved', at: time(new Date()) });
      } else {
        conflictRef.current = true;
        setConflict(true);
        setSave({ state: 'error' });
      }
    } catch (failure) {
      setRefusedWhy(failure instanceof SaveRefused ? failure.message : null);
      // Keep the edit so the next change (or the retry below) sends it again.
      pending.current = pending.current ?? next;
      setSave(typeof navigator !== 'undefined' && navigator.onLine === false ? { state: 'offline' } : { state: 'error' });
      clearTimeout(timer.current);
      timer.current = setTimeout(() => void flush(), retryDelay.current);
      retryDelay.current = Math.min(retryDelay.current * 2, RETRY_MAX_MS);
      return;
    } finally {
      saving.current = false;
    }
    // Typing during the save left a newer edit waiting.
    if (pending.current && !conflictRef.current) {
      clearTimeout(timer.current);
      timer.current = setTimeout(() => void flush(), SAVE_DELAY_MS);
    }
  }, [adapter, id]);

  React.useEffect(() => () => clearTimeout(timer.current), []);

  // Save what's pending before the page goes away.
  React.useEffect(() => {
    const beforeUnload = (e: BeforeUnloadEvent) => {
      if (pending.current || saving.current || unsavedTitle.current !== null) {
        void flush();
        e.preventDefault();
      }
    };
    window.addEventListener('beforeunload', beforeUnload);
    return () => window.removeEventListener('beforeunload', beforeUnload);
  }, [flush]);

  /** The draft again after a decision changed it on the server, drawn with what is still open. */
  const reloadDraft = React.useCallback(async () => {
    if (pending.current || saving.current) return;
    const loaded = await adapter.load(id);
    version.current = loaded.version;
    setDoc((prev) =>
      prev
        ? {
            ...prev,
            blocks: loaded.document.blocks,
            // A title being shortened stays as typed; it replaces the saved one once it fits.
            title: titleTooLong(prev.title) ? prev.title : loaded.document.title,
            updatedAt: loaded.document.updatedAt,
            updatedBy: loaded.document.updatedBy,
          }
        : loaded.document
    );
    setRevision((n) => n + 1);
  }, [adapter, id]);

  const loadCollab = React.useCallback(async () => {
    if (!adapter.loadCollab) return;
    const snap = await adapter.loadCollab(id);
    cursor.current = snap.cursor;
    setSuggestions(byId(snap.suggestions.filter((s) => s.status === 'open')));
    setThreads(snap.threads);
  }, [adapter, id]);

  React.useEffect(() => {
    if (!adapter.loadCollab || issuingMode) return;
    let live = true;
    setSuggestions([]);
    setThreads([]);
    cursor.current = null;
    loadCollab().catch(() => undefined);
    // Polled every 10 s while open; a draft someone else changed (an accepted suggestion) is reloaded.
    const timer = setInterval(() => {
      if (!adapter.collabChanges || !live) return;
      adapter
        .collabChanges(id, cursor.current)
        .then(async (changes) => {
          if (!live) return;
          cursor.current = changes.cursor;
          if (changes.suggestions.length) {
            // Every status comes back: only open ones are drawn; stale or decided ones leave the rail.
            const open = changes.suggestions.filter((s) => s.status === 'open');
            const gone = new Set(changes.suggestions.filter((s) => s.status !== 'open').map((s) => s.id));
            setSuggestions((prev) => upsert(prev.filter((s) => !gone.has(s.id)), open));
          }
          if (changes.threads.length) setThreads((prev) => upsert(prev, changes.threads));
          if (changes.draftVersion > version.current) await reloadDraft();
        })
        .catch(() => undefined);
    }, COLLAB_POLL_MS);
    return () => {
      live = false;
      clearInterval(timer);
    };
  }, [adapter, id, loadCount, issuingMode, loadCollab, reloadDraft]);

  // Issuing from a template shows its published version: nothing there is edited or saved.
  const editCapable = canEdit && !(issuingMode && doc?.kind === 'template');

  const textLimit = useTextLimit();
  const titleProblem = doc && editCapable ? textLimit(doc.title, TITLE_MAX) : null;
  const tooLongTitle = titleProblem ? doc!.title : null;
  React.useLayoutEffect(() => {
    unsavedTitle.current = tooLongTitle;
  }, [tooLongTitle]);

  const loadNewer = () => {
    if (tooLongTitle !== null) keptTitle.current = { id, title: tooLongTitle };
    setLoadCount((n) => n + 1);
  };

  // Back asks first when something on the screen can't be saved now; anything else saves on the way out.
  const [leaving, setLeaving] = React.useState(false);
  const back = () => {
    if (editCapable && (tooLongTitle !== null || conflict || save?.state === 'error' || save?.state === 'offline')) {
      setLeaving(true);
      return;
    }
    void flush();
    onBack?.();
  };

  const onChange = React.useCallback(
    (next: WhityDocument) => {
      setDoc(next);
      if (!editCapable || conflictRef.current) return;
      pending.current = next;
      clearTimeout(timer.current);
      timer.current = setTimeout(() => void flush(), SAVE_DELAY_MS);
    },
    [editCapable, flush]
  );

  /** Save what's waiting now; publishing and printing need the draft on the server. */
  const flushNow = React.useCallback(async () => {
    clearTimeout(timer.current);
    await flush();
    if (pending.current || conflictRef.current) throw new Error('The draft is not saved');
  }, [flush]);

  const collab = React.useMemo<EditorCollab | undefined>(() => {
    if (!collabOn || issuingMode) return undefined;
    const afterDecision = async () => {
      await Promise.all([reloadDraft(), loadCollab()]);
    };
    return {
      suggestions,
      threads,
      revision,
      canSuggest: canSuggest && !!adapter.suggest,
      canComment: canComment && !!adapter.comment,
      me,
      onSuggest: adapter.suggest
        ? async (change) => {
            const saved = await adapter.suggest!(id, change);
            setSuggestions((prev) => upsert(prev, [saved]));
            return saved;
          }
        : undefined,
      onDecide: adapter.decide
        ? async (suggestionId, decision) => {
            // Save what's waiting first: the accepted patch applies to the draft on the server.
            if (pending.current) await flushNow();
            // Stale (its text has gone) or already decided by someone else: no error, the
            // card leaves and the rail and draft are fetched again either way.
            await adapter.decide!(id, suggestionId, decision);
            setSuggestions((prev) => prev.filter((s) => s.id !== suggestionId));
            await afterDecision();
          }
        : undefined,
      onDecideAll: adapter.decideAll
        ? async (decision, filter) => {
            if (pending.current) await flushNow();
            await adapter.decideAll!(id, decision, filter);
            await afterDecision();
          }
        : undefined,
      onComment: adapter.comment
        ? async (comment) => {
            const thread = await adapter.comment!(id, comment);
            setThreads((prev) => upsert(prev, [thread]));
            return thread;
          }
        : undefined,
      onReply: adapter.reply
        ? async (threadId, body, mentions) => {
            const message = await adapter.reply!(id, threadId, body, mentions);
            setThreads((prev) => prev.map((t) => (t.id === threadId ? { ...t, messages: [...t.messages, message] } : t)));
          }
        : undefined,
      onResolve: adapter.resolveThread
        ? async (threadId) => {
            const thread = await adapter.resolveThread!(id, threadId);
            setThreads((prev) => upsert(prev, [thread]));
          }
        : undefined,
      onReopen: adapter.reopenThread
        ? async (threadId) => {
            const thread = await adapter.reopenThread!(id, threadId);
            setThreads((prev) => upsert(prev, [thread]));
          }
        : undefined,
      searchPeople: adapter.searchPeople ? (query) => adapter.searchPeople!(id, query) : undefined,
    };
  }, [collabOn, issuingMode, suggestions, threads, revision, canSuggest, canComment, me, adapter, id, reloadDraft, loadCollab, flushNow]);


  // M6: Ask an agent. The person's own agent works over MCP; its suggestions
  // arrive through the collab feed, fetched again whenever a request finishes.
  const agentsOn = collabOn && !!adapter.agentRequests && !!adapter.askAgent && !issuingMode;
  const [agentChoices, setAgentChoices] = React.useState<EditorAgentChoice[]>([]);
  const [agentRequests, setAgentRequests] = React.useState<EditorAgentRequest[]>([]);
  React.useEffect(() => {
    if (!agentsOn) return;
    let live = true;
    adapter.agentChoices?.(labels.agentAny).then((c) => live && setAgentChoices(c)).catch(() => undefined);
    adapter.agentRequests!(id).then((r) => live && setAgentRequests(r)).catch(() => undefined);
    return () => {
      live = false;
    };
  }, [agentsOn, adapter, id, labels.agentAny]);
  const anyActive = agentRequests.some((r) => isActive(r.status));
  React.useEffect(() => {
    if (!agentsOn || !anyActive) return;
    let live = true;
    const timer = setInterval(() => {
      adapter.agentRequests!(id)
        .then(async (next) => {
          if (!live) return;
          setAgentRequests((prev) => {
            const finished = next.some((r) => !isActive(r.status) && prev.find((p) => p.id === r.id && isActive(p.status)));
            if (finished) void loadCollab().catch(() => undefined);
            return next;
          });
        })
        .catch(() => undefined);
    }, AGENT_POLL_MS);
    return () => {
      live = false;
      clearInterval(timer);
    };
  }, [agentsOn, anyActive, adapter, id, loadCollab]);
  const agents = React.useMemo<EditorAgents | undefined>(() => {
    if (!agentsOn) return undefined;
    // Only "any of my agents" means none of the workspace's agents is in use; it may still be connected over MCP.
    return {
      choices: agentChoices,
      requests: agentRequests,
      connectHref: '/admin/my-agents',
      onAsk: async (request) => {
        const made = await adapter.askAgent!(id, request);
        setAgentRequests((prev) => [made, ...prev.filter((r) => r.id !== made.id)]);
      },
      onStop: async (requestId) => {
        if (!adapter.stopAgentRequest) return;
        const now = await adapter.stopAgentRequest(requestId);
        setAgentRequests((prev) => prev.map((r) => (r.id === now.id ? now : r)));
      },
    };
  }, [agentsOn, agentChoices, agentRequests, adapter, id]);

  // M7: saved blocks. The library loads once; a block saved here joins it at once.
  const savedOn = !!adapter.savedBlocks && !issuingMode;
  const [savedBlocks, setSavedBlocks] = React.useState<SavedBlock[] | undefined>(undefined);
  React.useEffect(() => {
    if (!savedOn) return;
    let live = true;
    adapter.savedBlocks!().then((list) => live && setSavedBlocks(list)).catch(() => undefined);
    return () => {
      live = false;
    };
  }, [savedOn, adapter]);
  // Plugins' labels in the reader's language: the page's own `lang`.
  const language: 'en' | 'ar' = typeof window !== 'undefined' && window.document.documentElement.lang.startsWith('ar') ? 'ar' : 'en';
  const editorServices = React.useMemo<EditorServices | undefined>(() => {
    // M7, E.19: switching a plugin on from its placeholder reloads what the editor knows.
    const enablePlugin = services?.enablePlugin
      ? async (plugin: string) => {
          await services.enablePlugin!(plugin);
          const next = await adapter.loadServices?.(id);
          if (next) setServices(next);
        }
      : undefined;
    // Only when plugins add blocks: otherwise the services pass through unchanged.
    const base = services?.pluginBlocks ? { ...services, language, ...(enablePlugin ? { enablePlugin } : {}) } : services;
    if (!savedOn) return base;
    return {
      ...base,
      savedBlocks: savedBlocks ?? [],
      canShareSavedBlocks: canManageLibrary,
      ...(adapter.saveBlock
        ? {
            saveBlock: async (block) => {
              const saved = await adapter.saveBlock!(block);
              setSavedBlocks((prev) => [...(prev ?? []).filter((b) => b.id !== saved.id), saved]);
              return saved;
            },
          }
        : {}),
    };
  }, [savedOn, services, savedBlocks, canManageLibrary, adapter, id, language]);

  const showPreview = React.useCallback(
    async (record: string | null) => {
      if (!adapter.preview) return;
      const next = await adapter.preview(id, record);
      setPreview(next);
      setPreviewRecord(record);
    },
    [adapter, id]
  );

  const exportPdf = React.useCallback(
    (record: string | null) => {
      if (!adapter.exportPdf || !doc) return;
      void adapter.exportPdf(id, record, doc.title);
    },
    [adapter, id, doc]
  );

  const findRecords = React.useCallback(
    (query: string): Promise<RecordChoice[]> => (recordType && adapter.findRecords ? adapter.findRecords(recordType, query) : Promise.resolve([])),
    [adapter, recordType]
  );

  // Issuing: the preview is on from the start, with the record the person came
  // with; a template bound to a record type and opened without one asks for it.
  React.useEffect(() => {
    if (!issuingMode || !doc || !printed || previewStarted.current) return;
    previewStarted.current = true;
    if (recordType && !issueRecord) setPickerFor('preview');
    else void showPreview(recordType ? issueRecord : null).catch(() => undefined);
  }, [issuingMode, doc, printed, recordType, issueRecord, showPreview]);

  const ownFields = React.useMemo(() => doc?.ownFields ?? [], [doc?.ownFields]);
  const filledValues = React.useMemo(
    () =>
      Object.fromEntries(
        ownFields.map((f) => [f.key, (ownValues[f.key] ?? '').trim()] as const).filter(([, v]) => v !== '')
      ),
    [ownFields, ownValues]
  );

  // The own fields' values join the record's in the preview chips as they are typed.
  const shownPreview = React.useMemo(() => {
    if (!preview) return preview;
    if (issuingMode) {
      const own = Object.fromEntries(Object.entries(filledValues).map(([k, v]) => [`template.${k}`, v]));
      // No record type: the sheet shows what is typed above it, so it says that.
      return recordType
        ? { ...preview, values: { ...preview.values, ...own } }
        : { ...preview, label: preview.label || labels.typedValues, values: { ...preview.values, ...own }, noRecord: true };
    }
    // Preview with no record to preview with (a template without a record
    // type): every one of its own fields came back empty and showed on the
    // error tint, though each has an example. Show the examples, and say so.
    if (recordType || previewRecord !== null) return preview;
    const samples: Record<string, string> = {};
    for (const group of template?.fields ?? []) {
      for (const field of group.items) if (field.sample) samples[field.path] = field.sample;
    }
    for (const field of ownFields) if (field.sample) samples[`template.${field.key}`] = field.sample;
    const values = { ...preview.values };
    for (const [path, sample] of Object.entries(samples)) {
      if (values[path] === null || values[path] === undefined || values[path] === '') values[path] = sample;
    }
    return { ...preview, label: preview.label || labels.exampleValues, values, examples: true, noRecord: true };
  }, [issuingMode, preview, filledValues, recordType, previewRecord, template, ownFields, labels.exampleValues, labels.typedValues]);

  /** A field path from a refusal, in the template's own words. */
  const fieldName = React.useCallback(
    (path: string) => {
      const key = path.startsWith('template.') ? path.slice('template.'.length) : null;
      const own = key !== null ? ownFields.find((f) => f.key === key) : undefined;
      if (own) return own.label || own.key;
      return template?.fields.flatMap((g) => g.items).find((f) => f.path === path)?.label ?? path;
    },
    [ownFields, template]
  );

  const doIssue = React.useCallback(async () => {
    if (!issue || !adapter.issue || !doc) return;
    setRefusal(null);
    // The document would carry the last title that was saved, not the one on the screen.
    if (titleProblem) {
      setRefusal({ message: `${titleProblem.why} ${titleProblem.over}`, missing: [] });
      return;
    }
    setIssuing(true);
    try {
      // A letter is issued as it is now: its draft has to be on the server first.
      if (doc.kind !== 'template') await flushNow();
      const result = await adapter.issue(id, { record: recordType ? previewRecord : null, values: filledValues });
      if (result.ok) {
        issue.onIssued(result.documentId);
        return;
      }
      setRefusal({ message: result.message, missing: result.missing.map(fieldName) });
    } catch {
      setRefusal({ message: t('blockEditor.issue.failed', 'The document wasn’t issued. Try again.'), missing: [] });
    } finally {
      setIssuing(false);
    }
  }, [issue, adapter, doc, id, recordType, previewRecord, filledValues, flushNow, fieldName, t, titleProblem]);

  const editCopy = React.useCallback(async () => {
    if (!issue || !adapter.copyForIssue) return;
    setRefusal(null);
    setCopying(true);
    try {
      const copyId = await adapter.copyForIssue(id);
      issue.onEditCopy(copyId, recordType ? previewRecord : null);
    } catch {
      setRefusal({ message: t('blockEditor.issue.copyFailed', 'The copy to edit wasn’t made. Try again.'), missing: [] });
      setCopying(false);
    }
  }, [issue, adapter, id, recordType, previewRecord, t]);

  // The letterhead's end side: the record's own required field (its number) and today.
  const pageFields = React.useMemo(() => {
    if (!template) return undefined;
    const all: FieldDef[] = template.fields.flatMap((g) => g.items);
    const reference = recordType ? template.fields[0]?.items.find((f) => f.required) : undefined;
    return { reference, date: all.find((f) => f.path === 'today') };
  }, [template, recordType]);

  // The letterhead the theme asks for: its lines in its order, and its logo (E.44, stage 6.2).
  const letterhead = React.useMemo(
    () => (template ? themedLetterhead(template.letterhead, theme?.tokens, template.letterheadParts, template.logos) : undefined),
    [template, theme]
  );

  if (loadError) {
    return (
      <div role="alert" className="grid h-full place-items-center p-6 text-center">
        <div className="grid max-w-sm gap-3">
          <p className="m-0 text-lg font-semibold">{t('blockEditor.loadFailed.title', 'This document didn’t open')}</p>
          <p className="m-0 text-muted-foreground">
            {t('blockEditor.loadFailed.description', 'It may have been deleted, or you may not have access to it. Check the address, or try again.')}
          </p>
          <div className="flex justify-center gap-2">
            {onBack && (
              <Button variant="ghost" onClick={onBack}>
                {labels.back}
              </Button>
            )}
            <Button onClick={() => setLoadCount((n) => n + 1)}>{t('blockEditor.loadFailed.retry', 'Try again')}</Button>
          </div>
        </div>
      </div>
    );
  }

  if (!doc) {
    return <div aria-busy="true" className="h-full bg-background" />;
  }

  return (
    // A column, not a grid: an empty first row must take no space whatever classes the host app generates.
    <div className="flex h-full flex-col">
      {conflict ? (
        <div role="alert" className="flex items-center gap-3 border-b border-border bg-warning-tint px-4 py-2 text-sm">
          <span className="flex-1">
            {t(
              'blockEditor.conflict.message',
              'Someone else saved this document while you were editing. Your recent changes are still here but aren’t saved.'
            )}
          </span>
          <Button size="sm" variant="outline" onClick={loadNewer}>
            {t('blockEditor.conflict.reload', 'Load the newer version')}
          </Button>
        </div>
      ) : refusedWhy !== null ? (
        <div role="alert" className="border-b border-border bg-warning-tint px-4 py-2 text-sm">
          {t('blockEditor.saveRefused', 'Your latest changes aren’t saved. {reason}', { reason: refusedWhy })}
        </div>
      ) : null}
      {!conflict && issuingMode && printed && adapter.issue ? (
        <IssueBar
          recordType={recordType ? (services?.recordTypes?.find((r) => r.key === recordType)?.label ?? recordType) : null}
          recordLabel={previewRecord ? (preview?.label ?? null) : null}
          onChangeRecord={recordType && adapter.findRecords ? () => setPickerFor('preview') : undefined}
          fields={ownFields}
          values={ownValues}
          onValue={(key, value) => {
            setOwnValues((prev) => ({ ...prev, [key]: value }));
            setRefusal(null);
          }}
          onIssue={() => void doIssue()}
          issuing={issuing}
          canIssue={!notPublished && !conflict && (!recordType || !!previewRecord)}
          onEditCopy={doc.kind === 'template' && adapter.copyForIssue && !notPublished ? () => void editCopy() : undefined}
          copying={copying}
          notice={
            notPublished
              ? t('blockEditor.issue.notPublished', 'This template hasn’t been published, so no document can be issued from it yet.')
              : null
          }
          refusal={refusal}
        />
      ) : null}
      <div className="min-h-0 flex-1">
        <DocEditor
          key={loadCount}
          document={doc}
          onChange={onChange}
          canEdit={editCapable && !conflict}
          mode={mode}
          onModeChange={setMode}
          back={onBack ? { label: labels.back, onClick: back } : undefined}
          path={path}
          save={save}
          titleProblem={titleProblem}
          onCommandPalette={onCommandPalette}
          labels={labels}
          collab={collab}
          agents={agents}
          services={editorServices}
          theme={theme?.tokens ?? null}
          headerActions={
            <>
              {/* WHIT-785: the theme picker, on printed kinds the person may edit, not while issuing. */}
              {printed && editCapable && !issuingMode && themeChoices.length > 0 && (
                <ThemePicker
                  value={doc.theme}
                  themes={themeChoices}
                  disabled={conflict}
                  onChange={(next) => onChange({ ...doc, theme: next })}
                />
              )}
              {headerActions}
            </>
          }
          {...(printed && template
            ? {
                fields: template.fields,
                letterhead,
                pageFields,
                preview: shownPreview,
                // Issuing a letter: edit with the record's values showing (M4c).
                editWhilePreviewing: issuingMode && doc.kind !== 'template',
                hideToolbar: issuingMode && doc.kind === 'template',
                onPreview: adapter.preview ? () => (recordType ? setPickerFor('preview') : void showPreview(null)) : undefined,
                // While issuing the preview stays on: it is what will be issued.
                onClosePreview: issuingMode
                  ? undefined
                  : () => {
                      setPreview(null);
                      setPreviewRecord(null);
                    },
                // E.43: a label sheet prints labels, one per record or CSV row, not one PDF.
                onExportPdf:
                  adapter.exportPdf && doc.kind !== 'label'
                    ? () => (recordType && !previewRecord ? setPickerFor('pdf') : exportPdf(previewRecord))
                    : undefined,
                onPrintLabels: adapter.printLabels && doc.kind === 'label' ? () => setPrintingLabels(true) : undefined,
                // Publish is not offered while issuing: Issue is the one main action.
                publish:
                  !issuingMode && adapter.publishCheck && adapter.publish
                    ? {
                        publishedVersion,
                        check: async () => {
                          await flushNow();
                          return adapter.publishCheck!(id);
                        },
                        publish: async () => {
                          await flushNow();
                          setPublishedVersion(await adapter.publish!(id, version.current));
                        },
                      }
                    : undefined,
              }
            : {})}
        />
      </div>
      <ConfirmAction
        open={leaving}
        onOpenChange={setLeaving}
        title={t('savedBlocks.leaveTitle', 'Leave without saving?')}
        description={t('savedBlocks.leaveUnsaved', 'Leave without saving your changes?')}
        confirmLabel={t('savedBlocks.leaveConfirm', 'Leave')}
        cancelLabel={t('savedBlocks.leaveCancel', 'Keep editing')}
        variant="destructive"
        onConfirm={() => onBack?.()}
      />
      {printed && template && adapter.printLabels && doc.kind === 'label' && (
        <PrintLabelsDialog
          open={printingLabels}
          onOpenChange={setPrintingLabels}
          fields={
            doc.ownFields?.length
              ? [
                  ...template.fields,
                  {
                    group: labels.fieldsThisTemplate,
                    items: doc.ownFields.map((f) => ({ path: `template.${f.key}`, label: f.label, sample: f.sample })),
                  },
                ]
              : template.fields
          }
          findRecords={findRecords}
          canUseRecords={!!recordType && !!adapter.findRecords}
          onPrint={(source) => adapter.printLabels!(id, source, doc.title)}
        />
      )}
      {recordType && (
        <RecordPicker
          open={pickerFor !== null}
          onOpenChange={(open) => !open && setPickerFor(null)}
          title={
            pickerFor === 'pdf'
              ? t('blockEditor.recordPicker.pdfTitle', 'Print with a record')
              : issuingMode
                ? t('blockEditor.recordPicker.issueTitle', 'Issue for a record')
                : t('blockEditor.recordPicker.title', 'Preview with a record')
          }
          find={findRecords}
          onPick={(choice) => (pickerFor === 'pdf' ? exportPdf(choice.ref) : void showPreview(choice.ref))}
        />
      )}
    </div>
  );
}
