'use client';

import { useCallback, useMemo, useState } from 'react';
import { NoAccess } from '@/components/no-access';
import { ForbiddenError, throwUnlessOk } from '@/lib/forbidden';
import { TechnicalDetails } from '@whity/ui/display-preferences';
import { useAuth } from '@/lib/auth-context';
import { useToast } from '@/lib/toast-context';
import { useFetch } from '@/hooks/useFetch';
import { fetchAllPagesTyped } from '@/lib/api/fetch-all-pages';
import { api, apiFetch } from '@/lib/api/client';
import { labelRequestKey, resolveLabels } from '@/lib/api/resolve-labels';
import { AdminHeader } from '@/components/admin/admin-header';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { Button } from '@whity/ui/button';
import { IconChevronDown, IconFilePlus, IconFolder, IconStar } from '@tabler/icons-react';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@whity/ui/sheet';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@whity/ui/select';
import { useTranslation } from '@whity/features/i18n';
import { useLocalizedUnits, type UnitNames } from '@/hooks/useLocalizedUnits';
import { formNameFrom } from '@/lib/documents/template-name';
import { useDateDisplay } from '@whity/features/datetime';
import { useRouter } from 'next/navigation';
import { useCapabilities } from '@/hooks/useCapabilities';
import { DOCUMENTS_ISSUE } from '@/lib/capabilities';
import { issueHref } from '@/lib/documents/issue';
import {
  CreateDocumentDialog,
  type CreatableTemplate,
} from '@/components/documents/create-document-dialog';
import { ViewRail, viewLabel, viewDescription } from './view-rail';
import { LibraryToolbar } from './library-toolbar';
import { DocumentGrid } from './document-grid';
import { DocumentNumber, DocumentStateBadge, DocumentActions,
  DocumentTitle,
  StarButton,
  type DocumentItemHandlers, } from './document-item';
import {
  CreateCollectionDialog,
  DeleteCollectionDialog,
  FileIntoCollectionDialog,
  RenameCollectionDialog,
} from './collection-dialogs';
import { useLibraryEmptyState } from './library-empty-state';
import type {
  AppliedSort,
  DocumentCollection,
  DocumentListResponse,
  DocumentRow,
  DocumentSortField,
  DocumentView,
  DocumentViewsResponse,
  LibraryLayout,
  SortDirection,
} from './types';
import { useNewIntent } from '@/lib/commands/new-intent';

/**
 * The document library (#947 item 5) — a Drive-shaped browser over documents
 * that stores no folder tree.
 *
 * WHY THERE IS NO TREE ON THIS SCREEN
 * -----------------------------------
 * A document raised centrally and needed by fifteen units has no single home.
 * Store a tree and you must duplicate the row, file it once and make it
 * undiscoverable from the other fourteen, or add shortcuts — the same admission
 * written twice — and then maintain the whole thing as the organisation changes.
 * So every folder in the rail is a QUERY the server names, and the only stored
 * thing is the user's own filing: collections, which claim nothing about where a
 * document lives.
 *
 * A FOLDER IS NOT A DIRECTORY, AND THIS SCREEN MUST NOT IMPLY OTHERWISE
 * ---------------------------------------------------------------------
 * The browser shape this change adds — a list/grid switch, a sort, per-row
 * filing — is borrowed from a file manager, and a file manager's central claim
 * is CONTAINMENT: a file is in exactly one place, and moving it out of one
 * place puts it in another. Nothing here works that way, and every control was
 * chosen so that it cannot be read as if it did.
 *
 *  - One document appears in SEVERAL folders at once. "Awaiting me", "Passed
 *    through my unit" and "All documents" can all list the same row, truthfully.
 *  - There is no move, no cut/paste, and no drag between rail entries. The only
 *    two writes on a row are the star and "Add to collection…", and both are
 *    ADDITIVE — the wording is "add to", never "move to", and every dialog says
 *    out loud that filing changes nothing about where the document lives or who
 *    else can see it.
 *  - "Remove from this collection" is offered only INSIDE a collection, where
 *    the thing being removed from is a list somebody wrote. It is never offered
 *    in a derived folder, because there is nothing there to remove a document
 *    from: a person who "removed" something from "Awaiting me" would expect that
 *    to mean they had dealt with it, and it cannot mean that. What empties that
 *    folder is acting on the document, on the record page.
 *  - There are no breadcrumbs, deliberately, and this is the control most
 *    obviously suggested by the words "browse like a file manager". A breadcrumb
 *    asserts a PATH — that this folder is inside that one, and that the document
 *    is inside this one. Both halves are false here: the rail is flat, and the
 *    folders overlap rather than nest. The rail's own selected entry plus the
 *    sentence under it says which query is running, which is the true version of
 *    what a breadcrumb would have said falsely.
 *
 * THE RAIL IS SERVER-DRIVEN, AND THAT IS THE POINT
 * ------------------------------------------------
 * This screen does not know which folders exist. It renders what
 * `GET /api/v1/documents/views` returns, which is the folders this installation
 * can actually COMPUTE. The three routing-derived folders proved it: they were
 * registered server-side in #995 and appeared here with no change to this file.
 * A hardcoded rail would have needed editing, and would have shipped three empty
 * folders in the meantime — an empty "Awaiting me" states "nothing awaits you",
 * which is false, unfalsifiable from the outside, and indistinguishable from
 * having nothing to do.
 *
 * THE FOUR WAYS THIS SCREEN SHOWS NOTHING, AND WHY THEY LOOK DIFFERENT
 * -------------------------------------------------------------------
 * #987 built a three-way distinction into the rail and it is undone in one line
 * by a tidy empty state. Held apart here as:
 *
 *  1. A folder whose facts this installation does not record is ABSENT — the
 *     server never sends it, the rail renders nothing for it, and the footnote
 *     names the missing fact source in prose that is not clickable.
 *  2. A folder this caller cannot ANCHOR is listed, DISABLED, carrying the
 *     server's own reason (422 on request, surfaced verbatim below).
 *  3. A folder that matched nothing is an ordinary empty state — and
 *     {@link libraryEmptyState} splits that further, because "the folder is
 *     empty", "your search matched nothing" and "what you filed is no longer
 *     readable" are three different facts.
 *  4. A control the caller cannot USE is disabled with its reason, never hidden
 *     (#951): renaming the built-in starred collection, reversing the default
 *     order, filing when the collection list could not be read.
 *
 * WHAT IS NOT REUSED, AND WHY
 * ---------------------------
 * The `dataTable` and `ouScopePicker` BLOCK TYPES exist in the SDK's
 * BlockContract, and they are for plugin-declared screens: a plugin ships no
 * JavaScript and describes its UI as data for the block renderer to interpret.
 * This is a core admin page, so it composes the same underlying components
 * directly — `DataTable` in server-pagination mode, the OU list — exactly as the
 * roles, users and tag-group pages do.
 */

/** The tenant's own units, for the anchor selector. */
interface OuOption extends UnitNames {
  id: number;
  parent_id: number | null;
}

const DEFAULT_VIEW = 'all';

/**
 * Where the layout choice is remembered.
 *
 * `wc:<screen>:<thing>`, the convention the units and relations screens already
 * use. localStorage rather than a profile column because core has no per-user
 * preference store, and a migration plus an endpoint to remember a two-state
 * toggle would be a schema change to record something nobody misses on a new
 * machine. The consequence is stated rather than hidden: this follows the
 * BROWSER, not the account.
 */
const LAYOUT_STORAGE_KEY = 'wc:document-library:layout';

function storedLayout(): LibraryLayout {
  if (typeof window === 'undefined') {
    return 'list';
  }
  // A try/catch because a browser with site data blocked THROWS on access
  // rather than returning null, and a library that fails to render because it
  // could not read a cosmetic preference is worse than one that opens as a list.
  try {
    return window.localStorage.getItem(LAYOUT_STORAGE_KEY) === 'grid' ? 'grid' : 'list';
  } catch {
    return 'list';
  }
}

/** A collection as a chip under the Folder button (phone, PwLibrary). */
function CollectionChip({
  selected,
  disabled,
  onClick,
  children,
}: {
  selected: boolean;
  disabled?: boolean;
  onClick: () => void;
  children: React.ReactNode;
}) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={disabled}
      aria-pressed={selected}
      className={[
        'flex min-h-11 items-center gap-1.5 whitespace-nowrap rounded-full border px-4 text-sm transition-colors',
        selected
          ? 'border-primary bg-primary-tint text-primary'
          : 'border-border bg-background text-foreground hover:bg-muted',
        disabled ? 'cursor-not-allowed opacity-50' : '',
      ].join(' ')}
    >
      {children}
    </button>
  );
}

export default function DocumentLibraryPage() {
  const { user } = useAuth();
  const { addToast } = useToast();
  const t = useTranslation('documents');
  const dates = useDateDisplay();
  const router = useRouter();
  // UI hints only — the server is authoritative on both. `has()` fails CLOSED, so
  // a payload it could not parse hides the New button rather than dangling an
  // affordance that 403s on submit.
  const { has: hasCapability } = useCapabilities();

  const [viewKey, setViewKey] = useState(DEFAULT_VIEW);
  // On a phone the folder rail is a bottom sheet behind the Folder button above
  // the list (PwLibrary), so the documents come first; choosing a folder closes
  // it.
  const [railOpen, setRailOpen] = useState(false);
  const [collectionId, setCollectionId] = useState<number | null>(null);
  const [anchorOuId, setAnchorOuId] = useState<number | null>(null);
  const [page, setPage] = useState(1);
  // Two pieces of state for one box: `search` is what is typed, `appliedSearch`
  // is what has been sent. Refetching per keystroke would issue a request per
  // character against a table that can be large, and debouncing here would make
  // the URL and the results disagree for a few hundred milliseconds.
  const [search, setSearch] = useState('');
  const [appliedSearch, setAppliedSearch] = useState('');

  // Sort. `sortDirection` is null until the caller overrides it, because the
  // DEFAULT direction belongs to the server: A→Z for the text columns,
  // newest-first for the date. Holding a client-side default here would make one
  // of the three columns open the wrong way round, and holding the server's rule
  // in two places would let them drift.
  const [sortField, setSortField] = useState<DocumentSortField | null>(null);
  const [sortDirection, setSortDirection] = useState<SortDirection | null>(null);

  const [layout, setLayout] = useState<LibraryLayout>(storedLayout);

  const [creatingDocument, setCreatingDocument] = useState(false);
  // ⌘K `/new document` (WHIT-1069) opens the same dialog as New document.
  useNewIntent('document', () => setCreatingDocument(true));
  const [creatingCollection, setCreatingCollection] = useState(false);
  const [newCollectionName, setNewCollectionName] = useState('');
  const [renamingCollection, setRenamingCollection] = useState<DocumentCollection | null>(null);
  const [renameName, setRenameName] = useState('');
  const [deletingCollection, setDeletingCollection] = useState<DocumentCollection | null>(null);
  const [filingDocument, setFilingDocument] = useState<DocumentRow | null>(null);
  const [busy, setBusy] = useState(false);

  // ── the rail ────────────────────────────────────────────────────────────

  const views = useFetch<DocumentViewsResponse>(async () => {
    const { data, response } = await api.GET('/api/v1/documents/views');
    throwUnlessOk(response, t('organizer.error.views', 'Failed to load the document folders'));
    return data as unknown as DocumentViewsResponse;
  }, []);

  const collections = useFetch<DocumentCollection[]>(async () => {
    const { data, response } = await api.GET('/api/v1/document-collections');
    if (!response.ok) {
      throw new Error(t('organizer.error.collections', 'Failed to load your collections'));
    }
    const body = data as unknown as { data?: DocumentCollection[] };
    return body.data ?? [];
  }, []);

  /**
   * The published editor templates the caller may issue a document from.
   *
   * SERVER-FILTERED, and this screen deliberately does not filter again: the
   * list route applies `DocumentAccessPolicy` row by row, so a template gated
   * behind a permission tag or filed at a unit the caller has no standing in is
   * absent from the payload. Only the published-version filter is applied here,
   * because a document is issued from the published version and a template
   * that has none cannot issue one (the create route answers 409).
   *
   * Record type names come from the embeds catalogue, best effort: when it
   * cannot be read the picker shows the type's key.
   */
  const templates = useFetch<CreatableTemplate[]>(async () => {
    const [{ data, response }, catalogue] = await Promise.all([
      api.GET('/api/v1/document-sources', { params: { query: { kind: 'template' } } }),
      api.GET('/api/v1/document-embeds').catch(() => null),
    ]);
    if (!response.ok) {
      throw new Error(t('organizer.error.templates', 'Failed to load the full template list'));
    }
    const body = data as unknown as {
      data?: {
        id: number;
        title?: string;
        record_type?: string | null;
        published_version?: number | null;
      }[];
    };
    const typeNames = new Map<string, string>();
    if (catalogue?.response.ok) {
      const parsed = (catalogue.data ?? null) as unknown as {
        data?: { record_types?: { key: string; label: string }[] };
      } | null;
      for (const type of parsed?.data?.record_types ?? []) typeNames.set(type.key, type.label);
    }
    return (body.data ?? [])
      .filter((row) => row.published_version !== null && row.published_version !== undefined)
      .map((row) => ({
        id: row.id,
        title: row.title || t('organizer.untitledTemplate', 'Untitled template'),
        recordType: row.record_type || null,
        recordTypeLabel: row.record_type ? (typeNames.get(row.record_type) ?? null) : null,
      }));
  }, []);

  const ous = useFetch<OuOption[]>(async () => {
    // A partial walk is reported rather than presented as the whole tree: an
    // anchor list missing units silently scopes somebody's folder to less than
    // they asked for.
    const result = await fetchAllPagesTyped<OuOption>((query) =>
      api.GET('/api/v1/ous', { params: { query } })
    );
    if (!result.complete) {
      throw new Error(t('organizer.error.ous', 'Failed to load the full unit list'));
    }
    return result.items;
  }, []);
  const units = useLocalizedUnits(ous.data);

  const selectedView: DocumentView | null = useMemo(() => {
    const all = views.data?.data ?? [];
    return all.find((v) => v.key === viewKey) ?? null;
  }, [views.data, viewKey]);

  // Memoised so the `?? []` does not mint a new array every render and
  // invalidate the two useMemos below (which the lint rule catches, and which
  // would recompute the rail's props on every keystroke in the search box).
  const collectionList = useMemo(() => collections.data ?? [], [collections.data]);

  // The phone's chips: Starred first (it is a folder), then the person's own
  // collections.
  const starredView = useMemo(
    () => (views.data?.data ?? []).find((v) => v.key === 'starred') ?? null,
    [views.data]
  );
  const phoneCollections = useMemo(
    () => collectionList.filter((c) => c.system_key === null),
    [collectionList]
  );

  const starredCollection = useMemo(
    () => collectionList.find((c) => c.system_key === 'starred') ?? null,
    [collectionList]
  );

  const openCollection = useMemo(
    () => collectionList.find((c) => c.id === collectionId) ?? null,
    [collectionList, collectionId]
  );

  // ── the page of documents ───────────────────────────────────────────────

  const documents = useFetch<DocumentListResponse>(async () => {
    const query: {
      view: string;
      page: number;
      ou_id?: number;
      collection_id?: number;
      q?: string;
      sort?: string;
      direction?: string;
    } = { view: viewKey, page };
    if (anchorOuId !== null) query.ou_id = anchorOuId;
    if (collectionId !== null) query.collection_id = collectionId;
    if (appliedSearch !== '') query.q = appliedSearch;
    if (sortField !== null) {
      query.sort = sortField;
      // Sent only when the caller overrode it. The server refuses `direction`
      // without `sort` for a reason worth honouring here rather than working
      // around: the unnamed default order is a surrogate key, and reversing it
      // would publish that key as a sortable column.
      if (sortDirection !== null) query.direction = sortDirection;
    }

    const { data, error, response } = await api.GET('/api/v1/documents', { params: { query } });
    if (response.status === 403) throw new ForbiddenError();
    if (!response.ok) {
      // A 422 carries the server's own reason — "you do not belong to an
      // organizational unit" — and surfacing it verbatim is the point: a
      // generic "failed to load" would put this screen back in the position
      // #951 describes, where three unrelated causes read the same.
      const body = (error ?? null) as { error?: string } | null;
      throw new Error(body?.error ?? t('organizer.error.list', 'Failed to load documents'));
    }
    return data as unknown as DocumentListResponse;
  }, [viewKey, collectionId, anchorOuId, page, appliedSearch, sortField, sortDirection]);

  // Who these rows name, sent with the page (S5), so no directory is needed.
  const people = useMemo(() => documents.data?.people ?? {}, [documents.data]);

  // The units this page of rows was raised from, named through the label
  // endpoint on the `documents` surface (#1019). Naming them needs documents:read,
  // which this screen already requires, not ous:read: the full unit list above is
  // only the anchor picker's catalogue.
  const pageUnitIds = useMemo(
    () =>
      (documents.data?.data ?? [])
        .map((row) => row.origin_ou_id)
        .filter((id): id is number => id !== null && id !== undefined),
    [documents.data]
  );
  const pageUnitKey = labelRequestKey({ ous: pageUnitIds });
  const unitLabels = useFetch(
    () => resolveLabels(apiFetch, 'documents', { ous: pageUnitIds }),
    [pageUnitKey]
  );

  // `refetch` is stable (useFetch memoises it with no deps); the fetch RESULT
  // object is not, so the mutations below depend on these rather than on
  // `documents`/`collections` and are not rebuilt on every render.
  const refetchDocuments = documents.refetch;
  const refetchCollections = collections.refetch;

  // Every navigation resets the page in the SAME event that changes the folder,
  // rather than in an effect reacting to it. Page 4 of one folder is rarely page
  // 4 of the next, and a stale page number renders an empty table that reads as
  // an empty folder — but doing it in an effect means a render with the new
  // folder and the old page, so the wrong page is fetched and then thrown away.
  const selectView = useCallback((key: string) => {
    setViewKey(key);
    setCollectionId(null);
    setPage(1);
    setRailOpen(false);
  }, []);

  const selectCollection = useCallback((id: number) => {
    setViewKey('collection');
    setCollectionId(id);
    setPage(1);
    setRailOpen(false);
  }, []);

  const selectAnchor = useCallback((ouId: number | null) => {
    setAnchorOuId(ouId);
    setPage(1);
  }, []);

  const applySearch = useCallback((term: string) => {
    setAppliedSearch(term);
    setPage(1);
  }, []);

  const changeSortField = useCallback((field: DocumentSortField | null) => {
    setSortField(field);
    // Cleared, not carried over: `desc` means newest-first on a date and Z→A on
    // a title, so keeping the previous direction across a field change hands the
    // caller an order they did not ask for. Null lets the server apply the
    // default for the new field, and the response says which it chose.
    setSortDirection(null);
    setPage(1);
  }, []);

  const chooseLayout = useCallback((next: LibraryLayout) => {
    setLayout(next);
    try {
      window.localStorage.setItem(LAYOUT_STORAGE_KEY, next);
    } catch {
      // Site data blocked. The choice still applies for this visit; only
      // remembering it fails, and refusing to switch layout would be a worse
      // answer to a storage problem.
    }
  }, []);

  // The order the server APPLIED, which is what the direction control reflects.
  // Falling back to the requested field with `desc` covers the first render only.
  const appliedSort: AppliedSort = documents.data?.sort ?? {
    field: sortField,
    direction: sortDirection ?? 'desc',
  };

  const toggleSortDirection = useCallback(() => {
    setSortDirection(appliedSort.direction === 'asc' ? 'desc' : 'asc');
    setPage(1);
  }, [appliedSort.direction]);

  // ── mutations ───────────────────────────────────────────────────────────

  /**
   * One place for every write on this screen.
   *
   * Each of them is: disable the controls, call, surface the server's own
   * sentence on failure, refresh what the change can be seen in. Written once
   * because six copies of that shape is six chances for one of them to swallow
   * an error or to forget that a filing change also changes a rail count.
   */
  const mutate = useCallback(
    async (
      fallbackMessage: string,
      send: () => Promise<{ response: Response; error?: unknown }>
    ): Promise<boolean> => {
      setBusy(true);
      try {
        const { response, error } = await send();
        if (!response.ok) {
          const failure = (error ?? null) as { error?: string } | null;
          throw new Error(failure?.error ?? fallbackMessage);
        }
        refetchDocuments();
        // The rail shows a count and the starred collection may have just come
        // into existence — it is created on first star, not seeded.
        refetchCollections();
        return true;
      } catch (error) {
        addToast(error instanceof Error ? error.message : String(error), 'error');
        return false;
      } finally {
        setBusy(false);
      }
    },
    [addToast, refetchDocuments, refetchCollections]
  );

  const toggleStar = useCallback(
    (row: DocumentRow) => {
      const params = { params: { path: { id: row.id } } };
      void mutate(t('organizer.error.star', 'Failed to update the star'), () =>
        row.starred
          ? api.DELETE('/api/v1/documents/{id}/star', params)
          : api.PUT('/api/v1/documents/{id}/star', params)
      );
    },
    [mutate, t]
  );

  const createCollection = useCallback(async () => {
    const created = await mutate(
      t('organizer.error.createCollection', 'Failed to create the collection'),
      () => api.POST('/api/v1/document-collections', { body: { name: newCollectionName } })
    );
    if (created) {
      setCreatingCollection(false);
      setNewCollectionName('');
    }
  }, [mutate, newCollectionName, t]);

  const renameCollection = useCallback(async () => {
    if (renamingCollection === null) return;
    const renamed = await mutate(
      t('organizer.error.renameCollection', 'Failed to rename the collection'),
      () =>
        api.PATCH('/api/v1/document-collections/{id}', {
          params: { path: { id: renamingCollection.id } },
          body: { name: renameName },
        })
    );
    if (renamed) {
      setRenamingCollection(null);
    }
  }, [mutate, renamingCollection, renameName, t]);

  const deleteCollection = useCallback(async () => {
    if (deletingCollection === null) return;
    const deleted = await mutate(
      t('organizer.error.deleteCollection', 'Failed to delete the collection'),
      () =>
        api.DELETE('/api/v1/document-collections/{id}', {
          params: { path: { id: deletingCollection.id } },
        })
    );
    if (deleted) {
      // The open folder just stopped existing. Navigating away is the honest
      // move: leaving `collection_id` pointing at a deleted row would answer
      // 404, which reads as "you cannot open collections".
      if (collectionId === deletingCollection.id) {
        selectView(DEFAULT_VIEW);
      }
      setDeletingCollection(null);
    }
  }, [mutate, collectionId, deletingCollection, selectView, t]);

  const toggleFiling = useCallback(
    (targetCollectionId: number, next: boolean) => {
      if (filingDocument === null) return;
      const params = { params: { path: { id: targetCollectionId, documentId: filingDocument.id } } };
      void mutate(t('organizer.error.file', 'Failed to change what this document is filed in'), () =>
        next
          ? api.PUT('/api/v1/document-collections/{id}/documents/{documentId}', params)
          : api.DELETE('/api/v1/document-collections/{id}/documents/{documentId}', params)
      );
    },
    [mutate, filingDocument, t]
  );

  const removeFromOpenCollection = useCallback(
    (row: DocumentRow) => {
      if (collectionId === null) return;
      void mutate(t('organizer.error.unfile', 'Failed to remove the document from this collection'), () =>
        api.DELETE('/api/v1/document-collections/{id}/documents/{documentId}', {
          params: { path: { id: collectionId, documentId: row.id } },
        })
      );
    },
    [mutate, collectionId, t]
  );

  // ── rows ────────────────────────────────────────────────────────────────

  const ouName = useCallback(
    (ouId: number | null) => {
      if (ouId === null) {
        // Not "unknown": migration 108 records the absence of a unit as an
        // absence, and a raiser who belongs to none genuinely raised it from
        // nowhere.
        return t('organizer.table.noUnit', 'No unit');
      }
      // A bare `#4` rather than a guess when the name could not be read — and
      // the notice below says why, so an id in this column is never mistaken for
      // a unit whose name is missing. The anchor picker's list comes first for a
      // caller who holds `ous:read`, because it has the name in the reader's
      // language (#821). The label endpoint (#1019) gives the original name, and
      // is all a caller without `ous:read` has.
      return (
        units.find((ou) => ou.id === ouId)?.name ??
        unitLabels.data?.ous.get(ouId) ??
        `#${ouId}`
      );
    },
    [units, unitLabels.data, t]
  );

  // Filing needs the collection list — to show what is already true, and to
  // offer somewhere to file. When it could not be read the control is disabled
  // carrying that sentence rather than hidden (#951).
  const filingDisabledReason = collections.error
    ? t('organizer.error.collections', 'Failed to load your collections')
    : null;

  const itemHandlers: DocumentItemHandlers = useMemo(
    () => ({
      busy,
      filingDisabledReason,
      onToggleStar: toggleStar,
      onFileInto: setFilingDocument,
      // Offered ONLY inside an ordinary collection. In the starred folder the
      // star on the row already removes it, and two controls for one effect can
      // disagree on screen.
      onRemoveFromOpenCollection: collectionId !== null ? removeFromOpenCollection : undefined,
    }),
    [busy, filingDisabledReason, toggleStar, collectionId, removeFromOpenCollection]
  );

  const columns: DataTableColumn<DocumentRow>[] = useMemo(
    () => [
      {
        id: 'title',
        header: t('organizer.table.title', 'Document'),
        // No `enableSorting`. The shared table sorts CLIENT-side, which in
        // server-pagination mode would sort the twenty five rows it was handed
        // and present the result as a sorted library. Sorting is the toolbar's,
        // and it is the server's — see LibraryToolbar.
        cell: (row) => (
          <div className="flex min-w-0 items-center gap-2">
            <StarButton row={row} busy={busy} onToggleStar={toggleStar} />
            <div className="min-w-0">
              <DocumentTitle row={row} />
              <span dir="auto" className="block truncate text-sm text-muted-foreground">
                {row.number ? (
                  <>
                    <DocumentNumber number={row.number} />
                    {' · '}
                  </>
                ) : null}
                {(formNameFrom(row.template_name) !== null ? t('organizer.template.fromForm', 'Form: {name}', { name: formNameFrom(row.template_name) ?? '' }) : row.template_name)}
                <DocumentStateBadge row={row} />
              </span>
            </div>
          </div>
        ),
      },
      {
        id: 'created_by',
        header: t('organizer.table.raisedBy', 'Raised by'),
        cell: (row) => (
          <span dir="auto">
            {row.created_by === null
              ? '—'
              : row.created_by === user?.id
                ? t('organizer.table.you', 'You')
                : people[String(row.created_by)] ?? t('organizer.table.former', 'A former member')}
          </span>
        ),
      },
      {
        id: 'origin_ou_id',
        header: t('organizer.table.raisedFrom', 'Raised from'),
        cell: (row) => <span dir="auto">{ouName(row.origin_ou_id)}</span>,
      },
      // #1068: the "Created" column goes when this tenant hides dates. The
      // organizer is a file manager — title, template, unit and version count
      // are what a reader browses by — and the sort menu still offers "Date
      // created", which orders the rows without printing the value.
      ...dates.dateColumns<DocumentRow>([
        {
          id: 'created_at',
          header: t('organizer.table.issued', 'Issued'),
          value: (row) => row.created_at,
        },
      ]),
      {
        id: 'artifacts',
        phoneHide: (row) => row.artifacts.length < 2,
        header: t('organizer.table.versions', 'Versions'),
        // More than one artifact means the document has been re-rendered, and
        // every earlier one is still fetchable at its own URL (#947 item 1).
        cell: (row) => String(row.artifacts.length),
      },
    ],
    [busy, dates, ouName, people, t, toggleStar, user?.id]
  );

  const listError = documents.error;
  const rows = documents.data?.data ?? [];
  const pagination = documents.data?.pagination ?? null;

  const emptyState = useLibraryEmptyState({
    viewKey,
    collection: openCollection,
    starredCollectionExists: starredCollection !== null,
    searchApplied: appliedSearch !== '',
    total: pagination?.total ?? 0,
  });

  const tableLabel = t('organizer.table.label', 'Documents');

  return (
    <div>
      <AdminHeader
        title={t('organizer.title', 'Documents')}
        description={t(
          'organizer.description',
          'Every folder here is a saved search over your documents. Collections are your own; adding a document to one does not move it.'
        )}
        action={
          // Gated on `documents:issue`, the capability the create route
          // requires (editor M4c split it from render). Hidden rather than
          // disabled: a person who may not issue documents has nothing to act
          // on here (#951).
          hasCapability(DOCUMENTS_ISSUE) ? (
            <Button onClick={() => setCreatingDocument(true)}>
              <IconFilePlus className="me-2 size-4" aria-hidden />
              {t('organizer.new', 'New document')}
            </Button>
          ) : undefined
        }
      />

      <CreateDocumentDialog
        open={creatingDocument}
        onOpenChange={setCreatingDocument}
        templates={templates.data ?? []}
        templatesLoading={templates.loading}
        templatesError={templates.error}
        // Issuing happens in the editor (M4c): the published version, previewed
        // with the record, with the template's own fields and Issue.
        onChoose={(template) => router.push(issueHref(template.id))}
      />

      {views.forbidden || documents.forbidden ? (
        <NoAccess area={t('organizer.area', 'documents')} permission="documents:read" />
      ) : (
        views.error && (
          <p className="mb-4 rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive">
            {views.error}
          </p>
        )
      )}

      {!(views.forbidden || documents.forbidden) && (
      <div className="flex flex-col gap-4 md:flex-row md:gap-8">
        <div className="flex flex-col gap-3 md:hidden">
          <Button
            type="button"
            variant="outline"
            className="h-12 w-full justify-between"
            aria-haspopup="dialog"
            data-testid="folders-trigger"
            aria-expanded={railOpen}
            onClick={() => setRailOpen(true)}
          >
            <span className="flex min-w-0 items-center gap-2">
              <IconFolder size={20} aria-hidden className="shrink-0 text-primary" />
              <span className="flex min-w-0 flex-col items-start text-start leading-tight">
                <span className="text-xs text-muted-foreground">
                  {t('organizer.rail.folder', 'Folder')}
                </span>
                <span className="w-full truncate" dir="auto">
                  {openCollection !== null
                    ? openCollection.name
                    : selectedView
                      ? viewLabel(t, selectedView)
                      : t('organizer.view.all', 'All documents')}
                </span>
              </span>
            </span>
            <IconChevronDown size={16} aria-hidden className="shrink-0" />
          </Button>
          {(starredView !== null || phoneCollections.length > 0) && (
            <ul
              className="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1"
              aria-label={t('organizer.chips.label', 'Collections')}
            >
              {starredView !== null && (
                <li className="shrink-0">
                  <CollectionChip
                    selected={viewKey === 'starred' && collectionId === null}
                    disabled={!starredView.available}
                    onClick={() =>
                      viewKey === 'starred' ? selectView(DEFAULT_VIEW) : selectView('starred')
                    }
                  >
                    <IconStar size={14} aria-hidden />
                    {viewLabel(t, starredView)}
                  </CollectionChip>
                </li>
              )}
              {phoneCollections.map((collection) => (
                <li key={collection.id} className="shrink-0">
                  <CollectionChip
                    selected={collectionId === collection.id}
                    onClick={() =>
                      collectionId === collection.id
                        ? selectView(DEFAULT_VIEW)
                        : selectCollection(collection.id)
                    }
                  >
                    <span dir="auto">{collection.name}</span>
                  </CollectionChip>
                </li>
              ))}
            </ul>
          )}
        </div>
        <div className="hidden md:block">
        <ViewRail
          views={views.data?.data ?? []}
          groups={views.data?.groups ?? []}
          collections={collectionList}
          unavailableSubstrates={views.data?.unavailable_substrates ?? []}
          selectedViewKey={viewKey}
          selectedCollectionId={collectionId}
          onSelectView={selectView}
          onSelectCollection={selectCollection}
          onCreateCollection={() => setCreatingCollection(true)}
          createDisabledReason={filingDisabledReason}
        />
        </div>
        <Sheet open={railOpen} onOpenChange={setRailOpen}>
          <SheetContent
            side="bottom"
            closeLabel={t('organizer.rail.close', 'Close')}
            className="max-h-[85dvh] gap-3 overflow-y-auto rounded-t-2xl pb-[calc(1.25rem+env(safe-area-inset-bottom))] text-sm md:hidden"
            data-testid="folders-sheet"
          >
            <div aria-hidden className="mx-auto h-1 w-10 rounded-full bg-border" />
            <SheetHeader>
              <SheetTitle className="text-lg font-semibold">
                {t('organizer.rail.sheetTitle', 'Folders')}
              </SheetTitle>
              <SheetDescription className="sr-only">
                {t('organizer.rail.sheetDescription', 'Choose which folder of documents to show')}
              </SheetDescription>
            </SheetHeader>
            {units.length > 0 && (
              <div className="flex flex-col gap-1 text-sm">
                <span className="text-xs text-muted-foreground">
                  {t('organizer.anchor.label', 'Unit')}
                </span>
                <Select
                  value={anchorOuId === null ? '__mine__' : String(anchorOuId)}
                  onValueChange={(value) =>
                    selectAnchor(value === '__mine__' ? null : Number(value))
                  }
                >
                  <SelectTrigger
                    className="h-12 w-full"
                    aria-label={t('organizer.anchor.label', 'Unit')}
                  >
                    <SelectValue placeholder={t('organizer.anchor.mine', 'My own unit')} />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectItem value="__mine__">
                      {t('organizer.anchor.mine', 'My own unit')}
                    </SelectItem>
                    {units.map((ou) => (
                      <SelectItem key={ou.id} value={String(ou.id)}>
                        {ou.name}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
                <p className="text-xs text-muted-foreground">
                  {t('organizer.anchor.sheetHint', 'The unit applies to the folders that work by unit.')}
                </p>
              </div>
            )}
            <ViewRail
              roomy
              views={views.data?.data ?? []}
              groups={views.data?.groups ?? []}
              collections={collectionList}
              unavailableSubstrates={views.data?.unavailable_substrates ?? []}
              selectedViewKey={viewKey}
              selectedCollectionId={collectionId}
              onSelectView={selectView}
              onSelectCollection={selectCollection}
              onCreateCollection={() => {
                setRailOpen(false);
                setCreatingCollection(true);
              }}
              createDisabledReason={filingDisabledReason}
            />
          </SheetContent>
        </Sheet>

        <div className="min-w-0 flex-1">
          {/* The browser's chrome is offered only when there ARE folders.
              Found by opening this page as a user without `documents:read`: the
              rail came back empty behind "Failed to load the document folders",
              the list answered "Insufficient permissions" — and between the two
              sentences sat a working Search box, a Sort selector and a
              list/grid switch, over nothing. Every one of them fires a request
              that 403s again, so the screen offered three ways to re-fail while
              telling the reader they were not allowed.

              That is the inverse of the rule the rest of this screen follows
              (#951): a control the caller cannot use is DISABLED CARRYING ITS
              REASON, and one that has nothing to act on is not rendered. These
              have nothing to act on — the reason is already stated, once, in the
              banner above, and repeating it on four controls would be noise.

              Keyed on `views.error` and NOT on the list failing, which is the
              distinction that matters: a 422 from an unanchorable folder ALSO
              empties the list, and the anchor selector inside this toolbar is
              the control that fixes it. Hiding the chrome whenever the list was
              empty would remove the remedy along with the symptom. */}
          {views.error === null && (
            <LibraryToolbar
            search={search}
            onSearchChange={setSearch}
            onSearchSubmit={() => applySearch(search.trim())}
            appliedSearch={appliedSearch}
            onSearchClear={() => {
              setSearch('');
              applySearch('');
            }}
            anchorOuId={anchorOuId}
            onAnchorChange={selectAnchor}
            ous={units}
            selectedView={selectedView}
            sortField={sortField}
            sortDirection={appliedSort.direction}
            onSortFieldChange={changeSortField}
            onSortDirectionToggle={toggleSortDirection}
            layout={layout}
            onLayoutChange={chooseLayout}
            openCollection={openCollection}
            starredFolderOpen={viewKey === 'starred'}
            onRenameCollection={() => {
              if (openCollection === null) return;
              setRenameName(openCollection.name);
              setRenamingCollection(openCollection);
            }}
            onDeleteCollection={() => setDeletingCollection(openCollection)}
            collectionsUnavailableReason={filingDisabledReason}
            />
          )}

          {unitLabels.data?.available === false && (
            <p className="mb-3 text-sm text-muted-foreground">
              {t('organizer.ous.unavailable', 'Unit names could not be loaded, so they are not shown.')}
            </p>
          )}
          {ous.error && (
            <p className="mb-3 text-sm text-muted-foreground">
              {t('organizer.ous.filterUnavailable', 'Filtering by unit is not available to you.')}
              <TechnicalDetails>
                {' '}
                {t('organizer.ous.permission', 'Listing units needs the ous:read permission.')}
              </TechnicalDetails>
            </p>
          )}

          {selectedView && (
            <p className="mb-3 text-sm text-muted-foreground">
              <span dir="auto">
                {openCollection !== null ? openCollection.name : viewLabel(t, selectedView)}
              </span>
              {' — '}
              {viewDescription(t, selectedView)}
            </p>
          )}

          {appliedSearch !== '' && !listError && !documents.loading && pagination !== null && (
            // Search on a phone (PwLibrary): what was found and where. The API
            // searches titles and numbers only (`?q=`) and sends no text matches
            // or snippets, so there is one group, "In the title", and no "In the
            // text" group to fill.
            <div className="mb-3 md:hidden" data-testid="search-summary">
              <p className="text-sm text-muted-foreground">
                {t('organizer.search.results', '{count} results in {folder}')
                  .replace('{count}', String(pagination.total))
                  .replace(
                    '{folder}',
                    openCollection !== null
                      ? openCollection.name
                      : selectedView
                        ? viewLabel(t, selectedView)
                        : t('organizer.view.all', 'All documents')
                  )}
              </p>
              <p className="mt-2 text-sm font-semibold">
                {t('organizer.search.inTitle', 'In the title')}
                {' · '}
                {pagination.total}
              </p>
              <p className="text-xs text-muted-foreground">
                {t(
                  'organizer.search.noText',
                  'Searching inside the text of documents is not available yet.'
                )}
              </p>
            </div>
          )}

          {listError ? (
            // The server's own sentence, not a generic failure: for a folder the
            // caller cannot anchor this is the explanation, and replacing it
            // with "failed to load" is exactly the loss #951 is about.
            <p className="rounded-md border border-border bg-muted/40 p-4 text-sm text-muted-foreground">
              {listError}
            </p>
          ) : layout === 'grid' ? (
            <DocumentGrid
              rows={rows}
              isLoading={documents.loading}
              emptyState={emptyState}
              pagination={pagination}
              onPageChange={setPage}
              handlers={itemHandlers}
              ouName={ouName}
              ariaLabel={tableLabel}
            />
          ) : (
            <DataTable<DocumentRow>
              columns={columns}
              data={rows}
              getRowId={(row) => String(row.id)}
              isLoading={documents.loading}
              ariaLabel={tableLabel}
              onRowClick={(row) => router.push(`/admin/document-library/${row.id}`)}
              rowActions={(row) => <DocumentActions row={row} handlers={itemHandlers} />}
              emptyState={{
                title: emptyState.title,
                description: emptyState.description,
                moment: emptyState.moment,
                once: emptyState.moment === 'empty-documents' ? 'document-library' : undefined,
                action: emptyState.pastTheEnd ? (
                  <Button variant="outline" size="sm" onClick={() => setPage(1)}>
                    {t('organizer.empty.pastEndAction', 'Go to the first page')}
                  </Button>
                ) : undefined,
              }}
              // Server-driven: the API already paginated, so the table renders
              // controls and calls back rather than re-slicing a page it was
              // handed. Client-side pagination here would page within one page.
              pagination={
                pagination
                  ? {
                      pageIndex: pagination.page - 1,
                      pageSize: pagination.perPage,
                      pageCount: pagination.totalPages,
                      total: pagination.total,
                      onPaginationChange: (pageIndex) => setPage(pageIndex + 1),
                    }
                  : undefined
              }
            />
          )}
        </div>
      </div>
      )}

      <CreateCollectionDialog
        open={creatingCollection}
        onOpenChange={setCreatingCollection}
        name={newCollectionName}
        onNameChange={setNewCollectionName}
        busy={busy}
        onSubmit={() => void createCollection()}
      />

      <RenameCollectionDialog
        collection={renamingCollection}
        onClose={() => setRenamingCollection(null)}
        name={renameName}
        onNameChange={setRenameName}
        busy={busy}
        onSubmit={() => void renameCollection()}
      />

      <DeleteCollectionDialog
        collection={deletingCollection}
        onClose={() => setDeletingCollection(null)}
        busy={busy}
        onSubmit={() => void deleteCollection()}
      />

      <FileIntoCollectionDialog
        // Re-read from the freshly fetched page rather than held: filing writes
        // and then refetches, so the row in state is the state BEFORE the write
        // and its checkboxes would not move.
        documentRow={
          filingDocument === null
            ? null
            : (rows.find((row) => row.id === filingDocument.id) ?? filingDocument)
        }
        onClose={() => setFilingDocument(null)}
        collections={collectionList}
        busy={busy}
        onToggle={toggleFiling}
        onCreateNew={() => setCreatingCollection(true)}
      />
    </div>
  );
}
