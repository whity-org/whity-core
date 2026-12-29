import { join, resolve } from 'node:path';
import { CliError } from '../errors.js';
import { readIfPresent } from '../files.js';
import { m } from '../messages.js';
import { devEnv, readProduct, writeDevStack } from '../product.js';
import { skinProblems } from './skin.js';
import { checkDocker, outputOf, stack } from '../stack.js';

const FIRST_PORT = 3200;
const ADMIN = 'admin@example.com';
/** A page compiles the first time it is opened, which can take minutes on a busy computer. */
const CALL_TIMEOUT_MS = 280_000;

/** `whity dev`: the product on a real Whity on this computer, reloading as files are saved. */
export async function dev({ dir, core, port, stop, reset, logs, verbose }, deps) {
  await checkDocker(deps);
  const product = readProduct(dir);
  const known = readIfPresent(join(dir, '.whity', '.env')) !== null;
  const env = devEnv(dir, known ? null : port ?? await freePort(deps));
  const { path, url } = writeDevStack(dir, product, env, core ? resolve(core) : null);
  const { docker } = stack(dir, '', deps);
  const compose = (args, options) => docker(['compose', '-f', path, ...args], options);
  const timed = async (label, work) => {
    const started = deps.now();
    deps.status?.(m.doing(label));
    await work();
    deps.log(m.done(label, m.seconds(Math.round((deps.now() - started) / 1000))));
  };
  const step = (label, args, { reason } = {}) => timed(label, async () => {
    const result = await compose(args, { stream: verbose });
    if (result.code !== 0) throw new CliError(m.devStepFailed(label, [await reason?.(), outputOf(result)].filter(Boolean).join('\n')));
    // From sync.sh: a file it wouldn't load, which leaves the plugin missing.
    const refused = /^\[whity dev\] (.*)/m.exec(result.stderr);
    if (refused) throw new CliError(m.verbatim(refused[1]));
  });

  if (logs) {
    await compose(['logs', '--follow', '--no-color', '--tail', '200', 'app', 'worker', 'web'], {
      onLine: (line) => {
        const text = readable(line);
        if (text !== null) deps.log(m.verbatim(text));
      },
    });
    return;
  }
  if (stop) {
    await step(m.devStopping(), ['stop']);
    return;
  }
  const brand = await skinProblems(join(dir, 'plugin', 'skin'));
  if (brand) deps.log(m.skinDevNote(brand));
  if (reset) await step(m.devResetting(), ['down', '--volumes']);

  await step(m.devGetting(product.whity, Boolean(core)), ['build']);
  await step(m.labelStartDatabase(), ['up', '-d', '--wait', 'postgres']);
  const cli = (args) => ['run', '--rm', '-T', 'app', 'php', 'bin/whity-cli', ...args];
  await step(m.labelMigrations(), cli(['migrate', 'run']));
  await step(m.labelSeed(), cli(['seed']));
  await step(m.labelStartWhity(), ['up', '-d', '--wait', '--wait-timeout', '420', 'app', 'web'], {
    // Compose only says that a container isn't healthy. Why is in the log.
    reason: async () => firstError((await compose(['logs', '--no-color', '--tail', '2000', 'app', 'web'])).stdout),
  });
  // On its own: Compose won't wait for a service that has no health check.
  await step(m.devStartingWorkers(), ['up', '-d', 'worker']);
  const call = await signIn(url, env, deps);
  await addSampleData(dir, call, deps);
  // The web app compiles a page when it is first opened. Doing that here keeps
  // the wait out of the browser, where it looks like a hang.
  await timed(m.devFirstPage(), () => call('GET', product.home ?? '/dashboard'));

  deps.log('');
  deps.log(m.devReady(product.name ?? product.plugin, url, ADMIN, env.INITIAL_ADMIN_PASSWORD));
}

/** A log line without the app's JSON around it, or null for the ones that say nothing: each request's start and end. */
export function readable(line) {
  const [, service, text] = /^(\S+)\s+\| (.*)$/.exec(line) ?? [null, '', line];
  let message = text;
  try {
    message = JSON.parse(text).msg ?? text;
  } catch {
    // A plain line.
  }
  return /^\[FrankenPHP Worker\] Request (start|end)/.test(message) ? null : `${service.replace(/-\d+$/, '')}  ${message}`.trim();
}

/** The first error in a log, with the file it is about when the line before names one; null when there is none. */
export function firstError(log) {
  const lines = log.replace(/\x1b\[[0-9;]*m/g, '').split(/\r?\n/).map(readable).filter((line) => line !== null);
  const at = lines.findIndex((line) => /Module not found|Parsing \w+ source code failed|Syntax ?Error|TypeError|ReferenceError|PHP (Parse|Fatal) error|npm error/i.test(line));
  if (at === -1) return null;
  return [/\.\/\S+\.\w+/.test(lines[at - 1] ?? '') ? lines[at - 1] : null, lines[at]].filter(Boolean).join('\n');
}

async function freePort(deps) {
  let port = FIRST_PORT;
  while (!await deps.portIsFree(port, '127.0.0.1')) port += 1;
  return port;
}

/** Signs in as the administrator, and returns how to call the product with that session. */
async function signIn(url, env, deps) {
  let cookie = '';
  const call = async (method, path, body) => {
    let response;
    try {
      response = await deps.fetch(url + path, {
        method,
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', Cookie: cookie },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
        signal: AbortSignal.timeout(CALL_TIMEOUT_MS),
      });
    } catch (error) {
      throw new CliError(m.noAnswer(url + path, error.message));
    }
    if (!response.ok) throw new CliError(m.devRefused(`${method} ${path}`, response.status, (await response.text()).slice(0, 300)));
    return response;
  };
  const response = await call('POST', '/api/v1/login', { email: ADMIN, password: env.INITIAL_ADMIN_PASSWORD });
  cookie = response.headers.getSetCookie().map((line) => line.split(';')[0]).join('; ');
  return call;
}

/**
 * Sends sample-data.json through the product's own API, so the rows pass the
 * same checks a person's would. A list that already has rows is left alone.
 */
async function addSampleData(dir, call, deps) {
  const path = join(dir, 'sample-data.json');
  const text = readIfPresent(path);
  if (text === null) return;
  let lists;
  try {
    lists = Object.entries(JSON.parse(text));
  } catch (error) {
    throw new CliError(m.badFile(path, error.message));
  }
  let added = 0;
  for (const [to, rows] of lists) {
    const list = await (await call('GET', to)).json();
    if ((list.data ?? []).length > 0) continue;
    for (const row of rows) {
      await call('POST', to, row);
      added += 1;
    }
  }
  if (added > 0) deps.log(m.done(m.sampleAdded(added)));
}
