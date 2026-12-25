// Uses what the new version added, for scripts/ci-upgrade-rehearsal.sh, so its
// migrations are rolled back over real use and not over empty tables: an
// application is passed on, changed and taken back, and another one gets an
// opinion in two parts. Invented people, from `seed --with-review-demo`.
//
//   node ci-upgrade-rehearsal-use.mjs <route to take back> <route to ask about> <reviewer's profile id>
import { createRequire } from 'node:module';
import { join } from 'node:path';

const [passed, asked, reviewer] = process.argv.slice(2).map(Number);
const { PASSWORD, PLAYWRIGHT } = process.env;
const { request } = createRequire(join(PLAYWRIGHT, 'package.json'))('playwright');

async function signIn(email) {
  const api = await request.newContext({ baseURL: 'http://localhost:3100', extraHTTPHeaders: { 'X-Requested-With': 'XMLHttpRequest' } });
  const send = async (method, path, data) => {
    const answer = await api[method](`/api/v1${path}`, { data });
    if (!answer.ok()) throw new Error(`${email}: ${method} ${path} answered ${answer.status()}: ${(await answer.text()).slice(0, 300)}`);
    return answer.json().catch(() => ({}));
  };
  await send('post', '/login', { email, password: PASSWORD });
  return send;
}

const coordinator = await signIn('coordinator@review.example.com');
const head = await signIn('head@review.example.com');

const act = (body) => coordinator('post', `/routes/${passed}/actions`, body);
await act({ action: 'forwarded', note: 'The dates are still open.' });
await act({ action: 'changed', note: 'The dates are agreed.' });
await act({ action: 'taken_back' });

await coordinator('post', `/routes/${asked}/opinions`, { reviewers: [reviewer], days: 7, message: 'Please read the part about risks.' });
const { data } = await coordinator('get', `/routes/${asked}/opinions`);
await head('post', `/route-opinions/${data.opinions[0].id}/answer`, {
  overall: 'changes',
  parts: [{ part: 'project', text: 'Say when it ends.' }, { part: 'people', text: 'Say how they are invited.' }],
});
console.log('Passed on, changed and taken back; and an opinion in two parts.');
