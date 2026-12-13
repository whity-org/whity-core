'use client';

/**
 * The document RECORD page (#993) — the screen you land on when you open a
 * document, and the thing that made everything #947 shipped reachable.
 *
 * A great deal of documents backend arrived with no screen: #947 item 1 gave
 * core an immutable issued document, item 3 gave it a routing engine with an
 * append-only trail, item 4 gave it a viewer that could only be mounted by a
 * PLUGIN-declared page, and #978's organizer listed documents with nowhere to
 * navigate. This is the address all four of those meet at.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * HOW THE VIEWER IS REUSED — NOT REBUILT, NOT EXTRACTED
 * ─────────────────────────────────────────────────────────────────────────────
 * `DocumentViewer` (#986) is mounted DIRECTLY, with its own props, from this
 * core screen. It turned out not to need extracting: only its `documentViewer`
 * BLOCK WRAPPER (`DocumentViewerRenderer`, which reads `documentIdFrom` out of
 * the master-detail context) is block-shaped. The component under it takes
 * `{documentId, pinnedArtifactId, emptyText}` — plain props, no block, no
 * manifest — and fetches core's own routes through web's typed `api` client. So the
 * seam already existed and the honest thing was to use it rather than to move a
 * 750-line file for the pleasure of moving it.
 *
 * What that reuse BUYS is the thing this page must not get wrong: the viewer
 * owns which artifact is on screen. It states version N of M on every render
 * including the M = 1 case, it warns when a superseded artifact is open and
 * names the newer one, and it offers the version picker. This screen passes
 * `pinnedArtifactId={null}`, which is "open at the CURRENT one" — deliberately
 * not a quieter default, because pinning from here would make a record page open
 * at a version somebody chose in code, and defaulting to anything other than
 * current is exactly how a superseded artifact starts reading as current.
 *
 * The one consequence worth naming: because the viewer fetches
 * `/api/v1/documents/{id}` for itself, this page issues that request twice —
 * once for the record's own fields and verdicts, once inside the viewer. That is
 * a deliberate trade. The alternative was widening the viewer's props to accept
 * an already-fetched record, which would have given it a second code path (props
 * OR fetch) in the one component on the platform whose whole purpose is to be
 * the single authority on which bytes a reader is looking at. A duplicated GET is
 * cheap; a viewer with two ways to learn what it is showing is not.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHO DECIDES WHAT IS ON THIS PAGE
 * ─────────────────────────────────────────────────────────────────────────────
 * Nothing here. `record.sections` is the SERVER's per-region ruling (#993,
 * following #910/#975), resolved against the same `RoleChecker` its middleware
 * enforces with and against three independent record predicates no route table
 * could express: whether the document can be re-issued at all, whether it has a
 * trail, and whether it is awaiting THIS caller. This screen reads three
 * verdicts and renders them.
 *
 * The rule that follows, and the reason the fetches below are conditional: a
 * region the caller may not SEE is absent from the verdict map, and this screen
 * must not then request its data. `sectionAccessFrom` returns `hidden` for an
 * absent key (and for an absent MAP, which is how a host with no resolver fails
 * closed), and the trail and recipient fetches are gated on that. A screen that
 * hid a region and fetched it anyway would be a gate with a network request
 * around the side of it.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * NAMES, AND WHAT HAPPENS WHEN THIS CALLER MAY NOT SEE THEM
 * ─────────────────────────────────────────────────────────────────────────────
 * The trail and the recipient rows are made of ids. The people come from
 * `GET .../people` (S5), which names everybody on this record to anybody who may
 * read it, so no directory permission is involved. The units this record shows
 * are named by `POST /api/v1/labels/resolve` on the `documents` surface (#1019),
 * which needs `documents:read` rather than `ous:read`.
 *
 * So the units are fetched best-effort and their ABSENCE IS REPORTED: they render
 * as `Unit #7` with a notice above the region saying why. Printing a bare `#7` with no explanation is what #951 is about: the
 * reader cannot tell a permission boundary from a data bug.
 */

import { useCallback, useMemo, useState } from 'react';
import Link from 'next/link';
import { IconFileText } from '@tabler/icons-react';
import {
  RecordPageError,
  RecordPageShell,
  RecordPageSkeleton,
  sectionAccessFrom,
  useRecordResource,
} from '@whity/features/record';
import type { RecordBadge, RecordFactsFn, RecordSectionSpec } from '@whity/features/record';
import type { DocumentState } from '../types';
import { useTranslation } from '@whity/features/i18n';
import { formNameFrom } from '@/lib/documents/template-name';
import { Tabs, TabsList, TabsTrigger } from '@whity/ui/tabs';
import { Alert, AlertDescription, AlertTitle } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { useDateDisplay } from '@whity/features/datetime';
import { useAuth } from '@/lib/auth-context';
import { api, apiFetch } from '@/lib/api/client';
import { labelRequestKey, resolveLabels } from '@/lib/api/resolve-labels';
import { DocumentViewer } from '@/components/plugin/blocks/document-viewer';

import { DocumentTrail, personName, unitName } from './trail';
import { DocumentQrPanel } from './qr';
import { DocumentHeaderActions } from './header-actions';
import { DocumentRoutingPanel } from '@/components/documents/document-routing-panel';
import type {
  Directory,
  DocumentRecord,
  RouteRecipient,
  TrailEvent,
  TrailPage,
  TrailPagination,
} from './types';

/** The translator shape this file and its two children share. */
type Translate = (
  key: string,
  fallback?: string,
  vars?: Record<string, string | number>
) => string;

/** The header says where the document is. Withdrawn also has its notice below. */
function stateBadges(state: DocumentState, t: Translate): RecordBadge[] {
  switch (state) {
    case 'draft':
      return [{ key: 'state', label: t('organizer.state.draft', 'Draft') }];
    case 'in_review':
      return [{ key: 'state', label: t('organizer.state.inReview', 'In review'), tone: 'info' }];
    case 'superseded':
      return [{ key: 'state', label: t('organizer.state.superseded', 'Replaced'), tone: 'warning' }];
    case 'withdrawn':
      return [{ key: 'state', label: t('organizer.table.withdrawn', 'Withdrawn'), tone: 'danger' }];
    default:
      return [{ key: 'state', label: t('organizer.state.issued', 'Issued'), tone: 'success' }];
  }
}

/**
 * The record's FIELDS — what the SERVER says the document IS.
 *
 * Carries no `sections`, no `starred`, and nothing else that states a decision
 * about the CALLER. That is enforced rather than remembered: the shell's
 * `RecordFields` guard turns a caller-permission key in this type into a compile
 * error naming the offending property (#895), and the fact projection below
 * receives only this.
 */
interface DocumentRecordFields {
  title: string;
  number: string | null;
  state: DocumentState;
  /** The newest version's page count, to compare with a paper copy. */
  pages: number | null;
  templateName: string;
  createdAt: string;
  versionCount: number;
  raisedBy: string | null;
  /**
   * Already resolved to a NAME by the screen, so the projection needs no
   * directory — and NULL while the directory is still in flight.
   *
   * Null rather than the id, deliberately: the stat strip has no room for the
   * notice that explains an id, so showing `Unit #7` there and then replacing it
   * with `Registry` a moment later would flash a raw number nobody could
   * interpret. The shell renders null as an em dash, which is the honest "not
   * answered yet".
   */
  originUnit: string | null;
  /**
   * How many people are still holding it.
   *
   * Null in BOTH the cases where this page does not know: the caller may not see
   * the region, or the request has not come back. Zero is a claim — "nobody is
   * holding this" — and making it before the answer arrives would be inventing
   * one for the duration of the request.
   */
  awaitingCount: number | null;
}

/**
 * What the page says about the document, at module scope.
 *
 * A pure function of the record and the dictionary, with no `can` in reach and a
 * fields type that cannot carry one. Note what is NOT a badge here: "Superseded".
 * Whether the artifact on screen is the current one is the VIEWER's statement to
 * make, on the artifact the reader is actually looking at, and a header badge
 * derived from the record would contradict it the moment they used the picker.
 */
// A plain constant again since #1068. It used to be a FACTORY closing over the
// locale, because `RecordFactsFn` was `(record, t) => facts` and widening a
// contract shared with every other record page to carry a locale was not this
// screen's to make. #1068 widened it for a different reason — a projection
// cannot call a hook, so the shell now resolves the date formatter once and
// hands it down — and the locale travels inside that, which is what makes the
// closure unnecessary.
const documentFacts: RecordFactsFn<DocumentRecordFields> = (document, t, dates) => ({
  title: document.title,
  subtitle: t('record.subtitle', 'Issued from {template}', { template: document.templateName }),
  badges: stateBadges(document.state, t),
  stats: [
    // Only when it has one: an older document or one with no rule isn't missing it.
    // Isolated, because a code stays left to right in an Arabic page.
    ...(document.number !== null
      ? [{ key: 'number', label: t('record.stat.number', 'Number'), value: `⁦${document.number}⁩` }]
      : []),
    ...(document.pages !== null
      ? [{ key: 'pages', label: t('record.stat.pages', 'Pages'), value: document.pages }]
      : []),
    {
      key: 'versions',
      label: t('record.stat.versions', 'Versions issued'),
      value: document.versionCount,
    },
    // #1068: the stat GOES when this tenant hides dates, rather than
    // surviving as "First issued —".
    ...(dates.hidden
      ? []
      : [
          {
            key: 'issued',
            label: t('record.stat.issued', 'First issued'),
            value: dates.date(document.createdAt),
          },
        ]),
    {
      key: 'unit',
      label: t('record.stat.raisedBy', 'Raised by'),
      value:
        document.raisedBy !== null && document.originUnit !== null
          ? t('record.stat.raisedByUnit', '{person}, {unit}', {
              person: document.raisedBy,
              unit: document.originUnit,
            })
          : (document.raisedBy ?? document.originUnit),
    },
    {
      key: 'awaiting',
      label: t('record.stat.awaiting', 'Awaiting'),
      // null renders as an em dash by the shell rather than as 0 — "this caller
      // was not shown the recipients" and "nobody is holding it" are different
      // facts, and 0 would assert the second.
      value: document.awaitingCount,
    },
  ],
});

/**
 * This screen's copy for a denial code, per region, falling back to the
 * server's own sentence.
 *
 * Returning `null` for an unrecognised code is the point: a newer server sending
 * a code this build has never heard of leaves the region correctly read-only
 * with a vague explanation, rather than correctly read-only with a blank space
 * where the explanation goes.
 *
 * The `record` code is where the three regions genuinely diverge, so each gets
 * its own sentence — a shared one would have to be vague enough to cover "the
 * template is gone", "it was never circulated" and "it is not with you".
 */
function localizeDenial(
  t: Translate,
  region: 'document' | 'trail' | 'recipients' | 'qr'
): (code: string) => string | null {
  return (code) => {
    if (code === 'permission') {
      if (region === 'document') {
        return t(
          'record.document.readOnly.permission',
          'You can read this document. Issuing a corrected version of it needs a capability your account does not have.'
        );
      }
      if (region === 'qr') {
        return t(
          'record.qr.readOnly.permission',
          'You can see this document’s verification code and how often it has been scanned. Issuing a new one, or withdrawing it, needs a capability your account does not have.'
        );
      }
      return null;
    }
    if (code === 'record') {
      if (region === 'qr') {
        // DELIBERATELY CAUSE-NEUTRAL, and this is the one denial sentence on
        // this page that had to be. The server's `qr` record predicate is false
        // for three different reasons — this installation issues no codes at
        // all, it has no public address configured, or the switch is off for
        // this template or organisation — and naming one of them here would be
        // a confident sentence that is wrong in two states out of three. The
        // PANEL has `configured` and `enabled` in hand and names the actual
        // cause, in the reader's own language, a few lines further down.
        return t(
          'record.qr.readOnly.record',
          'No verification code can be issued for this document as things stand. The reason is below.'
        );
      }
      if (region === 'document') {
        return t(
          'record.document.readOnly.record',
          'No corrected version of this document can be issued. The versions already issued are unaffected and stay available.'
        );
      }
      if (region === 'trail') {
        return t(
          'record.trail.readOnly.record',
          'This document has not been put into circulation, so nothing has happened to it yet.'
        );
      }
      return t(
        'record.recipients.readOnly.record',
        'This document is not awaiting you. You are reading it as a record rather than as something to act on.'
      );
    }
    return null;
  };
}

/** One page of trail events. Bumped by the pager, and part of the fetch key. */
const FIRST_PAGE = 1;

const RECORD_TABS = ['document', 'routing', 'history', 'verification'] as const;
type RecordTab = (typeof RECORD_TABS)[number];

export interface DocumentRecordScreenProps {
  documentId: number;
  onBack: () => void;
}

export function DocumentRecordScreen({ documentId, onBack }: DocumentRecordScreenProps) {
  const { user } = useAuth();
  const t = useTranslation('documents');
  const dates = useDateDisplay();
  const [trailPage, setTrailPage] = useState(FIRST_PAGE);
  // Bumped when the Routing tab changes who holds the document, so the Awaiting
  // tile and the names beside it are read again.
  const [routingVersion, setRoutingVersion] = useState(0);
  // The address names the tab (`?tab=routing`), so a link and the old
  // circulation address land on it. The tab body only renders once the record
  // has loaded, so reading it here cannot disagree with the server render.
  const [tab, setTabState] = useState<RecordTab>(() => {
    if (typeof window === 'undefined') return 'document';
    const requested = new URLSearchParams(window.location.search).get('tab');
    return RECORD_TABS.includes(requested as RecordTab) ? (requested as RecordTab) : 'document';
  });
  const setTab = useCallback((next: string) => {
    setTabState(next as RecordTab);
    const url = new URL(window.location.href);
    url.searchParams.set('tab', next);
    window.history.replaceState(null, '', url);
  }, []);


  const back = useMemo(
    () => ({ label: t('record.back', 'Back to documents'), onBack }),
    [t, onBack]
  );

  // ── the record ──────────────────────────────────────────────────────────
  //
  // `'not-found'` rather than a throw: core answers "you may not see this" with
  // a 404 on purpose (a 403 confirms an enumerable id exists, which leaks the
  // shape of a tenant's activity), so this client genuinely does not know which
  // of the two it is and must not claim to.
  const loaded = useRecordResource<DocumentRecord | 'not-found'>(
    async () => {
      const { data, response } = await api.GET('/api/v1/documents/{id}', {
        params: { path: { id: documentId } },
      });
      if (response.status === 404) {
        return 'not-found';
      }
      if (!response.ok) {
        throw new Error(t('record.error.load', 'Failed to load this document'));
      }
      const body = data as unknown as { data?: DocumentRecord };
      if (body.data === undefined) {
        throw new Error(t('record.error.load', 'Failed to load this document'));
      }
      return body.data;
    },
    [documentId],
    t('record.error.load', 'Failed to load this document')
  );

  const record = loaded.status === 'ready' && loaded.value !== 'not-found' ? loaded.value : null;

  // ── the three verdicts, resolved server-side ────────────────────────────
  const documentAccess = sectionAccessFrom(
    record?.sections,
    'document',
    localizeDenial(t, 'document')
  );
  const trailAccess = sectionAccessFrom(record?.sections, 'trail', localizeDenial(t, 'trail'));
  const recipientsAccess = sectionAccessFrom(
    record?.sections,
    'recipients',
    localizeDenial(t, 'recipients')
  );
  const qrAccess = sectionAccessFrom(record?.sections, 'qr', localizeDenial(t, 'qr'));

  const recipientsVisible = recipientsAccess.state !== 'hidden';

  // WHY `editable` AND NOT `!== 'hidden'`, which is what the recipients region
  // uses. The `trail` region declares NO write permission server-side, so its
  // only possible refusal is the RECORD one — and that refusal means exactly
  // "there is no route to append to", i.e. nothing has ever happened to this
  // document. Read-only therefore implies an empty trail, and asking the trail
  // endpoint anyway would spend a round trip to be told the empty set the
  // verdict already stated.
  //
  // That is a real coupling to the server's requirement list, so it is written
  // down: if `trail` ever gains a `writePermission`, a caller lacking it would
  // be read-only WITH a trail, and this line would start hiding a trail they are
  // entitled to read. `DocumentRecordSectionsRealEngineTest` pins the contract
  // this depends on ("the trail region is editable for a reader who holds no
  // routing permission"), so changing it there fails a test rather than quietly
  // changing this page.
  const trailWorthFetching = trailAccess.state === 'editable';

  // ── the trail ───────────────────────────────────────────────────────────
  // `<TrailPage>`, not `<TrailPage | 'forbidden'>`: the hook takes
  // `() => Promise<T | 'forbidden'>` and turns that sentinel into its own
  // `{status: 'forbidden'}`, so `'forbidden'` can never reach `value`. Naming it
  // in `T` would have made every read site narrow against a state that does not
  // exist — and would have quietly typed the real one as possibly-a-string.
  const trail = useRecordResource<TrailPage>(
    async () => {
      if (!trailWorthFetching) {
        // `'forbidden'` is the record slice's "this panel is absent", which is
        // the right rendering for a region the verdict already explained: the
        // section prints the server's sentence and nothing tries to draw a list.
        return 'forbidden';
      }
      const { data, response } = await api.GET('/api/v1/documents/{id}/trail', {
        params: { path: { id: documentId }, query: { page: trailPage } },
      });
      if (response.status === 403 || response.status === 404) {
        return 'forbidden';
      }
      if (!response.ok) {
        throw new Error(t('record.error.trail', "Failed to load this document's history"));
      }
      return data as unknown as TrailPage;
    },
    [documentId, trailPage, trailWorthFetching],
    t('record.error.trail', "Failed to load this document's history")
  );

  // ── the recipients ──────────────────────────────────────────────────────
  const recipients = useRecordResource<RouteRecipient[]>(
    async () => {
      if (!recipientsVisible) {
        return 'forbidden';
      }
      const { data, response } = await api.GET('/api/v1/documents/{id}/recipients', {
        params: { path: { id: documentId } },
      });
      if (response.status === 403 || response.status === 404) {
        return 'forbidden';
      }
      if (!response.ok) {
        throw new Error(t('record.error.recipients', 'Failed to load who has this document'));
      }
      const body = data as unknown as { data?: RouteRecipient[] };
      return body.data ?? [];
    },
    [documentId, recipientsVisible, routingVersion],
    t('record.error.recipients', 'Failed to load who has this document')
  );

  // ── the directory ───────────────────────────────────────────────────────
  //
  // Two independent requests, two independent verdicts. Never throws: names this
  // caller may not read are a state to REPORT, not a failure that should take the
  // page down — the document, its versions and its trail are all still readable
  // with ids in place of names.
  //
  // The units are the ones THIS record shows (where it was raised, where its
  // trail moved and where its recipients sit), named through the label endpoint
  // on the `documents` surface (#1019), so no directory permission is needed.
  const unitIds = useMemo(() => {
    const ids: number[] = [];
    if (record?.origin_ou_id != null) ids.push(record.origin_ou_id);
    if (trail.status === 'ready') {
      for (const event of trail.value.data) {
        if (event.from_ou_id !== null) ids.push(event.from_ou_id);
        if (event.to_ou_id !== null) ids.push(event.to_ou_id);
      }
    }
    if (recipients.status === 'ready') {
      for (const recipient of recipients.value) {
        if (recipient.ou_id !== null) ids.push(recipient.ou_id);
      }
    }
    return ids;
  }, [record, trail, recipients]);
  const unitIdsKey = labelRequestKey({ ous: unitIds });

  const people = useRecordResource<Map<number, string>>(
    async () => {
      // The people on THIS record (S5), so naming them needs no directory.
      const { data, response } = await api.GET('/api/v1/documents/{id}/people', {
        params: { path: { id: documentId } },
      });
      if (!response.ok) {
        throw new Error(t('record.error.directory', 'Failed to load names'));
      }
      const body = data as unknown as { data?: Record<string, string> };
      const names = new Map<number, string>();
      for (const [id, name] of Object.entries(body.data ?? {})) {
        names.set(Number(id), name);
      }
      return names;
    },
    [documentId, routingVersion],
    t('record.error.directory', 'Failed to load names')
  );

  // Its own request, keyed by the ids, so a trail page arriving names its units
  // without the people above being read again.
  const units = useRecordResource<{ names: Map<number, string>; available: boolean }>(
    async () => {
      const labels = await resolveLabels(apiFetch, 'documents', { ous: unitIds });
      return { names: labels.ous, available: labels.available };
    },
    [unitIdsKey],
    t('record.error.directory', 'Failed to load names')
  );

  const resolvedDirectory: Directory = useMemo(
    () => ({
      // While a request is in flight, or if it failed outright, ids are what we
      // have and the notices below say so. Fail-closed on the FLAGS, so the
      // explanation is shown rather than withheld.
      people: people.status === 'ready' ? people.value : new Map(),
      units: units.status === 'ready' ? units.value.names : new Map(),
      peopleAvailable: people.status === 'ready',
      unitsAvailable: units.status === 'ready' && units.value.available,
    }),
    [people, units]
  );

  const onTrailPage = useCallback((page: number) => setTrailPage(page), []);

  // ── loading and failure ─────────────────────────────────────────────────

  if (loaded.status === 'error') {
    return (
      <RecordPageError
        testId="document-record-error"
        title={t('record.error.title', 'This document could not be loaded')}
        // The underlying message, where it genuinely helps: on the record's own
        // failure page "Document not found" beats "Failed to load".
        description={loaded.detail ?? t('record.error.load', 'Failed to load this document')}
        back={back}
      />
    );
  }

  if (loaded.status === 'ready' && loaded.value === 'not-found') {
    return (
      <RecordPageError
        testId="document-record-missing"
        title={t('record.missing.title', 'This document is not available to you')}
        description={t(
          'record.missing.body',
          'It may have been removed, or it may not be shared with your account. Core answers those two the same way on purpose.'
        )}
        back={back}
      />
    );
  }

  if (loaded.status !== 'ready' || record === null) {
    return (
      <RecordPageSkeleton
        testId="document-record-loading"
        back={back}
        label={t('record.loading', 'Loading document…')}
      />
    );
  }

  // ── the regions ─────────────────────────────────────────────────────────

  // `status === 'ready'` is the only check needed: the hook has already turned
  // its `'forbidden'` sentinel into a status of its own, so a ready resource
  // carries real rows or the screen never gets here.
  const trailEvents: readonly TrailEvent[] = trail.status === 'ready' ? trail.value.data : [];
  const trailPagination: TrailPagination | null =
    trail.status === 'ready' ? trail.value.pagination : null;
  const recipientsSettled = recipients.status === 'ready';
  const recipientRows: readonly RouteRecipient[] = recipientsSettled ? recipients.value : [];

  const withdrawn = (record.withdrawn_at ?? null) !== null;
  const withdrawnBy = personName(t, resolvedDirectory, record.withdrawn_by ?? null);
  const withdrawnWhen = dates.dateTime(record.withdrawn_at);
  // Only once the answer is in, so the notice does not flash while it loads.
  const namesFailed = people.status !== 'loading' && !resolvedDirectory.peopleAvailable;

  const fields: DocumentRecordFields = {
    title: record.title,
    number: record.number ?? null,
    state: record.state ?? (withdrawn ? 'withdrawn' : 'issued'),
    // Newest first, as the server sends them.
    pages: record.artifacts[0]?.pages ?? null,
    templateName: (formNameFrom(record.template_name) !== null ? t('organizer.template.fromForm', 'Form: {name}', { name: formNameFrom(record.template_name) ?? '' }) : record.template_name),
    createdAt: record.created_at,
    versionCount: record.artifacts.length,
    raisedBy:
      record.created_by === null || people.status === 'ready'
        ? record.created_by === null
          ? null
          : personName(t, resolvedDirectory, record.created_by)
        : null,
    // The name once the units have answered, and nothing before that. A unit
    // with no id at all is a real answer ("No unit") and is not withheld.
    originUnit:
      record.origin_ou_id === null || units.status === 'ready'
        ? unitName(t, resolvedDirectory, record.origin_ou_id)
        : null,
    // Counted only from a settled answer, and only from the OPEN rows —
    // `closed_by_event_id` is what makes a row something already done, so
    // `rows.length` here would report finished work as outstanding.
    awaitingCount:
      recipientsVisible && recipientsSettled
        ? recipientRows.filter((recipient) => recipient.open).length
        : null,
  };

  /**
   * The viewer, in both renderings.
   *
   * The read-only one and the editable one differ by the notice above the
   * viewer, never by the viewer itself: what a reader is shown of the DOCUMENT
   * is not something a permission changes, and a version picker that appeared
   * only for privileged callers would be hiding "this was corrected twice" from
   * the audience most likely to be auditing it.
   */
  const viewer = (
    <DocumentViewer
      documentId={String(record.id)}
      // Always the current artifact. See the file docblock: pinning from a
      // record page would open at a version chosen in code, and any default
      // other than "current" is how a superseded artifact starts reading as
      // current.
      pinnedArtifactId={null}
    />
  );

  const documentSection: RecordSectionSpec = {
    key: 'document',
    title: t('record.document.title', 'The document'),
    description: t(
      'record.document.subtitle',
      'Every version ever issued is here and stays fetchable. A correction adds a version; it never replaces one.'
    ),
    access: documentAccess,
    editor: viewer,
    readOnly: viewer,
  };

  const trailSection: RecordSectionSpec = {
    key: 'trail',
    title: t('record.trail.title', 'What has happened to it'),
    description: t(
      'record.trail.subtitle',
      'Append-only. An entry is never edited or removed — a correction is a new entry.'
    ),
    access: trailAccess,
    editor: (
      <div className="space-y-3">
        {namesFailed && <DirectoryNotice kind="people" t={t} />}
        {units.status !== 'loading' && !resolvedDirectory.unitsAvailable && <DirectoryNotice kind="units" t={t} />}
        {trail.status === 'error' ? (
          <p className="text-sm text-destructive">{trail.message}</p>
        ) : trail.status === 'loading' ? (
          <p className="text-sm text-muted-foreground">
            {t('record.trail.loading', 'Reading the trail…')}
          </p>
        ) : trailEvents.length === 0 ? (
          // Reachable only in the narrow window where the verdict says there IS
          // a trail and the page it asked for is past the end. Says which, rather
          // than showing a blank region that reads as "nothing happened".
          <p className="text-sm text-muted-foreground">
            {t('record.trail.pastEnd', 'There are no entries on this page of the trail.')}
          </p>
        ) : (
          <>
            <DocumentTrail
              events={trailEvents}
              pagination={trailPagination}
              directory={resolvedDirectory}
              onPageChange={onTrailPage}
            />
            {/* WHIT-922: every act and signature, and whether the trail is intact. */}
            <Link
              href={`/admin/document-library/${documentId}/audit`}
              className="inline-block text-sm text-primary underline-offset-4 hover:underline"
              data-testid="document-record-audit-link"
            >
              {t('record.audit.link', 'Audit trail and signatures')}
            </Link>
          </>
        )}
      </div>
    ),
    // The read-only rendering of a trail with nothing in it is NOT an empty
    // list. The section's own read-only line carries the server's sentence
    // ("not put into circulation"), and this is the actionable half of it: what
    // would have to happen for there to be a trail at all.
    readOnly: (
      <p className="text-sm text-muted-foreground" data-testid="document-record-no-trail">
        {withdrawn
          ? t('record.trail.noneWithdrawn', 'It was withdrawn without ever being sent into a route.')
          : t(
              'record.trail.none',
              'Nothing has been recorded against this document. A trail begins when it is sent into a route, and every step it takes is appended here.'
            )}
      </p>
    ),
  };

  const qrBody = (
    <DocumentQrPanel
      documentId={record.id}
      documentTitle={record.title}
      // Counted from the artifacts the server sent, like the stat strip above:
      // position IS issue order in this subsystem, and there is no revision
      // column to disagree with.
      versionCount={record.artifacts.length}
      directory={resolvedDirectory}
      canWrite={qrAccess.state === 'editable' && !withdrawn}
      // Handed DOWN rather than rendered here, unlike the two regions above.
      // Those always list people; this one often lists none — a document with no
      // code and no signed-in scanner numbers nobody — and a notice explaining
      // why ids are showing, above a panel showing no ids, is a true sentence
      // about nothing on screen. The panel renders it when it has somebody to
      // number, and the copy still lives in one place.
      directoryNotice={namesFailed ? <DirectoryNotice kind="people" t={t} /> : undefined}
    />
  );

  const qrSection: RecordSectionSpec = {
    key: 'qr',
    title: t('record.qr.title', 'Verification code'),
    description: t(
      'record.qr.subtitle',
      'A printed code lets anyone confirm this document is genuine. It identifies the document; it never grants access to it.'
    ),
    access: qrAccess,
    editor: qrBody,
    readOnly: qrBody,
  };

  // The Routing tab shows the routes whether or not the recipient list is
  // readable: the panel states its own refusals, so the region is never hidden.
  const routingBody = (
    <DocumentRoutingPanel
      documentId={record.id}
      documentTitle={record.title}
      withdrawn={withdrawn}
      onChanged={() => setRoutingVersion((v) => v + 1)}
    />
  );
  const routingSection: RecordSectionSpec = {
    key: 'routing',
    title: t('record.routing.title', 'Routing'),
    access: recipientsAccess.state === 'hidden' ? { state: 'read-only', readOnlyReason: null } : recipientsAccess,
    editor: routingBody,
    readOnly: routingBody,
  };

  const awaitingYou =
    recipientsAccess.state === 'editable' &&
    recipientsSettled &&
    typeof user?.id === 'number' &&
    recipientRows.some((recipient) => recipient.open && recipient.profile_id === user.id);

  const tabStrip = (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Tabs value={tab} onValueChange={setTab}>
          <TabsList className="overflow-visible max-sm:overflow-x-auto" aria-label={t('record.tabs.label', 'Sections of this document')}>
            <TabsTrigger value="document">{t('record.tabs.document', 'Document')}</TabsTrigger>
            <TabsTrigger value="routing">{t('record.tabs.routing', 'Routing')}</TabsTrigger>
            <TabsTrigger value="history">{t('record.tabs.history', 'History')}</TabsTrigger>
            <TabsTrigger value="verification">
              {t('record.tabs.verification', 'Verification')}
            </TabsTrigger>
          </TabsList>
        </Tabs>
        <DocumentHeaderActions
          record={record}
          onWithdrawn={() => window.location.reload()}
          onFileAdded={() => window.location.reload()}
        />
      </div>
      {awaitingYou && (
        <p
          className="flex flex-wrap items-center gap-3 rounded-lg border border-primary/40 bg-primary/5 px-4 py-3 text-sm text-foreground"
          data-testid="document-record-awaiting-you"
        >
          {t('record.awaitingYou', 'Waiting for your decision')}
          {tab !== 'routing' && (
            <Button variant="outline" size="sm" onClick={() => setTab('routing')}>
              {t('record.awaitingYou.open', 'Open Routing')}
            </Button>
          )}
        </p>
      )}
      {withdrawn && (
        <Alert variant="destructive" data-testid="document-record-withdrawn">
          <AlertTitle>{t('record.withdrawn.title', 'This document was withdrawn')}</AlertTitle>
          <AlertDescription>
            {withdrawnWhen === null
              ? t(
                  'record.withdrawn.bodyNoDate',
                  '{who} withdrew it. The record is kept, but its codes no longer confirm anything and nothing further can happen on its routes.',
                  { who: withdrawnBy }
                )
              : t(
                  'record.withdrawn.body',
                  '{who} withdrew it on {when}. The record is kept, but its codes no longer confirm anything and nothing further can happen on its routes.',
                  { who: withdrawnBy, when: withdrawnWhen }
                )}
          </AlertDescription>
        </Alert>
      )}
      {legacyNotice(record, t)}
    </div>
  );

  return (
    <RecordPageShell
      testId="document-record"
      notices={tabStrip}
      fields={fields}
      facts={documentFacts}
      t={t}
      back={back}
      icon={<IconFileText />}
      // No `actions`: an immutable record has no save bar, and the one write it
      // does have (`POST /{id}/render`) has no UI on this page — see the PR body.
      // No page-level `access` either: with regions, the shell DERIVES the one
      // page-level answer it still needs from the regions themselves, so the
      // header and the body cannot disagree.
      // The server's own declaration order (`DocumentsApiHandler::recordSections`):
      // what it is, what happened to it, where it is now, and what confirms it.
      sections={
        tab === 'document'
          ? [documentSection]
          : tab === 'routing'
          ? [routingSection]
          : tab === 'history'
          ? [trailSection]
          : [qrSection]
      }
    />
  );
}

/**
 * Why an id is showing where a name should be.
 *
 * Named rather than inlined twice: the trail and the recipient list both need
 * it, and two copies of an explanation is two chances for them to explain it
 * differently. It names the PERMISSION because the audience for this sentence is
 * whoever can grant it, and #951's finding is that a screen which degrades
 * silently makes a permission boundary indistinguishable from a bug.
 */
function DirectoryNotice({ kind, t }: { kind: 'people' | 'units'; t: Translate }) {
  return (
    <p
      className="rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
      data-testid={`document-record-directory-${kind}`}
    >
      {kind === 'people'
        ? t(
            'record.directory.people',
            'The names of the people on this document could not be loaded just now.'
          )
        : t(
            'record.directory.units',
            'Units are shown by number: naming them needs the documents:read permission.'
          )}
    </p>
  );
}

/**
 * Whether a document was issued from the old canvas Document designer (editor
 * M4c): it still has `document_template_id`, or it points at its template's
 * converted copy with no version, because no editor version was ever issued.
 */
function issuedFromOldDesigner(record: DocumentRecord): boolean {
  if (record.document_template_id !== null && record.document_template_id !== undefined) return true;
  return (
    record.document_source_id !== null &&
    record.document_source_id !== undefined &&
    (record.document_source_version === null || record.document_source_version === undefined)
  );
}

/**
 * The note under the header for a document from the old designer: it can't be
 * re-rendered, and its converted template is where a new one is issued from.
 */
function legacyNotice(record: DocumentRecord, t: Translate) {
  if (!issuedFromOldDesigner(record)) return undefined;
  const converted = record.document_source_id ?? null;
  return (
    <p
      className="rounded-lg border border-border bg-muted/40 px-4 py-3 text-sm text-muted-foreground"
      data-testid="document-record-legacy"
    >
      {t(
        'record.legacy.body',
        'Issued from the old Document designer. It can’t be re-rendered; the versions already issued stay available.'
      )}
      {converted !== null && (
        <>
          {' '}
          <Link
            href={`/admin/document-sources/${converted}`}
            className="font-medium text-primary underline-offset-4 hover:underline"
          >
            {t('record.legacy.open', 'Open its converted template')}
          </Link>
        </>
      )}
    </p>
  );
}
