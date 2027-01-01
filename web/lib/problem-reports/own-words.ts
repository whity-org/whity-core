/**
 * Which words on a page are Whity's own (WHIT-2180).
 *
 * A picture of a page, and the steps before a report, may hold only Whity's
 * own words. A text is one of them when it is exactly a text of the catalogue
 * in the reader's language. Anything else, such as a name, an answer or a
 * text with a value filled in, is somebody's, and is covered or left out.
 */

type Catalogue = Readonly<Record<string, Readonly<Record<string, string>>>>;

/** As the server reads a key: `ReportFacts::text()`. */
export const TEXT_KEY = /^[a-z]{1,30}:[A-Za-z0-9_.-]{1,160}$/;

/** Too short to tell from somebody's initials, or as likely an answer as a button. */
const NEVER = new Set(['yes', 'no', 'true', 'false', 'نعم', 'لا', 'كلا']);
const MIN_LENGTH = 3;

let catalogue: Catalogue = {};
let product = 'Whity';
let keys: Map<string, string> | null = null;

/** As it reads on the screen: one space between words. */
export const plain = (text: string): string => text.replace(/\s+/g, ' ').trim();

/** Told whenever the texts of the reader's language change. The list is made when it is first needed. */
export function setOwnWords(next: Catalogue, productName: string): void {
  if (next === catalogue && productName === product) return;
  catalogue = next;
  product = productName;
  keys = null;
}

function allKeys(): Map<string, string> {
  if (keys !== null) return keys;
  const made = new Map<string, string>();
  // `common` first, so that a word many screens share always has the same key.
  const domains = Object.keys(catalogue).sort((a, b) => Number(b === 'common') - Number(a === 'common') || a.localeCompare(b));
  for (const domain of domains) {
    for (const [key, text] of Object.entries(catalogue[domain] ?? {})) {
      const ref = `${domain}:${key}`;
      if (typeof text !== 'string' || !TEXT_KEY.test(ref)) continue;
      // The product's name is always the same; any other hole holds somebody's value.
      const words = plain(text.replaceAll('{product}', product));
      if (words.includes('{') || words.length < MIN_LENGTH || !/\p{L}/u.test(words) || NEVER.has(words.toLowerCase())) continue;
      if (!made.has(words)) made.set(words, ref);
    }
  }
  keys = made;
  return made;
}

/** `domain:key` of a text that is exactly Whity's own, or null. */
export function ownKey(text: string): string | null {
  return allKeys().get(plain(text)) ?? null;
}

/**
 * Places whose words are somebody's, also when Whity has the same ones: what a
 * person wrote says its own direction, a label of a choice says what may be
 * chosen, and a value beside its name or in a table (`dd`, `td`) is an answer
 * more often than not. Anywhere else an answer is shown takes `data-private`.
 */
const SOMEBODYS =
  '[dir="auto"], bdi, [data-private], dd, td:not([colspan]), label:has(input), label:has([role="radio"]), label:has([role="checkbox"]), label:has([role="switch"])';
const A_CHOICE = 'input[type="radio"], input[type="checkbox"], [role="radio"], [role="checkbox"], [role="switch"]';

/** This very element is such a place. What is inside it is somebody's too. */
export function isSomebodys(element: Element): boolean {
  if (element.matches(SOMEBODYS)) return true;
  if (!(element instanceof HTMLLabelElement)) return false;
  // A choice's own label may stand beside it, tied to it by `for`.
  const control = element.control ?? (element.htmlFor === '' ? null : document.getElementById(element.htmlFor));
  return control !== null && control.matches(A_CHOICE);
}

export function insideSomebodys(element: Element | null): boolean {
  for (let each = element; each !== null; each = each.parentElement) if (isSomebodys(each)) return true;
  return false;
}
