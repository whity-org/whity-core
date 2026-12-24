import { randomBytes } from 'node:crypto';
import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';
import { CliError } from './errors.js';
import { parseEnv } from './envfile.js';
import { readIfPresent } from './files.js';
import { m } from './messages.js';
import { IMAGES, REPO, compareVersions, normalizeVersion } from './release.js';

const TEMPLATES = fileURLToPath(new URL('../templates/', import.meta.url));
/** npm leaves dot files out of a package or renames them, so these two are stored without the dot. */
const DOTTED = /^(gitignore|github)(?=$|[\\/])/;

/** A template's text. A checkout on Windows may hold CRLF, which a shell script can't have. */
const template = (...path) => readFileSync(join(TEMPLATES, ...path), 'utf8').replaceAll('\r\n', '\n');

/** Every name a product's files use, all from the name people see. */
export function namesFor(name) {
  const words = name.split(/[^A-Za-z0-9]+/).filter(Boolean);
  const slug = words.join('-').toLowerCase();
  if (!/^[\x20-\x7e]*$/.test(name) || !/^[a-z][a-z0-9-]{1,29}$/.test(slug)) throw new CliError(m.badProductName(name), 2);
  return {
    name: words.join(' '),
    slug,
    table: slug.replaceAll('-', '_'),
    plugin: words.map((word) => word[0].toUpperCase() + word.slice(1)).join(''),
  };
}

/**
 * Every name the example's record goes by: "Course", or "Person/People" when
 * the plural isn't regular. They fill file names, classes, addresses and text,
 * never a variable, so a record called Class or Button is fine.
 */
export function recordNames(record) {
  const split = (text) => (text ?? '').trim().split(/[ _-]+/).filter(Boolean);
  const [one, many, ...rest] = record.split('/').map(split);
  const plural = many ?? [...one.slice(0, -1), pluralOf(one.at(-1) ?? '')];
  const pattern = /^[a-z][a-z0-9 ]{1,23}$/i;
  if (rest.length > 0 || !pattern.test(one.join(' ')) || !pattern.test(plural.join(' '))) {
    throw new CliError(m.badRecordName(record), 2);
  }
  const label = one.join(' ').toLowerCase();
  const labels = plural.join(' ').toLowerCase();
  return {
    recordLabel: label,
    recordsLabel: labels[0].toUpperCase() + labels.slice(1),
    Records: plural.map((word) => word[0].toUpperCase() + word.slice(1)).join(''),
    recordsSlug: labels.replaceAll(' ', '-'),
    recordsTable: labels.replaceAll(' ', '_'),
  };
}

function pluralOf(word) {
  if (/[^aeiou]y$/i.test(word)) return `${word.slice(0, -1)}ies`;
  return /(s|x|z|ch|sh)$/i.test(word) ? `${word}es` : `${word}s`;
}

/** The first plugin SDK with skins. A product made for an older release gets a theme instead. */
export const hasSkins = (sdk) => compareVersions(sdk, '1.238.0') >= 0;

/** A new product's files, as [path, text]. `{{#skins}}...{{/skins}}` stays where the release has skins, `{{^skins}}` where it doesn't. */
export function newProductFiles(values) {
  const skins = hasSkins(values.sdk);
  const fill = (text) => text
    .replace(/\{\{([#^])skins\}\}([\s\S]*?)\{\{\/skins\}\}/g, (whole, sign, part) => ((sign === '#') === skins ? part : ''))
    .replace(/\{\{(\w+)\}\}/g, (whole, key) => values[key] ?? whole);
  const root = join(TEMPLATES, 'product');
  return readdirSync(root, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => relative(root, join(entry.parentPath ?? entry.path, entry.name)))
    .filter((path) => !path.replaceAll('\\', '/').startsWith(skins ? 'plugin/themes/' : 'plugin/skin/'))
    .map((path) => [fill(path).replace(DOTTED, '.$1'), fill(template('product', path))]);
}

/** product.json, with what `whity dev` needs from it checked. */
export function readProduct(dir) {
  const path = join(dir, 'product.json');
  const text = readIfPresent(path);
  if (text === null) throw new CliError(m.noProduct(dir));
  let product;
  try {
    product = JSON.parse(text);
  } catch (error) {
    throw new CliError(m.badFile(path, error.message));
  }
  if (!/^[A-Za-z][A-Za-z0-9]*$/.test(product?.plugin ?? '')) throw new CliError(m.badFile(path, m.productNeedsPlugin()));
  const main = join(dir, 'plugin', `${product.plugin}Plugin.php`);
  if (readIfPresent(main) === null) throw new CliError(m.noPluginFile(main));
  return { ...product, whity: normalizeVersion(product.whity) };
}

/** What `whity check` writes into .whity/, as [name, text]. */
export function checkFiles(product) {
  return ['app.Dockerfile', 'app.Dockerfile.dockerignore', 'check.php']
    .map((name) => [name, template('check', name).replaceAll('{{plugin}}', product.plugin)]);
}

/** Names another Whity release, and its plugin SDK, wherever the product does. The rest of the files stays as it is. */
export function moveProduct(dir, whity, sdk) {
  const edit = (name, ...changes) => {
    const path = join(dir, name);
    const text = readIfPresent(path);
    if (text === null) return;
    writeFileSync(path, changes.reduce((all, [pattern, value]) => all.replace(pattern, `$1${value}$2`), text));
  };
  edit('product.json', [/("whity"\s*:\s*")[^"]*(")/, whity]);
  edit(
    'composer.json',
    [/("whity\/plugin-sdk"\s*:\s*")[^"]*(")/, sdk],
    [/("name"\s*:\s*"whity\/plugin-sdk"\s*,\s*"version"\s*:\s*")[^"]*(")/, sdk],
    [/(whity-core\/archive\/refs\/tags\/)[^"]*(\.zip")/, whity],
  );
}

/** The development stack's settings: kept once written, so its data stays readable. */
export function devEnv(dir, port) {
  const path = join(dir, '.whity', '.env');
  const kept = readIfPresent(path);
  if (kept !== null) return parseEnv(kept);
  const secret = () => randomBytes(32).toString('hex');
  const text = `# Written by "whity dev" for this computer only. The sign-ins are Whity's development ones.
PORT=${port}
POSTGRES_PASSWORD=${secret()}
JWT_SECRET=${secret()}
ENCRYPTION_KEY=${secret()}
WHITY_CLIENT_IP_SECRET=${secret()}
INITIAL_ADMIN_PASSWORD=admin123
INITIAL_USER_PASSWORD=user123
INITIAL_SUPERUSER_PASSWORD=superuser123
INITIAL_SYSTEM_ADMIN_PASSWORD=systemadmin123
`;
  mkdirSync(dirname(path), { recursive: true });
  writeFileSync(path, text, { mode: 0o600 });
  return parseEnv(text);
}

/**
 * Writes the stack into .whity/ and returns its compose file: the real app, its
 * workers and Postgres from the release's image, and the web app with its build
 * tools. `core` is a Whity checkout to use instead of the release.
 */
export function writeDevStack(dir, product, env, core) {
  const out = join(dir, '.whity');
  const target = `/app/plugins/${product.plugin}`;
  const slug = product.plugin.toLowerCase();
  const url = `http://localhost:${env.PORT}`;
  const sync = ['sh', '/product/.whity/sync.sh', target];
  const files = ['..:/product:ro'];
  const settings = {
    APP_ENV: 'development',
    APP_URL: url,
    CORS_ALLOWED_ORIGINS: url,
    WHITY_PRODUCT_FILE: '/product/product.json',
    WHITY_BREACHED_PASSWORDS: 'offline',
    RATE_LIMIT_IP_LIMIT: '2000',
    DB_HOST: 'postgres',
    DB_PORT: '5432',
    DB_NAME: 'whity',
    DB_USER: 'whity',
    DB_PASSWORD: env.POSTGRES_PASSWORD,
    STORAGE_ROOT: '/app/storage',
  };
  const app = {
    ...(core
      ? { image: `${slug}-dev-app`, build: { context: core, target: 'release' } }
      : { image: `${IMAGES[0]}:${product.whity}` }),
    init: true,
    env_file: '.env',
    environment: settings,
    entrypoint: [...sync, 'whity-entrypoint'],
    volumes: [...files, 'storage:/app/storage'],
    depends_on: { postgres: { condition: 'service_healthy' } },
  };
  // Asked often while starting, rarely after: a check of the web app is a page view.
  const check = (test, seconds) => ({ test, interval: '60s', timeout: '30s', retries: 3, start_period: `${seconds}s`, start_interval: '2s' });
  const loop = (command) => `(while :; do php bin/whity-cli ${command} --max-runtime=60; sleep 1; done) &`;

  const compose = {
    name: `${slug}-dev`,
    services: {
      postgres: {
        image: 'pgvector/pgvector:pg15',
        // Whity's first run is hundreds of small migrations; not waiting for the disk after each makes it several times
        // faster. A power cut can lose the data, and `--reset` makes it again.
        command: ['postgres', '-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off'],
        environment: { POSTGRES_USER: 'whity', POSTGRES_DB: 'whity', POSTGRES_PASSWORD: env.POSTGRES_PASSWORD },
        volumes: ['postgres:/var/lib/postgresql/data'],
        healthcheck: check(['CMD-SHELL', 'pg_isready -U whity -d whity'], 60),
      },
      app: {
        ...app,
        environment: {
          ...settings,
          CADDY_GLOBAL_OPTIONS: 'auto_https off',
          SERVER_NAME: ':80',
          SERVER_ROOT: 'public/',
          // FrankenPHP keeps PHP loaded, and loads it again when a plugin file changes.
          FRANKENPHP_CONFIG: `worker {\n file /app/public/index.php\n num 4\n watch ${target}/**/*.{php,json}\n}\nmax_wait_time 30s`,
        },
        command: ['--config', '/etc/frankenphp/Caddyfile', '--adapter', 'caddyfile'],
        healthcheck: check(['CMD', 'php', '-r', "exit(@file_get_contents('http://127.0.0.1/api/health') === false ? 1 : 0);"], 120),
      },
      // Background jobs. Each starts again every minute, so it runs the plugin as it is now.
      worker: {
        ...app,
        build: undefined, // the app's
        command: ['sh', '-c', `${['queue:work', 'events:relay', 'schedule:run'].map(loop).join(' ')} wait`],
        healthcheck: { disable: true },
      },
      web: {
        image: `${core ? `${slug}-dev` : 'whity'}-web-dev:${product.whity}`,
        build: {
          context: core ?? `${REPO}.git#${product.whity}`,
          ...(core ? { dockerfile: join(out, 'web.Dockerfile') } : { dockerfile_inline: template('dev', 'web.Dockerfile') }),
        },
        init: true,
        environment: { WHITY_BACKEND_URL: 'http://app', WHITY_CLIENT_IP_SECRET: env.WHITY_CLIENT_IP_SECRET },
        command: [...sync, 'sh', '-c', 'node web/scripts/plugin-web-extensions.mjs --install && exec npm run dev --workspace web'],
        // What it compiled is kept, so the next start is quick.
        volumes: [...files, 'web-cache:/app/web/.next'],
        ports: [`127.0.0.1:${env.PORT}:3000`],
        depends_on: ['app'],
        healthcheck: check(['CMD', 'node', '-e', "fetch('http://127.0.0.1:3000/login').then((r)=>process.exit(r.ok?0:1),()=>process.exit(1))"], 300),
      },
    },
    volumes: { postgres: {}, storage: {}, 'web-cache': {} },
  };

  mkdirSync(out, { recursive: true });
  const path = join(out, 'docker-compose.json');
  // Compose reads `$` as a variable; nothing here is one.
  writeFileSync(path, `${JSON.stringify(compose, null, 2).replaceAll('$', '$$$$')}\n`);
  for (const name of ['sync.sh', 'web.Dockerfile', 'web.Dockerfile.dockerignore']) {
    writeFileSync(join(out, name), template('dev', name));
  }
  return { path, url };
}
