/**
 * The workspace document theme screen's data (design 3.4, `TplFormPrintStyle`,
 * WHIT-1024): the shapes `/api/document-themes` answers with, and the pure
 * steps between them and the screen — what a control shows, what changed and
 * the PATCH body a save sends. Kept free of React so the tests pin the save
 * payload without rendering the page.
 */

/** One allowed value of an enum or list option, with its two labels. */
export interface OptionValue {
  value: string;
  label: string;
  labelAr: string;
}

/** A Documents-tab token from `GET /api/document-themes/schema`. */
export interface TokenSchema {
  key: string;
  type: 'color' | 'enum' | 'list' | 'boolean';
  overridable: boolean;
  label: string;
  labelAr: string;
  description?: string;
  descriptionAr?: string;
  max?: number;
  values?: OptionValue[];
}

/** A Form printouts option: `form.header`, `form.sectionStyle`, … */
export interface FormOptionSchema {
  key: string;
  standard: string;
  label: string;
  labelAr: string;
  values: OptionValue[];
}

export interface FooterPartSchema {
  key: string;
  label: string;
  labelAr: string;
  standard: boolean;
  /** Always printed (Page x of y): shown ticked and disabled. */
  fixed?: boolean;
}

export interface FormSchema {
  entitlement: string;
  /** Whether this workspace may customise its printouts (FP.2). Missing reads as allowed. */
  allowed?: boolean;
  options: FormOptionSchema[];
  footer: FooterPartSchema[];
  marks: { max: number; heightMm: number };
  /** What a paper form adds (WHIT-1708); missing on an older server. */
  colours?: FormPartSchema[];
  texts?: FormPartSchema[];
  /** What is set for each form on its own: nothing carries over to another. */
  prints?: { max: number; texts: FormPartSchema[]; control: { max: number; maxLength: number } };
  images?: FormPartSchema[];
}

/** A paper form's colour, text or image: its key in `form`, and its name. */
export interface FormPartSchema {
  key: string;
  label: string;
  labelAr: string;
}

export interface ThemeSchema {
  tokens: TokenSchema[];
  form: FormSchema;
}

export interface Mark {
  src: string;
  alt: string;
}

export interface FormTokens {
  [option: string]: unknown;
  footer?: Partial<Record<string, boolean>>;
  marks?: Mark[];
  prints?: Record<string, PrintOwn>;
}

/** One form's committee, approval number name, control lines and stamp. */
export interface PrintOwn {
  committee?: { en?: string; ar?: string };
  approvalLabel?: { en?: string; ar?: string };
  control?: string[];
  stamp?: boolean;
}

export interface Letterhead {
  logo?: string;
  lines?: string[];
  layout?: string;
}

/** A theme's own token set: only what it sets; the rest is Whity's standard. */
export interface ThemeTokens {
  accent?: string;
  accentOnDark?: string;
  accentUse?: string;
  titleFace?: string;
  largePrint?: boolean;
  letterhead?: Letterhead;
  form?: FormTokens;
}

export interface ThemeRow {
  ref: string;
  scope: 'system' | 'tenant';
  key: string;
  name: string;
  name_ar: string;
  /** The theme this one is based on; null for Whity's standard. */
  extends?: string | null;
  tokens: ThemeTokens;
  version: number;
  archived: boolean;
  default_for: string[];
  /** On `GET /{ref}`: the values it prints with in this workspace. */
  resolved?: { tokens?: ThemeTokens & { accent?: string } };
}

export const STANDARD_REF = 'whity.standard';
/** The key the workspace's own theme is made with when it has none. */
export const WORKSPACE_KEY = 'workspace';

/** `form.header` → `header`. */
export function formKey(schemaKey: string): string {
  return schemaKey.startsWith('form.') ? schemaKey.slice(5) : schemaKey;
}

/**
 * What an option prints with. A free workspace always prints the standard
 * layout (FP.2), so a locked control shows the standard, not what is stored.
 */
export function formValue(tokens: ThemeTokens, option: FormOptionSchema, locked: boolean): string {
  if (locked) return option.standard;
  const stored = tokens.form?.[formKey(option.key)];
  return typeof stored === 'string' && option.values.some((v) => v.value === stored) ? stored : option.standard;
}

export function footerValue(tokens: ThemeTokens, part: FooterPartSchema, locked: boolean): boolean {
  if (part.fixed || locked) return part.standard;
  const stored = tokens.form?.footer?.[part.key];
  return typeof stored === 'boolean' ? stored : part.standard;
}

export function withFormOption(tokens: ThemeTokens, key: string, value: string): ThemeTokens {
  return { ...tokens, form: { ...(tokens.form ?? {}), [key]: value } };
}

export function withFooterPart(tokens: ThemeTokens, key: string, on: boolean): ThemeTokens {
  return { ...tokens, form: { ...(tokens.form ?? {}), footer: { ...(tokens.form?.footer ?? {}), [key]: on } } };
}

export function withMarks(tokens: ThemeTokens, marks: Mark[]): ThemeTokens {
  const form = { ...(tokens.form ?? {}) };
  if (marks.length === 0) delete form.marks;
  else form.marks = marks;
  return { ...tokens, form };
}

/** Nothing worth storing: unset, false, or words that are all empty. */
function isEmpty(value: unknown): boolean {
  return !value || (typeof value === 'object' && Object.values(value).every((v) => v === ''));
}

/** Set a paper form's colour, text or image; an empty one is taken away. */
export function withFormPart(tokens: ThemeTokens, key: string, value: unknown): ThemeTokens {
  const form = { ...(tokens.form ?? {}) };
  if (isEmpty(value)) delete form[key];
  else form[key] = value;
  return { ...tokens, form };
}

/** Set one document's own part (`print` is its key in `form.prints`); one with none left is taken away. */
export function withPrintPart(tokens: ThemeTokens, print: string, key: keyof PrintOwn, value: unknown): ThemeTokens {
  const prints = { ...(tokens.form?.prints ?? {}) };
  const own: Record<string, unknown> = { ...prints[print] };
  if (isEmpty(value)) delete own[key];
  else own[key] = value;
  if (Object.keys(own).length === 0) delete prints[print];
  else prints[print] = own;
  return withFormPart(tokens, 'prints', prints);
}

/** The paper form's parts beside its option cards, for the save bar. */
export function formParts(schema: FormSchema): FormPartSchema[] {
  return [...(schema.colours ?? []), ...(schema.texts ?? []), ...(schema.images ?? [])];
}

/** Set (or, with undefined, clear) a Documents-tab token by its schema path. */
export function withToken(tokens: ThemeTokens, path: string, value: unknown): ThemeTokens {
  const next: ThemeTokens = { ...tokens };
  if (path.startsWith('letterhead.')) {
    const part = path.slice('letterhead.'.length) as keyof Letterhead;
    const letterhead: Letterhead = { ...(tokens.letterhead ?? {}) };
    if (value === undefined) delete letterhead[part];
    else (letterhead as Record<string, unknown>)[part] = value;
    if (Object.keys(letterhead).length === 0) delete next.letterhead;
    else next.letterhead = letterhead;
    return next;
  }
  const record = next as Record<string, unknown>;
  if (value === undefined) delete record[path];
  else record[path] = value;
  return next;
}

/** A token's own value by its schema path, or undefined when the theme doesn't set it. */
export function tokenValue(tokens: ThemeTokens, path: string): unknown {
  if (path.startsWith('letterhead.')) {
    return (tokens.letterhead as Record<string, unknown> | undefined)?.[path.slice('letterhead.'.length)];
  }
  return (tokens as Record<string, unknown>)[path];
}

/** Key order doesn't count as a change. */
function stable(value: unknown): string {
  return JSON.stringify(value, (_key, v: unknown) =>
    v !== null && typeof v === 'object' && !Array.isArray(v)
      ? Object.fromEntries(Object.entries(v as Record<string, unknown>).sort(([a], [b]) => a.localeCompare(b)))
      : v
  );
}

export function sameTokens(a: ThemeTokens, b: ThemeTokens): boolean {
  return stable(a) === stable(b);
}

/**
 * What changed, as the schema keys of the options that differ, for the save
 * bar's "You changed …". Documents-tab tokens by path, form options as
 * `form.<key>`, then `form.footer` and `form.marks`.
 */
export function changedKeys(saved: ThemeTokens, draft: ThemeTokens, schema: ThemeSchema): string[] {
  const out: string[] = [];
  for (const token of schema.tokens) {
    if (stable(tokenValue(saved, token.key)) !== stable(tokenValue(draft, token.key))) out.push(token.key);
  }
  for (const option of schema.form.options) {
    const key = formKey(option.key);
    if (stable(saved.form?.[key]) !== stable(draft.form?.[key])) out.push(option.key);
  }
  for (const { key } of formParts(schema.form)) {
    if (stable(saved.form?.[key]) !== stable(draft.form?.[key])) out.push(`form.${key}`);
  }
  if (stable(saved.form?.prints ?? {}) !== stable(draft.form?.prints ?? {})) out.push('form.prints');
  if (stable(saved.form?.footer ?? {}) !== stable(draft.form?.footer ?? {})) out.push('form.footer');
  if (stable(saved.form?.marks ?? []) !== stable(draft.form?.marks ?? [])) out.push('form.marks');
  return out;
}

/**
 * The PATCH a save sends: the whole token set, since `tokens` replaces the
 * theme's set, with the version it was read at as If-Match so a change made
 * in between is refused (409) rather than overwritten.
 */
export function savePayload(theme: Pick<ThemeRow, 'ref' | 'version'>, draft: ThemeTokens): {
  url: string;
  init: { method: 'PATCH'; headers: Record<string, string>; body: string };
} {
  return {
    url: `/api/v1/document-themes/${encodeURIComponent(theme.ref)}`,
    init: {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json', 'If-Match': `"${theme.version}"` },
      body: JSON.stringify({ tokens: draft }),
    },
  };
}

/** The live preview's body: the unsaved form, letterhead and print colour. */
export function previewBody(draft: ThemeTokens, lang: 'en' | 'ar', formKey?: string): Record<string, unknown> {
  const body: Record<string, unknown> = { form: draft.form ?? {}, lang };
  if (formKey) body.formKey = formKey;
  if (draft.letterhead) body.letterhead = draft.letterhead;
  if (draft.accent) body.accent = draft.accent;
  return body;
}

export const MARK_TYPES = ['image/png', 'image/jpeg', 'image/webp'] as const;
export const MARK_MAX_BYTES = 300 * 1024;

/** Why a file can't be a mark, or null when it can. */
export function markProblem(file: { type: string; size: number }): 'type' | 'size' | null {
  if (!(MARK_TYPES as readonly string[]).includes(file.type)) return 'type';
  if (file.size > MARK_MAX_BYTES) return 'size';
  return null;
}

/** Days left of a trial ending at `end`, never below 0. */
export function trialDaysLeft(end: string | null | undefined, now: Date = new Date()): number | null {
  if (!end) return null;
  const at = Date.parse(end);
  if (Number.isNaN(at)) return null;
  return Math.max(0, Math.ceil((at - now.getTime()) / 86_400_000));
}

/** Relative luminance of a #RRGGBB colour (WCAG 2), or null for anything else. */
function luminance(hex: string): number | null {
  const m = /^#?([0-9a-f]{6})$/i.exec(hex.trim());
  if (!m) return null;
  const n = parseInt(m[1], 16);
  const channel = (c: number) => {
    const s = c / 255;
    return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel((n >> 16) & 255) + 0.7152 * channel((n >> 8) & 255) + 0.0722 * channel(n & 255);
}

/**
 * How well a print colour reads on white paper, as the contrast ratio rounded
 * down to one decimal (5.1 for "5.1:1"), or null when it isn't a hex colour. 4.5 is
 * the line text needs (the server darkens a lighter accent for print).
 */
export function contrastOnWhite(hex: string | undefined | null): number | null {
  if (!hex) return null;
  const l = luminance(hex);
  if (l === null) return null;
  // Rounded down, so a colour just under the line never reads as passing it.
  return Math.floor((1.05 / (l + 0.05)) * 10 + 1e-9) / 10;
}

export const READABLE_ON_WHITE = 4.5;

/** A theme's name in the reader's language, falling back to the other one. */
export function themeName(row: Pick<ThemeRow, 'name' | 'name_ar'>, ar: boolean): string {
  return ar ? row.name_ar || row.name : row.name || row.name_ar;
}

/**
 * A key for a new theme from its English name: lowercase letters, digits and
 * underscores, at most 40, never one the workspace already has.
 */
export function newThemeKey(name: string, taken: string[]): string {
  const base = (name.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '') || 'theme').slice(0, 34);
  let key = base;
  for (let n = 2; taken.includes(key); n++) key = `${base}_${n}`;
  return key;
}
