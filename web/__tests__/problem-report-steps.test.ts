/** WHIT-2180: the last steps hold a route, a key, a status and a reference, and nothing else. */
import fs from 'node:fs';
import path from 'node:path';
import { setOwnWords } from '@/lib/problem-reports/own-words';
import { browserOf, deviceOf, reportBody, type ReportFacts } from '@/lib/problem-reports/report';
import { routePattern } from '@/lib/problem-reports/routes';
import { forgetSteps, lastSteps, MAX_STEPS, noteFailed, noteOpened, notePresses, stepsBelongTo } from '@/lib/problem-reports/steps';
import { publicPageOf } from '@/lib/problem-reports/where';

const settle = () => new Promise((resolve) => setTimeout(resolve, 5));
let stop: () => void;
beforeEach(() => {
  forgetSteps();
  setOwnWords({ common: { 'a.save': 'Save changes', 'a.hello': 'Hello {name}' } }, 'Whity');
  stop = notePresses();
});
afterEach(() => stop());

const press = async (html: string) => {
  document.body.innerHTML = html;
  document.querySelector<HTMLElement>('[data-press]')!.click();
  await settle();
};

it('keeps the route of a page, never its address', async () => {
  await noteOpened('/f/SeCrEt-token-123');
  await noteOpened('/problem-reports/1042');
  await noteOpened('/@example-bakery/bills');
  await noteOpened('/no/such/page/SECRET');
  expect(lastSteps().map((step) => step.label)).toEqual(['/f/[slug]', '/problem-reports/[number]', '/w/[handle]/bills']);
  expect(JSON.stringify(lastSteps())).not.toMatch(/SeCrEt|1042|bakery/i);
});

it('names a button only when its words are Whity’s own', async () => {
  await press('<button data-press>Save  changes <span>3</span></button>');
  await press('<button data-press>Karim Nasser</button>');
  await press('<a data-press href="/x?code=SECRET">Hello SECRET</a>');
  await press('<button data-press data-report-problem>Save changes</button>');
  await press('<input data-press value="SECRET">');
  expect(lastSteps().map(({ kind, label, count }) => [kind, label, count])).toEqual([
    ['pressed', 'common:a.save', 1],
    ['pressed', null, 2],
  ]);
  expect(JSON.stringify(lastSteps())).not.toMatch(/SECRET|Karim/);
});

it.each([
  ['a choice drawn as a button', '<div role="radiogroup"><button role="radio" data-press>Married</button></div>'],
  ['the words inside one', '<button role="checkbox" aria-checked="false"><span data-press>Married</span></button>'],
  ['a switch', '<button role="switch" data-press>Married</button>'],
  ['a choice in a list', '<div role="listbox"><button role="option" data-press>Married</button></div>'],
  ['a choice in a menu', '<div role="menuitemradio" data-press>Married</div><div role="menuitemcheckbox">Married</div>'],
  ['the button that shows what was chosen', '<button role="combobox" data-press>Married</button>'],
  ['a quick answer', '<button aria-pressed="false" data-press>Married</button>'],
  ['the label of a choice', '<label for="m" data-press>Married</label><button id="m" role="radio">x</button>'],
  ['a label around a choice', '<label><input type="radio"><span data-press>Married</span></label>'],
])('keeps nothing at all of %s', async (_what, html) => {
  setOwnWords({ common: { 'a.married': 'Married' } }, 'Whity');
  await press(html);
  expect(lastSteps()).toEqual([]);
});

it.each(['<div dir="auto">', '<bdi>', '<div data-private="">', '<dd>'])('never names a button inside %s', async (open) => {
  await press(`${open}<button data-press>Save changes</button>`);
  expect(lastSteps().map(({ kind, label }) => [kind, label])).toEqual([['pressed', null]]);
});

it('keeps the newest thirty, and counts what is done again and again', async () => {
  for (let i = 0; i < 40; i++) noteFailed('POST', 400 + i);
  expect(lastSteps()).toHaveLength(MAX_STEPS);
  expect(lastSteps()[0]!.status).toBe(410);
  forgetSteps();
  for (let i = 0; i < 3; i++) {
    await press('<button data-press>Save changes</button>');
    noteFailed('POST', 422);
  }
  expect(lastSteps().map(({ kind, count }) => [kind, count])).toEqual([['pressed', 3], ['failed', 3]]);
});

it('forgets them when somebody else signs in, signs out or changes workspace', () => {
  stepsBelongTo('7@1');
  noteFailed('POST', 422);
  stepsBelongTo('7@1');
  expect(lastSteps()).toHaveLength(1);
  stepsBelongTo('7@2');
  expect(lastSteps()).toHaveLength(0);
  noteFailed('POST', 422);
  stepsBelongTo('nobody');
  expect(lastSteps()).toHaveLength(0);
});

const php = fs.readFileSync(path.resolve(__dirname, '../../src/Core/ProblemReports/ReportFacts.php'), 'utf8');

it('has no route the server would refuse', () => {
  const rule = /preg_match\('#(\^\(\?:\/.+?)#D', \$page\)/.exec(php)![1]!;
  const routes = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../routes.json'), 'utf8')).routes as { path: string; kind: string }[];
  const pages = routes.filter((route) => route.kind === 'page').map((route) => routePattern(route.path.replace(/:[A-Za-z]+[*?]*/g, 'zz9')));
  const refused = pages.filter((page) => page === null || (page !== '/' && !new RegExp(rule).test(page)));
  expect(refused).toEqual([]);
});

it('reads the browser and the device as the server does', () => {
  const browsers = [...php.matchAll(/'(Edge|Opera|Firefox|Chrome|Safari)' => '#(.+?)#'/g)].map(([, name, rule]) => [name!, new RegExp(rule!)] as const);
  const devices = [.../foreach \(\[('iPhone'.+?)\] as \$sign/.exec(php)![1]!.matchAll(/'(\w+)' => '(\w+)'/g)].map(([, sign, name]) => [sign!, name!] as const);
  expect(browsers).toHaveLength(5);
  for (const agent of [
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36 Edg/143.0.0.0',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1',
    'Mozilla/5.0 (Android 16; Mobile; rv:146.0) Gecko/146.0 Firefox/146.0',
    'curl/8',
  ]) {
    const found = browsers.map(([name, rule]) => [name, rule.exec(agent)?.[1]] as const).find(([, version]) => version !== undefined);
    expect(browserOf(agent)).toBe(found === undefined ? null : `${found[0]} ${found[1]}`);
    expect(deviceOf(agent)).toBe(devices.find(([sign]) => agent.includes(sign))?.[1] ?? null);
  }
});

it('knows the public pages by the names the server uses', () => {
  const index = fs.readFileSync(path.resolve(__dirname, '../../public/index.php'), 'utf8');
  const pages = {
    form: '/f/k-1', verify: '/verify/k-1', 'manage-booking': '/booking/k-1', 'waitlist-offer': '/booking/offer/k-1', quote: '/quote/k-1', proposal: '/proposal/k-1',
    'proposal-scope': '/proposal-scope/k-1', 'proposal-questions': '/proposal-questions/k-1', booking: '/book/k-1', menu: '/menu/k-1', chat: '/chat/k-1', join: '/join/k-1', 'customer-area': '/@k-1/bills',
  };
  for (const [page, address] of Object.entries(pages)) {
    expect(publicPageOf(address)).toEqual({ page, key: 'k-1' });
    expect(index).toContain(`'${page}' =>`);
  }
  for (const address of ['/login', '/join/confirm', '/@k-1/sell', '/sell/k-1', '/dashboard', '/f/a b']) expect(publicPageOf(address)).toBeNull();
});

it('sends the object that is shown, and a picture without its name', async () => {
  const facts: ReportFacts = { page: '/f/[slug]', doing: null, steps: [], language: 'en', browser: 'Chrome 143', device: 'Windows', screen: { width: 1, height: 2 }, version: '0.2.43' };
  const body = reportBody(facts, { words: 'It broke', email: '' }, new File(['x'], 'Karim Nasser passport.png', { type: 'image/png' }));
  expect(JSON.parse(body.get('report') as string)).toEqual({ ...facts, words: 'It broke', email: '' });
  expect((body.get('picture') as File).name).toBe('picture.png');
  expect([...body.keys()]).toEqual(['report', 'picture']);
});
