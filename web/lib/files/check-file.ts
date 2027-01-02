/**
 * What the page can tell about a file before sending it (WHIT-2078), so the answer
 * comes at once: its kind, its size, whether it is empty, damaged or asks for a
 * password. Only a help: the server checks every file again and decides. It reads
 * bytes and runs nothing.
 */

export type FileKind = 'pdf' | 'docx' | 'png' | 'jpg';

export interface FileRules {
  kinds: readonly FileKind[];
  maxBytes: number;
}

const MB = 1024 * 1024;
const ALL_KINDS = ['pdf', 'docx', 'png', 'jpg'] as const;

/** As the server has them: `FormUploadPolicy::MAX_BYTES` and `PUBLIC_MAX_BYTES`. A test keeps them equal. */
export const SIGNED_IN_RULES: FileRules = { kinds: ALL_KINDS, maxBytes: 10 * MB };
export const PUBLIC_RULES: FileRules = { kinds: ALL_KINDS, maxBytes: 5 * MB };

const TYPES: Record<FileKind, string> = {
  pdf: 'application/pdf',
  docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  png: 'image/png',
  jpg: 'image/jpeg',
};
const NAMES: Record<FileKind, string> = { pdf: 'PDF', docx: 'Word', png: 'PNG', jpg: 'JPG' };

const ending = (name: string): string => (/\.([^.]+)$/.exec(name)?.[1] ?? '').toLowerCase();

/** The kind a file's name says, whether or not it is allowed somewhere. */
export function kindOf(name: string): FileKind | null {
  const end = ending(name) === 'jpeg' ? 'jpg' : ending(name);

  return end in TYPES ? (end as FileKind) : null;
}

/** The type a browser may be handed a copy as: always one of ours, never what the file says of itself. */
export const typeOf = (kind: FileKind): string => TYPES[kind];

/** "PDF", "Word", or the name's own ending. */
export function kindName(name: string): string {
  const kind = kindOf(name);

  return kind !== null ? NAMES[kind] : ending(name).slice(0, 8).toUpperCase();
}

export const isPicture = (name: string): boolean => ['png', 'jpg'].includes(kindOf(name) ?? '');

/** What a file picker offers. */
export const acceptOf = (rules: FileRules): string =>
  rules.kinds.map((kind) => (kind === 'docx' ? `.docx,${TYPES.docx}` : kind === 'pdf' ? `.pdf,${TYPES.pdf}` : TYPES[kind])).join(',');

/** "1.2 MB", "340 KB". */
export function fileSize(bytes: number): string {
  if (bytes >= MB) return `${(bytes / MB).toFixed(1).replace('.0', '')} MB`;

  return `${Math.max(bytes > 0 ? 1 : 0, Math.round(bytes / 1024))} KB`;
}

export type Refused = 'empty' | 'heic' | 'kind' | 'large' | 'damaged' | 'locked';

export interface Checked {
  refused?: Refused;
  /** It opens only with a password. A warning: the server takes it. */
  locked?: boolean;
}

function readText(file: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result));
    reader.onerror = () => reject(reader.error ?? new Error('unreadable'));
    // One character for each byte, so the marks below can be looked for.
    reader.readAsText(file, 'windows-1252');
  });
}

/** How each kind begins, as windows-1252 text. */
const STARTS: Record<FileKind, string> = { pdf: '%PDF-', docx: 'PK', png: '‰PNG', jpg: 'ÿØÿ' };
/** An old Office file, which is also what a Word file with a password is. */
const OLD_OFFICE = 'ÐÏ';

export async function checkFile(file: File, rules: FileRules): Promise<Checked> {
  if (file.size === 0) return { refused: 'empty' };
  if (/^hei[cf]$/.test(ending(file.name))) return { refused: 'heic' };
  const kind = kindOf(file.name);
  if (kind === null || !rules.kinds.includes(kind)) return { refused: 'kind' };
  if (file.size > rules.maxBytes) return { refused: 'large' };
  let text: string;
  try {
    text = await readText(file);
  } catch {
    // The phone may have taken it back, or a cloud folder could not fetch it.
    return { refused: 'damaged' };
  }
  if (kind === 'docx' && text.startsWith(OLD_OFFICE)) return { refused: 'locked' };
  if (!text.startsWith(STARTS[kind])) return { refused: 'damaged' };

  return kind === 'pdf' && text.includes('/Encrypt') ? { locked: true } : {};
}
