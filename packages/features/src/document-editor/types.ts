import type { EditorAgentChoice, EditorAgentRequest, NewAgentRequest } from '@whity/ui/editor/agents';
import type {
  DecideAllFilter,
  Decision,
  MentionPerson,
  NewComment,
  NewSuggestion,
  RailSuggestion,
  RailThread,
} from '@whity/ui/editor/collab';
import type { Inline, LabelPrintSource, PublishBlocker, ResolvedDocumentTheme, SavedBlock, WhityDocument } from '@whity/ui/editor/contract';
import type { FieldGroup } from '@whity/ui/editor/fields';
import type { BrandLogos, Letterhead, LetterheadParts } from '@whity/ui/editor/page-view';
import type { EditorServices, FieldPreview, NewSavedBlock } from '@whity/ui/editor/services';

/** A document as the server keeps it: the contract's document plus its draft version. */
export interface LoadedDocument {
  document: WhityDocument;
  /** The draft version this copy is at (the server's ETag). */
  version: number;
  /** E.44: the theme the draft resolves to (the print colour and letterhead); absent when the server sends none. */
  resolvedTheme?: ResolvedDocumentTheme | null;
}

/** The longest title the server keeps (`DocumentSourcesApiHandler::MAX_TITLE`), in characters. */
export const TITLE_MAX = 255;

/** What a save sends: the fields of the document the editor changes. A title that is too long is left out. */
export type DraftPatch = Pick<WhityDocument, 'blocks'> &
  Partial<Pick<WhityDocument, 'title' | 'lang' | 'defaultView' | 'fullWidth' | 'page' | 'labels' | 'ownFields' | 'theme'>>;

/** A theme the document can pick (E.44, `TplDocThemes`). */
export interface ThemeChoice {
  ref: string;
  scope: 'system' | 'tenant';
  name: string;
  nameAr: string;
  /** Its own print colour, when it sets one. */
  accent?: string;
  /** The workspace default: documents with no theme of their own use it. */
  isDefault: boolean;
}

export type SaveResult =
  /** `resolvedTheme`: the saved draft's theme, when the server returns the row. */
  | { ok: true; version: number; updatedAt: string; updatedBy?: WhityDocument['updatedBy']; resolvedTheme?: ResolvedDocumentTheme | null }
  /** Someone saved in between; nothing was written. */
  | { ok: false; conflict: true; currentVersion: number }
  /** The server refused it and said why: `refused` is for the person, in their language. */
  | { ok: false; conflict: false; refused: string };

/**
 * How the editor screen reaches the server. Every method throws on a network
 * or API failure other than a conflict, which `save` reports as a result.
 */
export interface DocumentEditorAdapter {
  load(id: string): Promise<LoadedDocument>;
  save(id: string, patch: DraftPatch, version: number): Promise<SaveResult>;
  /**
   * Live data and storage for the document's rich blocks (M3): records,
   * charts and uploads, each answered within the reader's permissions.
   * Without it, those blocks say what is missing instead of loading.
   */
  loadServices?(id: string): Promise<EditorServices>;
  /** The themes a document may pick, the workspace default marked (E.44). Without it, no theme picker. */
  listThemes?(): Promise<ThemeChoice[]>;
  /**
   * Templates (M4): the fields the record type offers and the tenant's
   * letterhead lines and logos; the document's theme picks among them (E.44). Without it, a template edits like any
   * document, without fields, preview or Publish.
   */
  loadTemplate?(recordType: string | null): Promise<TemplateSetup>;
  /** Records of a type the reader may preview with, newest first. */
  findRecords?(recordType: string, query: string): Promise<RecordChoice[]>;
  /** E.12: each field's value for one record (`type:id`), or null when hidden or missing. */
  preview?(id: string, record: string | null): Promise<FieldPreview | null>;
  /** E.37: what blocks publishing the draft at `version`. */
  publishCheck?(id: string): Promise<PublishBlocker[]>;
  /** E.9: publishes the draft at `version`; resolves to the new published version. Throws when refused. */
  publish?(id: string, version: number): Promise<number>;
  /** The PDF through Whity Render: the published version filled for one record. */
  exportPdf?(id: string, record: string | null, filename: string): Promise<void>;
  /**
   * E.43: a label sheet's PDF, one label per record or CSV row, downloaded as
   * `filename`. Throws with the server's sentence when refused.
   */
  printLabels?(id: string, source: LabelPrintSource, filename: string): Promise<LabelPrintResult>;
  /** M4c: what a published version says, to issue from (read-only). */
  loadVersion?(id: string, version: number): Promise<VersionContent>;
  /**
   * M4c "Edit before issuing" (`POST .../drafts`): a personal letter made from the template's
   * published version, keeping its record type and own fields. Resolves to its id.
   */
  copyForIssue?(id: string): Promise<string>;
  /**
   * M4c: issues a document from a template's published version, or from a
   * letter as it is now. A refusal the person can act on (missing fields, no
   * published version) resolves as a result; anything else throws.
   */
  issue?(id: string, request: IssueRequest): Promise<IssueResult>;

  /* M5: comments and suggestions (E.4, E.6, E.10, E.29). Without them the editor has no rail. */

  /** The open suggestions and every thread, with the cursor `collabChanges` continues from. */
  loadCollab?(id: string): Promise<CollabSnapshot>;
  /** What changed since `cursor` (polled every 10 s while the editor is open). */
  collabChanges?(id: string, cursor: string | null): Promise<CollabChanges>;
  /** POST /suggestions: one local change from Suggesting mode. */
  suggest?(id: string, change: NewSuggestion): Promise<RailSuggestion>;
  /** Accept or reject one suggestion (documents:write). A stale or already-decided one resolves as such. */
  decide?(id: string, suggestionId: string, decision: Decision): Promise<DecisionResult>;
  /** Accept or reject all open suggestions, some ids, or all from one agent. */
  decideAll?(id: string, decision: Decision, filter?: DecideAllFilter): Promise<BulkDecisionResult>;
  comment?(id: string, comment: NewComment): Promise<RailThread>;
  reply?(id: string, threadId: string, body: Inline[], mentions: string[]): Promise<RailThread['messages'][number]>;
  resolveThread?(id: string, threadId: string): Promise<RailThread>;
  reopenThread?(id: string, threadId: string): Promise<RailThread>;
  /** People to @mention: workspace members who can read the document. Never called with an empty query. */
  searchPeople?(id: string, query: string): Promise<MentionPerson[]>;

  /* M6: Ask an agent (EditorAgents). Without them the editor offers no agent. */

  /** The agents this person uses, ending with "any of my agents" (`anyLabel`). */
  agentChoices?(anyLabel: string): Promise<EditorAgentChoice[]>;
  /** This person's requests on the document, newest first. */
  agentRequests?(id: string): Promise<EditorAgentRequest[]>;
  askAgent?(id: string, request: NewAgentRequest): Promise<EditorAgentRequest>;
  stopAgentRequest?(requestId: string): Promise<EditorAgentRequest>;

  /* M7: saved blocks (EditorCustomBlocks, E.21–E.24). Without them the editor offers none. */

  /** This person's own saved blocks and the workspace library's. */
  savedBlocks?(): Promise<SavedBlock[]>;
  /** Saves blocks to the library; resolves to the saved block. Throws when refused. */
  saveBlock?(block: NewSavedBlock): Promise<SavedBlock>;
}

export interface CollabSnapshot {
  suggestions: RailSuggestion[];
  threads: RailThread[];
  cursor: string | null;
}

export interface CollabChanges {
  cursor: string | null;
  draftVersion: number;
  /** Suggestions changed since the cursor, any status (decided ones leave the rail). */
  suggestions: RailSuggestion[];
  /** Threads changed since the cursor, whole. */
  threads: RailThread[];
}

export type DecisionResult =
  | { ok: true; draftVersion: number }
  /** 409: the anchor text has gone (`suggestion_stale`) or someone decided first (`already_decided`). */
  | { ok: false; reason: 'stale' | 'already_decided' };

export interface BulkDecisionResult {
  decided: string[];
  stale: string[];
  draftVersion: number;
}

/** What one published version holds: what a document issued from it prints. */
export type VersionContent = Pick<WhityDocument, 'title' | 'blocks'> &
  Partial<Pick<WhityDocument, 'page' | 'labels' | 'ownFields'>> & {
    /** E.44: the theme frozen when the version was published, which its documents print with. */
    resolvedTheme?: ResolvedDocumentTheme | null;
  };

/** What issuing sends: the record, and the values of the template's own fields by key. */
export interface IssueRequest {
  /** `type:id`; null when the template has no record type. */
  record: string | null;
  /** Own field values by key (`reference`, not `template.reference`); blanks are left out. */
  values: Record<string, string>;
}

export type IssueResult =
  | { ok: true; documentId: number }
  /** The server refused: its sentence, and the field paths it said have no value. */
  | { ok: false; message: string; missing: string[] };

/** What a label print did: how many labels, and how many could not hold everything on them. */
export interface LabelPrintResult {
  count: number;
  clipped: number;
  /** Set when some labels lost something: the file waits, and this hands it over once the person agrees. */
  deliver?: () => void;
}

export interface TemplateSetup {
  fields: FieldGroup[];
  /** The tenant's name and its default letterhead lines, for a document without a theme. */
  letterhead: Letterhead;
  /** Every letterhead line by its theme name; the theme's `letterhead.lines` picks and orders them. */
  letterheadParts?: LetterheadParts;
  /** The tenant's uploaded logos; the theme's `letterhead.logo` picks one. */
  logos?: BrandLogos;
}

export interface RecordChoice {
  /** `type:id`, as preview and render take it. */
  ref: string;
  label: string;
}
