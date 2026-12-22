import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { parseArgs } from 'node:util';
import { realDeps } from './deps.js';
import { parseEnv } from './envfile.js';
import { readIfPresent } from './files.js';
import { CliError } from './errors.js';
import { m } from './messages.js';
import { create } from './commands/new.js';
import { check } from './commands/check.js';
import { dev } from './commands/dev.js';
import { skin } from './commands/skin.js';
import { install } from './commands/install.js';
import { update } from './commands/update.js';

const PLANNED = new Set(['login', 'logout', 'documents', 'agents', 'approvals', 'mcp', 'plugin']);

const OPTIONS = {
  dir: { type: 'string' },
  url: { type: 'string' },
  domain: { type: 'string' },
  email: { type: 'string' },
  port: { type: 'string' },
  verbose: { type: 'boolean', default: false },
  'web-port': { type: 'string' },
  'api-port': { type: 'string' },
  bind: { type: 'string' },
  'admin-email': { type: 'string' },
  core: { type: 'string' },
  whity: { type: 'string' },
  record: { type: 'string' },
  colour: { type: 'string' },
  logo: { type: 'string' },
  feel: { type: 'string' },
  save: { type: 'boolean', default: false },
  stop: { type: 'boolean', default: false },
  reset: { type: 'boolean', default: false },
  logs: { type: 'boolean', default: false },
  force: { type: 'boolean', default: false },
  help: { type: 'boolean', short: 'h', default: false },
  version: { type: 'boolean', short: 'v', default: false },
};

function toolVersion() {
  const pkg = new URL('../package.json', import.meta.url);
  return JSON.parse(readFileSync(pkg, 'utf8')).version;
}

export async function main(argv, deps = realDeps()) {
  try {
    return await run(argv, deps);
  } catch (error) {
    if (error instanceof CliError) {
      deps.log('');
      deps.log(m.error(error.message));
      return error.exitCode;
    }
    throw error;
  }
}

async function run(argv, deps) {
  let parsed;
  try {
    parsed = parseArgs({ args: argv, options: OPTIONS, allowPositionals: true });
  } catch (error) {
    throw new CliError(m.badArguments(error.message), 2);
  }
  const { values, positionals } = parsed;
  const [command, version, ...extra] = positionals;

  if (values.version) {
    deps.log(toolVersion());
    return 0;
  }
  if (values.help || !command) {
    deps.log(m.help());
    return 0;
  }
  if (PLANNED.has(command)) {
    throw new CliError(m.planned(command), 2);
  }
  if (command === 'new') {
    if (!version) throw new CliError(m.nameNeeded(), 2);
    await create({ name: [version, ...extra].join(' '), dir: values.dir, version: values.whity, record: values.record, core: values.core }, deps);
    return 0;
  }
  if (command === 'dev') {
    if (version) throw new CliError(m.unexpectedArgument(version), 2);
    await dev({ ...values, dir: resolve(values.dir ?? '.') }, deps);
    return 0;
  }
  if (command === 'check') {
    if (version) throw new CliError(m.unexpectedArgument(version), 2);
    await check({ ...values, dir: resolve(values.dir ?? '.') }, deps);
    return 0;
  }
  if (command === 'skin') {
    if (!['make', 'check', 'preview', 'build', 'words'].includes(version)) throw new CliError(m.skinActions(), 2);
    await skin({ ...values, action: version, args: extra, dir: resolve(values.dir ?? '.') }, deps);
    return 0;
  }
  if (command !== 'install' && command !== 'update') {
    throw new CliError(m.unknownCommand(command), 2);
  }
  if (extra.length > 0) {
    throw new CliError(m.unexpectedArgument(extra[0]), 2);
  }

  const dir = resolve(values.dir ?? defaultDir(command));
  if (command === 'install') {
    await install({
      dir,
      version,
      url: values.url,
      webPort: values['web-port'],
      apiPort: values['api-port'],
      bind: values.bind,
      adminEmail: values.email ?? values['admin-email'],
      domain: values.domain,
      port: values.port,
      verbose: values.verbose,
    }, deps);
  } else {
    await update({ dir, version, force: values.force }, deps);
  }
  return 0;
}

/**
 * ./whity, where install puts it; for update, also the folder you're in when it
 * is an install, so `whity update` works from where you installed and from inside.
 */
function defaultDir(command) {
  if (command !== 'update' || readIfPresent('whity/.env') !== null) return 'whity';
  const here = readIfPresent('.env');
  return here !== null && parseEnv(here).WHITY_VERSION ? '.' : 'whity';
}
