/**
 * The simple formatting of a team chat message (design section 47 §3, WHIT-1492).
 *
 * A message is stored as the text that was typed. These functions read the
 * marks people know from other work chats and say what to draw; they never
 * produce HTML.
 *
 * - `*bold*` or `**bold**`, `_italic_`, `~struck~`, `` `code` ``, and web addresses.
 * - A block between lines of three backticks, `> ` for a quote, `- ` for a list.
 *
 * A mark counts only at the edge of a word, so `2*3*4` and `file_name_here`
 * stay as typed.
 */

/**
 * A channel as it is written: its name after a #. On a right-to-left screen the
 * two are kept together, or the # of a Latin name would land behind it.
 */
export function channelLabel(name: string): string {
  const rtl = typeof document !== 'undefined' && document.documentElement.dir === 'rtl';
  return rtl ? `⁨#${name}⁩` : `#${name}`;
}

/**
 * A name inside a sentence, kept together in its own direction: without this,
 * the Latin letters and numbers of a name like "هياكل البيانات CS 201" end up on
 * the other side of the sentence's words. A Latin name in a left-to-right page
 * needs nothing and stays as it is.
 */
export function nameInSentence(name: string): string {
  const rtl = typeof document !== 'undefined' && document.documentElement.dir === 'rtl';
  return name !== '' && (rtl || /[\u0590-\u08ff\ufb1d-\ufefc]/.test(name)) ? `\u2068${name}\u2069` : name;
}

export type ChatInline =
  | { type: 'text'; text: string }
  | { type: 'code'; text: string }
  | { type: 'link'; href: string }
  | { type: 'mention'; text: string }
  | { type: 'bold' | 'italic' | 'strike'; children: ChatInline[] };

export type ChatTextBlock =
  | { type: 'text'; text: string }
  | { type: 'quote'; text: string }
  | { type: 'list'; items: string[] }
  | { type: 'code'; text: string };

const WORD = /[\p{L}\p{N}]/u;
const MARKS = { '*': 'bold', _: 'italic', '~': 'strike' } as const;
const FENCE = '```';

function escapeRegExp(s: string): string {
  return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/** A web address without the punctuation of the sentence around it. */
function trimAddress(raw: string): string {
  let url = raw;
  while (url !== '') {
    const last = url[url.length - 1];
    const unopened = last === ')' && url.split(')').length > url.split('(').length;
    if (!unopened && !/[.,!?;:'"*~،؛؟»”’]/.test(last)) break;
    url = url.slice(0, -1);
  }
  return url;
}

/** Where the mark that opened before `start` closes on the same line, or -1. */
function closingMark(text: string, start: number, mark: string): number {
  const line = text.indexOf('\n', start);
  const limit = line === -1 ? text.length : line;
  for (let i = text.indexOf(mark, start + 1); i !== -1 && i < limit; i = text.indexOf(mark, i + 1)) {
    const next = text[i + mark.length];
    if (/\S/.test(text[i - 1]) && (next === undefined || (!WORD.test(next) && next !== mark[0]))) return i;
  }
  return -1;
}

/** One paragraph, as the pieces to draw. `names` are the mentions in it, with their @. */
export function parseChatInline(text: string, names: string[] = []): ChatInline[] {
  const mentions = names.filter((n) => n.length > 1).sort((a, b) => b.length - a.length);
  const token = new RegExp(
    [
      '`([^`\\n]+)`',
      '(https?:\\/\\/[^\\s<>]+)',
      `(${mentions.length > 0 ? mentions.map(escapeRegExp).join('|') : '(?!)'})`,
      '(\\*\\*|[*_~])(?=\\S)',
    ].join('|'),
    'giu'
  );
  const out: ChatInline[] = [];
  let from = 0;
  const textTo = (end: number) => {
    if (end > from) out.push({ type: 'text', text: text.slice(from, end) });
  };
  for (let m = token.exec(text); m !== null; m = token.exec(text)) {
    const at = m.index;
    let end = at + m[0].length;
    let node: ChatInline | null = null;
    if (m[1] !== undefined) {
      node = { type: 'code', text: m[1] };
    } else if (m[2] !== undefined) {
      const href = trimAddress(m[2]);
      if (/^https?:\/\/./i.test(href)) {
        end = at + href.length;
        node = { type: 'link', href };
      }
    } else if (m[3] !== undefined) {
      node = { type: 'mention', text: m[3] };
    } else if (at === 0 || !WORD.test(text[at - 1])) {
      const mark = m[4];
      const close = closingMark(text, at + mark.length, mark);
      if (close !== -1) {
        end = close + mark.length;
        node = { type: MARKS[mark[0] as keyof typeof MARKS], children: parseChatInline(text.slice(at + mark.length, close), names) };
      }
    }
    token.lastIndex = end;
    if (node !== null) {
      textTo(at);
      out.push(node);
      from = end;
    }
  }
  textTo(text.length);
  return out;
}

/** A message's blocks: paragraphs as typed, quotes, lists and code. */
export function parseChatBlocks(text: string): ChatTextBlock[] {
  const out: ChatTextBlock[] = [];
  const push = (type: 'text' | 'quote', line: string) => {
    const last = out[out.length - 1];
    if (last?.type === type) last.text += `\n${line}`;
    else out.push({ type, text: line });
  };
  // Every second part is code. A block that was never closed stays as typed.
  const parts = text.split(FENCE);
  if (parts.length % 2 === 0) parts.splice(-2, 2, parts.slice(-2).join(FENCE));
  parts.forEach((part, i) => {
    if (i % 2 === 1) {
      const code = part.replace(/^\n/, '').replace(/\n$/, '');
      if (code.trim() !== '') out.push({ type: 'code', text: code });
      return;
    }
    // The line breaks beside a code block belong to the block.
    let prose = part;
    if (i > 0) prose = prose.replace(/^\n/, '');
    if (i < parts.length - 1) prose = prose.replace(/\n$/, '');
    if (prose === '') return;
    for (const line of prose.split('\n')) {
      const quote = /^> ?(.*)$/.exec(line);
      const item = /^[-•] (.+)$/.exec(line);
      const last = out[out.length - 1];
      if (quote) push('quote', quote[1]);
      else if (item && last?.type === 'list') last.items.push(item[1]);
      else if (item) out.push({ type: 'list', items: [item[1]] });
      else push('text', line);
    }
  });
  return out;
}

function words(nodes: ChatInline[]): string {
  return nodes.map((n) => ('children' in n ? words(n.children) : n.type === 'link' ? n.href : n.text)).join('');
}

/** The words without their marks, on one line: for the chat list, a quote or a pin. */
export function plainChatText(text: string): string {
  return parseChatBlocks(text)
    .map((b) => (b.type === 'code' ? b.text : words(parseChatInline(b.type === 'list' ? b.items.join(' ') : b.text))))
    .join(' ')
    .replace(/\s+/g, ' ')
    .trim();
}

// ── Marking what search found (WHIT-1498) ────────────────────────────────────

/** Letters search takes for one another, as `SearchText` on the server does. */
const SAME_LETTER: Record<string, string> = { أ: 'ا', إ: 'ا', آ: 'ا', ٱ: 'ا', ة: 'ه', ى: 'ي' };

/** The text as search compares it, and where each of its letters is in the text. */
function folded(text: string): { text: string; at: number[] } {
  let out = '';
  const at: number[] = [];
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    // Vowel marks and the stretching line count for nothing.
    if (/[\u064B-\u0652\u0670\u0640]/.test(c)) continue;
    const digit = /[\u0660-\u0669]/.test(c) ? c.charCodeAt(0) - 0x660 : /[\u06F0-\u06F9]/.test(c) ? c.charCodeAt(0) - 0x6f0 : null;
    const same = digit !== null ? String(digit) : (SAME_LETTER[c] ?? c.toLowerCase());
    out += same;
    for (let j = 0; j < same.length; j++) at.push(i);
  }
  at.push(text.length);
  return { text: out, at };
}

/** Where the words are in the text, in order and not overlapping. */
export function findWords(text: string, wanted: string[]): [number, number][] {
  const needles = wanted.map((w) => folded(w.trim().replace(/\s+/g, ' ')).text).filter((w) => w !== '');
  if (needles.length === 0) return [];
  const hay = folded(text);
  const token = new RegExp(needles.sort((a, b) => b.length - a.length).map(escapeRegExp).join('|'), 'gu');
  const out: [number, number][] = [];
  for (let m = token.exec(hay.text); m !== null; m = token.exec(hay.text)) {
    out.push([hay.at[m.index], hay.at[m.index + m[0].length]]);
  }
  return out;
}

/** The part of a long text where the first of the words is. */
export function snippetAround(text: string, wanted: string[], length = 240): string {
  if (text.length <= length) return text;
  const first = findWords(text, wanted)[0]?.[0] ?? 0;
  const space = first < length / 2 ? 0 : text.indexOf(' ', first - 60) + 1;
  const start = space > first ? first : space;
  return `${start > 0 ? '… ' : ''}${text.slice(start, start + length).trimEnd()}${start + length < text.length ? ' …' : ''}`;
}
