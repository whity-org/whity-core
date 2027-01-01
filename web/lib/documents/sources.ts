import type { Block, DocumentKind, PublishBlocker, ResolvedDocumentTheme, WhityDocument } from '@whity/ui/editor/contract';
import type { FieldGroup } from '@whity/ui/editor/fields';
import type { BrandLogos } from '@whity/ui/editor/page-view';
import { createElement } from 'react';
import type { EditorServices, FieldPreview, PluginBlocks, RecordView, UploadedFile } from '@whity/ui/editor/services';
import type {
  DocumentEditorAdapter,
  IssueResult,
  LoadedDocument,
  SaveResult,
  TemplateSetup,
  ThemeChoice,
  VersionContent,
} from '@whity/features/document-editor';
import { BlockRenderer } from '@/components/plugin/blocks/block-renderer';
import { api } from '@/lib/api/client';
import { codedAnswer, refusedText } from '@/lib/refused-text';
import type { components } from '@whity/api-client';
import { agentsAdapter } from './agents';
import { savedBlocksAdapter } from './saved-blocks';
import { collabAdapter } from './collab';

/**
 * Web's HTTP half of the block editor's documents (editor M2), on the typed
 * OpenAPI client. The server keeps a `document_sources` row; this maps it to
 * the WhityDocument contract and back. Saves carry the draft version as
 * If-Match, and a 409 comes back as a conflict, not an error.
 */

type Row = components['schemas']['DocumentSource'];

function versionFrom(response: Response, fallback: number): number {
  const etag = response.headers.get('ETag');
  const m = etag ? /"(\d+)"/.exec(etag) : null;
  return m ? Number(m[1]) : fallback;
}

/** The server keeps a label sheet's grid inside `page` (E.43); the editor has it beside. */
function pageOf(page: Row['page']): Pick<WhityDocument, 'page' | 'labels'> {
  if (!page) return { page: undefined, labels: undefined };
  const { labels, ...rest } = page as Record<string, unknown>;
  return { page: rest as WhityDocument['page'], labels: (labels ?? undefined) as WhityDocument['labels'] };
}

/** Who edited last, for the status bar. No name (a seeded starter) shows the time alone. */
function lastEditor(row: Row): WhityDocument['updatedBy'] {
  return { kind: 'person', id: String(row.updated_by ?? ''), name: row.updated_by_name ?? '' };
}

/**
 * The picker's themes from `GET /api/document-themes`: not archived, the
 * workspace default first, then Whity standard, then the workspace's own.
 */
export function themeChoices(rows: unknown): ThemeChoice[] {
  if (!Array.isArray(rows)) return [];
  const out: ThemeChoice[] = [];
  for (const row of rows as Record<string, unknown>[]) {
    if (typeof row?.ref !== 'string' || row.archived === true) continue;
    const tokens = (row.tokens ?? {}) as { accent?: unknown };
    out.push({
      ref: row.ref,
      scope: row.scope === 'system' ? 'system' : 'tenant',
      name: typeof row.name === 'string' ? row.name : row.ref,
      nameAr: typeof row.name_ar === 'string' ? row.name_ar : '',
      accent: typeof tokens.accent === 'string' ? tokens.accent : undefined,
      isDefault: Array.isArray(row.default_for) && row.default_for.includes('workspace'),
    });
  }
  // A stable sort: the default first, everything else as the server listed it.
  return out.sort((a, b) => Number(b.isDefault) - Number(a.isDefault));
}

export function toDocument(row: Row): WhityDocument {
  return {
    id: String(row.id),
    kind: row.kind as DocumentKind,
    title: row.title,
    lang: row.lang === 'ar' ? 'ar' : 'en',
    defaultView: row.default_view === 'page' ? 'page' : 'continuous',
    fullWidth: row.full_width,
    ...pageOf(row.page),
    recordType: row.record_type ?? undefined,
    ownFields: row.own_fields?.length ? row.own_fields : undefined,
    theme: row.theme ? (row.theme as WhityDocument['theme']) : undefined,
    blocks: (row.blocks ?? []) as unknown as Block[],
    // Comments and suggestions have their own endpoints (M5, collab.ts); the rail loads them.
    comments: [],
    suggestions: [],
    status: row.published_version != null ? 'published' : 'draft',
    publishedVersion: row.published_version ?? undefined,
    updatedAt: row.updated_at,
    updatedBy: lastEditor(row),
  };
}

/** The row's resolved theme (E.44), as the editor takes it; null when the server sent none. */
function themeOf(row: Pick<Row, 'resolvedTheme'>): ResolvedDocumentTheme | null {
  return (row.resolvedTheme as ResolvedDocumentTheme | undefined) ?? null;
}

/**
 * The workspace's uploaded logos, for the letterhead the theme picks (E.44).
 * Branding is public and optional: a failure leaves the initials.
 */
async function loadLogos(): Promise<BrandLogos | undefined> {
  try {
    const { data } = await api.GET('/api/v1/branding');
    return data ? { wide: data.data.logoWideUrl, square: data.data.logoSquareUrl } : undefined;
  } catch {
    return undefined;
  }
}

export async function listDocumentSources(kind?: DocumentKind): Promise<Row[]> {
  const { data, response } = await api.GET('/api/v1/document-sources', { params: { query: kind ? { kind } : {} } });
  if (data === undefined) throw new Error(`Failed to load documents (${response.status})`);
  return data.data;
}

/** The same list with the names of who wrote each row, sent with it (S5). */
export async function listDocumentSourcesWithPeople(
  kind?: DocumentKind
): Promise<{ rows: Row[]; people: Record<string, string> }> {
  const { data, response } = await api.GET('/api/v1/document-sources', { params: { query: kind ? { kind } : {} } });
  if (data === undefined) throw new Error(`Failed to load documents (${response.status})`);
  return { rows: data.data, people: data.people ?? {} };
}

export async function createDocumentSource(kind: DocumentKind, title: string): Promise<Row> {
  const { data, response } = await api.POST('/api/v1/document-sources', { body: { kind, title, blocks: [] } });
  if (data === undefined) throw new Error(`Failed to create the document (${response.status})`);
  return data.data;
}

type FileResponse = components['schemas']['DocumentSourceFileResponse'];
/** `POST /document-sources/{id}/drafts` (M4c), typed by hand until the client is regenerated. */
type DraftsPost = (url: string, options: { body: { title?: string } }) => Promise<{ data?: { data: Row }; response: Response }>;
type RecordResponse = components['schemas']['DocumentEmbedRecordResponse']['data'];

/**
 * The upload is multipart, which the typed client cannot express for a body
 * (openapi-typescript types it as `{ file: string }`), so `api.POST` is recast
 * for this one path, as branding-upload.ts and plugin-upload.ts do.
 */
type MultipartPost = (url: string, options: { body: FormData }) => Promise<{ data?: FileResponse; response: Response }>;

function toRecordView(row: RecordResponse): RecordView {
  return {
    typeLabel: row.type_label,
    title: row.title,
    subtitle: row.subtitle ?? undefined,
    amount: row.amount ?? undefined,
    status: row.status ?? undefined,
    href: row.href ?? undefined,
  };
}

/**
 * Live data for one document's rich blocks (editor M3). Every call is the
 * reader's own: a record or chart they may not see comes back as null, which
 * the block shows as hidden rather than as an error.
 */
async function loadServices(id: string): Promise<EditorServices> {
  // Plugin blocks (editor M7, E.17-E.20): a workspace without any still edits.
  const [{ data }, pluginBlocks] = await Promise.all([
    api.GET('/api/v1/document-embeds'),
    api.GET('/api/v1/document-blocks').then((r) => r.data?.data).catch(() => undefined),
  ]);
  const fileUrl = (fileId: string) => `/api/v1/document-sources/${Number(id)}/files/${encodeURIComponent(fileId)}/content`;

  return {
    recordTypes: data?.data.record_types ?? [],
    ...(pluginBlocks ? { pluginBlocks: pluginBlocks as unknown as PluginBlocks } : {}),
    // Whity's own renderer draws a plugin block's declared view; no plugin code runs.
    renderPluginView: (view) => createElement(BlockRenderer, { blocks: view as Parameters<typeof BlockRenderer>[0]['blocks'] }),
    async enablePlugin(plugin) {
      const { response } = await api.POST('/api/v1/workspace-plugins/{plugin}/enable', { params: { path: { plugin } } });
      if (!response.ok) throw new Error(`Failed to switch the plugin on (${response.status})`);
    },
    chartSources: data?.data.chart_sources ?? [],
    fileUrl,
    async resolveRecord(ref) {
      const { data: record, response } = await api.GET('/api/v1/document-embeds/records/{type}/{id}', {
        params: { path: { type: ref.type, id: ref.id } },
      });
      if (response.status === 404) return null;
      if (record === undefined) throw new Error(`Failed to load the record (${response.status})`);
      return toRecordView(record.data);
    },
    async loadChart(source) {
      // The block's params travel as the query string; the spec has no fixed list of them.
      const query = new URLSearchParams(source.params ?? {}).toString();
      const { data: chart, response } = await api.GET('/api/v1/document-embeds/charts/{key}', {
        params: { path: { key: source.query } },
        querySerializer: () => query,
      });
      if (response.status === 404) return null;
      if (chart === undefined) throw new Error(`Failed to load the chart (${response.status})`);
      return { points: chart.data.points, valueLabel: chart.data.value_label, subtitle: chart.data.subtitle };
    },
    async uploadFile(file): Promise<UploadedFile> {
      const body = new FormData();
      body.append('file', file);
      const post = api.POST as unknown as MultipartPost;
      const { data: up, response } = await post(`/api/v1/document-sources/${Number(id)}/files`, { body });
      if (up === undefined) throw new Error(`Failed to upload the file (${response.status})`);
      return {
        fileId: String(up.data.id),
        url: up.data.url,
        name: up.data.filename ?? file.name,
        size: up.data.byte_size,
        mime: up.data.content_type,
      };
    },
  };
}

/** Saves the PDF the server returns under the template's name. */
function download(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `${filename || 'document'}.pdf`;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** How a refusal reads: the server's answer, our own sentence when it has none, and the status. */
type SayRefused = (answer: unknown, fallback: string, status: number) => string;

/** The requests whose refusals a person reads in full: saving, printing labels, and making a document. */
function refusable(say: SayRefused): Required<Pick<DocumentEditorAdapter, 'save' | 'printLabels' | 'issue'>> {
  return {
    async printLabels(id, source, filename) {
      // The CSV goes as text with this print and is never stored (E.43).
      const body =
        source.kind === 'records'
          ? { records: source.records.map((r) => `${r.type}:${r.id}`) }
          : { csv: await source.file.text(), columns: source.columns };
      const { data, error, response } = await api.POST('/api/v1/document-sources/{id}/print-labels', {
        params: { path: { id: Number(id) } },
        body,
        parseAs: 'blob',
      });
      if (data === undefined) {
        // Without a sentence the dialog has its own.
        throw new Error(say(error, '', response.status));
      }
      const result = {
        count: Number(response.headers.get('X-Labels-Count') ?? 0),
        clipped: Number(response.headers.get('X-Labels-Clipped') ?? 0),
      };
      const deliver = () => download(data as Blob, filename);
      // A label that lost something waits for the person's yes (WHIT-2317).
      if (result.clipped > 0) return { ...result, deliver };
      deliver();
      return result;
    },

    async issue(id, request): Promise<IssueResult> {
      const values = Object.fromEntries(Object.entries(request.values).map(([key, value]) => [`template.${key}`, value]));
      const { data, error, response } = await api.POST('/api/v1/documents', {
        body: {
          document_source_id: Number(id),
          ...(request.record ? { record: request.record } : {}),
          ...(Object.keys(values).length ? { values } : {}),
        },
      });
      if (data !== undefined) return { ok: true, documentId: data.data.id };
      // A refusal the person can act on comes back in the server's words (E.27).
      const body = error as { details?: { missing?: unknown } } | undefined;
      if (response.status === 422 || response.status === 409) {
        const missing = Array.isArray(body?.details?.missing) ? body.details.missing.filter((m): m is string => typeof m === 'string') : [];
        return {
          ok: false,
          message: say(error, `The document wasn't issued (${response.status})`, response.status),
          missing,
        };
      }
      throw new Error(say(error, `Failed to issue the document (${response.status})`, response.status));
    },

    async save(id, patch, version): Promise<SaveResult> {
      const { data, error, response } = await api.PUT('/api/v1/document-sources/{id}/draft', {
        params: { path: { id: Number(id) } },
        headers: { 'If-Match': `"${version}"` },
        body: {
          ...(patch.title !== undefined ? { title: patch.title } : {}),
          blocks: patch.blocks as unknown as Row['blocks'],
          ...(patch.page || patch.labels ? { page: { ...patch.page, ...(patch.labels ? { labels: patch.labels } : {}) } as Row['page'] } : {}),
          ...(patch.ownFields ? { own_fields: patch.ownFields } : {}),
          // E.44 (WHIT-785): sent only when the picker set it; null follows the workspace default.
          ...(patch.theme !== undefined ? { theme: patch.theme as Row['theme'] } : {}),
        },
      });
      if (response.status === 409) {
        return { ok: false, conflict: true, currentVersion: versionFrom(response, version) };
      }
      if (data === undefined) {
        // Only a reason with a code has words for a person; the editor says the rest itself.
        const why = codedAnswer(error);
        if (why !== undefined) return { ok: false, conflict: false, refused: say(why, '', response.status) };
        throw new Error(`Failed to save the document (${response.status})`);
      }
      return {
        ok: true,
        version: versionFrom(response, data.data.draft_version),
        updatedAt: data.data.updated_at,
        updatedBy: lastEditor(data.data),
        resolvedTheme: themeOf(data.data),
      };
    },
  };
}

export const documentSourcesAdapter: DocumentEditorAdapter = {
  ...refusable((answer, fallback, status) => refusedText(answer, 'en', {}, fallback, status)),

  loadServices,
  // M5: comments and suggestions.
  ...collabAdapter,
  // M6: Ask an agent.
  ...agentsAdapter,
  // M7: saved blocks.
  ...savedBlocksAdapter,

  async loadTemplate(recordType): Promise<TemplateSetup> {
    const [{ data, response }, logos] = await Promise.all([
      api.GET('/api/v1/document-fields', { params: { query: recordType ? { recordType } : {} } }),
      loadLogos(),
    ]);
    if (data === undefined) throw new Error(`Failed to load the fields (${response.status})`);
    // The print colour comes with the document now (resolvedTheme), not with the fields.
    return {
      fields: data.data.groups as FieldGroup[],
      letterhead: data.data.letterhead,
      letterheadParts: data.data.letterhead_parts,
      ...(logos ? { logos } : {}),
    };
  },

  async findRecords(recordType, query) {
    const { data, response } = await api.GET('/api/v1/document-fields/records', {
      params: { query: { recordType, ...(query ? { q: query } : {}) } },
    });
    if (data === undefined) throw new Error(`Failed to find records (${response.status})`);
    return data.data.map((r) => ({ ref: `${recordType}:${r.id}`, label: r.label }));
  },

  async preview(id, record): Promise<FieldPreview | null> {
    const { data, response } = await api.GET('/api/v1/document-sources/{id}/preview', {
      params: { path: { id: Number(id) }, query: record ? { record } : {} },
    });
    if (response.status === 404) return null;
    if (data === undefined) throw new Error(`Failed to preview (${response.status})`);
    return { label: data.data.label, values: data.data.values };
  },

  async publishCheck(id): Promise<PublishBlocker[]> {
    const { data, response } = await api.GET('/api/v1/document-sources/{id}/publish-check', { params: { path: { id: Number(id) } } });
    if (data === undefined) throw new Error(`Failed to check the template (${response.status})`);
    return data.data as PublishBlocker[];
  },

  async publish(id, version): Promise<number> {
    const { data, response } = await api.POST('/api/v1/document-sources/{id}/publish', {
      params: { path: { id: Number(id) } },
      headers: { 'If-Match': `"${version}"` },
    });
    if (data === undefined) throw new Error(`Failed to publish (${response.status})`);
    return data.data.published_version;
  },

  async exportPdf(id, record, filename) {
    const { data, response } = await api.POST('/api/v1/document-sources/{id}/render', {
      params: { path: { id: Number(id) } },
      body: record ? { record } : {},
      parseAs: 'blob',
    });
    if (data === undefined) throw new Error(`Failed to print (${response.status})`);
    download(data as Blob, filename);
  },

  async loadVersion(id, version): Promise<VersionContent> {
    const { data, response } = await api.GET('/api/v1/document-sources/{id}/versions/{version}', {
      params: { path: { id: Number(id), version } },
    });
    if (data === undefined) throw new Error(`Failed to load the published version (${response.status})`);
    const v = data.data;
    return {
      title: v.title,
      blocks: (v.blocks ?? []) as unknown as Block[],
      ...pageOf(v.page as Row['page']),
      ownFields: v.own_fields?.length ? v.own_fields : undefined,
      resolvedTheme: (v.theme_resolved as ResolvedDocumentTheme | null | undefined) ?? null,
    };
  },

  async copyForIssue(id): Promise<string> {
    // "Edit before issuing": a personal letter made from the template's
    // published version. Recast until the regenerated client carries the route.
    const post = api.POST as unknown as DraftsPost;
    const { data, response } = await post(`/api/v1/document-sources/${Number(id)}/drafts`, { body: {} });
    if (data === undefined) throw new Error(`Failed to make a draft to edit (${response.status})`);
    return String(data.data.id);
  },

  /** WHIT-785: the themes a document may pick, the workspace default first. */
  async listThemes(): Promise<ThemeChoice[]> {
    const { data } = await api.GET('/api/v1/document-themes', {});
    return themeChoices(data?.data);
  },

  async load(id: string): Promise<LoadedDocument> {
    const { data, response } = await api.GET('/api/v1/document-sources/{id}', { params: { path: { id: Number(id) } } });
    if (data === undefined) throw new Error(`Failed to load the document (${response.status})`);
    return {
      document: toDocument(data.data),
      version: versionFrom(response, data.data.draft_version),
      resolvedTheme: themeOf(data.data),
    };
  },
};

/** The same adapter, with refusals worded by `say`, in the reader's language (#3480). */
export function documentSourcesSaying(say: SayRefused): DocumentEditorAdapter {
  return { ...documentSourcesAdapter, ...refusable(say) };
}
