/** WHIT-2180: what a picture of a page may hold. Covered is the rule, readable is the exception. */
import { planPicture, type PicturePlan } from '@/lib/problem-reports/picture-plan';
import { ownKey, setOwnWords } from '@/lib/problem-reports/own-words';
import { ownPictureProblem } from '@/lib/problem-reports/picture';

const WORDS = {
  common: { 'a.save': 'Save changes', 'a.name': 'Your name', 'a.hello': 'Hello {name}', 'a.about': 'About {product}', 'a.yes': 'Yes', 'a.code': 'JOD', 'a.or': 'or', 'a.approved': 'Approved' },
  'acme:catalog': { 'a.private': 'Acme words' },
};

beforeAll(() => {
  const box = { left: 10, top: 10, width: 100, height: 20, right: 110, bottom: 30, x: 10, y: 10 } as DOMRect;
  Element.prototype.getBoundingClientRect = () => box;
  Range.prototype.getClientRects = () => [box] as unknown as DOMRectList;
});
beforeEach(() => setOwnWords(WORDS, 'Whity'));

const plan = (html: string, may: Partial<Parameters<typeof planPicture>[0]> = {}): PicturePlan => {
  document.body.innerHTML = html;
  return planPicture({ names: [], logos: [], ...may });
};
const readable = (made: PicturePlan) => made.items.flatMap((item) => (item.kind === 'words' ? [item.text] : [])).join(' ');
const covers = (made: PicturePlan) => made.items.filter((item) => item.kind === 'cover').length;

it('keeps Whity’s own words, and only those', () => {
  expect(readable(plan('<h1>Save  changes</h1><p>About Whity</p><p>JOD</p>'))).toBe('Save changes About Whity JOD');
});

it.each([
  ['a name', '<p>Karim Nasser</p>'],
  ['a text with a value filled in', '<p>Hello SECRET</p>'],
  ['own words with something after them', '<p>Save changes SECRET</p>'],
  ['own words and a value in two parts', '<p id="two">Your name</p>'],
  ['a number', '<p>4,120.500</p>'],
  ['initials', '<p>or</p>'],
  ['a yes or no', '<dd>Yes</dd>'],
  ['a plugin’s words', '<p>Acme words</p>'],
  ['typed text', '<input value="SECRET">'],
  ['a long typed text', '<textarea>SECRET</textarea>'],
  ['a placeholder', '<input placeholder="Your name">'],
  ['a choice', '<select><option>Approved</option></select>'],
  ['a chosen answer', '<label><input type="radio" checked>Approved</label>'],
  ['a chosen answer beside its box', '<label for="c">Approved</label><div id="c" role="checkbox"></div>'],
  ['a document being written', '<div contenteditable="true"><p>Save changes</p></div>'],
  ['a document being read', '<div class="ProseMirror" contenteditable="false"><p>Save changes</p></div>'],
  ['somebody’s words that are also Whity’s', '<p dir="auto">Approved</p>'],
  ['an answer beside its question', '<dl><dd>Approved</dd></dl>'],
  ['a value in a table', '<table><tbody><tr><td><a href="/1">Approved</a></td></tr></tbody></table>'],
  ['a place marked as somebody’s', '<div data-private=""><button>Approved</button></div>'],
  ['a picture', '<img src="/SECRET.png" alt="Save changes" title="SECRET">'],
  ['a canvas', '<canvas>SECRET</canvas>'],
  ['a video', '<video src="/SECRET.mp4"></video>'],
  ['a frame', '<iframe src="/SECRET" title="SECRET"></iframe>'],
  ['a drawing with words', '<svg><text>Save changes</text></svg>'],
  ['a small drawing that is not an icon', '<svg width="16" height="16"><path d="M1 1"/></svg>'],
  ['a file name', '<a href="/SECRET" title="SECRET">SECRET.pdf</a>'],
  ['a part of the page made elsewhere', '<acme-card>Save changes</acme-card>'],
])('covers %s', (_what, html) => {
  document.body.innerHTML = '';
  const made = plan(html);
  const two = document.getElementById('two');
  if (two !== null) {
    two.append(' SECRET');
    Object.assign(made, planPicture({ names: [], logos: [] }));
  }
  expect(readable(made)).toBe('');
  expect(covers(made)).toBeGreaterThan(0);
  // Not one character of it is anywhere in what will be drawn.
  expect(JSON.stringify(made)).not.toMatch(/SECRET|Karim|4,120|Approved|Yes|Acme/);
});

it('lets titles, names for screen readers and addresses have no place at all', () => {
  const made = plan('<button title="SECRET" aria-label="SECRET" data-id="SECRET" formaction="/SECRET">Save changes</button>');
  expect(readable(made)).toBe('Save changes');
  expect(JSON.stringify(made)).not.toContain('SECRET');
});

it('lets the workspace’s own name and logo stay, and nobody else’s', () => {
  const own = { names: ['Example Bakery'], logos: ['/api/v1/branding/asset/1/logo.png'] };
  expect(readable(plan('<p>Example Bakery</p><p>Example Dairy</p>', own))).toBe('Example Bakery');
  const made = plan('<img src="/api/v1/branding/asset/1/logo.png"><img src="/api/v1/branding/asset/2/logo.png">', own);
  expect(made.items.map((item) => item.kind)).toEqual(['logo', 'cover']);
  const away = 'https://elsewhere.example/logo.png';
  expect(plan(`<img src="${away}">`, { logos: [away] }).items.map((item) => item.kind)).toEqual(['cover']);
});

it('leaves the report itself out', () => {
  expect(plan('<div role="dialog" data-report-dialog=""><p>Save changes</p></div>').items).toEqual([]);
});

it('covers everything while the texts are not there yet', () => {
  setOwnWords({}, 'Whity');
  expect(ownKey('Save changes')).toBeNull();
  expect(readable(plan('<p>Save changes</p>'))).toBe('');
});

it('takes a person’s own PNG or JPG, up to the limit', () => {
  const file = (type: string, size = 10) => Object.defineProperty(new File(['x'], 'a', { type }), 'size', { value: size });
  expect(ownPictureProblem(file('image/png'))).toBeNull();
  expect(ownPictureProblem(file('image/heic'))).toBe('type');
  expect(ownPictureProblem(file('image/jpeg', 5 * 1024 * 1024 + 1))).toBe('size');
});
