import { cpSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { basename, join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { CliError } from '../errors.js';
import { m } from '../messages.js';
import { checkFiles, moveProduct, readProduct } from '../product.js';
import { IMAGES, REPO, normalizeVersion, sdkOf } from '../release.js';
import { checkDocker, stack } from '../stack.js';

/**
 * `whity check`: builds the product's two images on a Whity release, the way
 * they ship, and loads the plugin in the app image. What passes here is what
 * runs; .github/workflows/product-images.yml only adds the push.
 */
export async function check({ dir, whity, core, save, verbose }, deps) {
  if (save && (!whity || core)) throw new CliError(m.saveNeedsVersion(), 2);
  const product = readProduct(dir);
  const version = whity ? normalizeVersion(whity) : product.whity;
  await checkDocker(deps);
  const { docker } = stack(dir, '', deps);
  const slug = product.plugin.toLowerCase();
  const app = `${slug}-app`;
  const web = `${slug}-web`;

  const step = async (label, run, args, options = {}) => {
    const started = deps.now();
    deps.status?.(m.doing(label));
    const result = await run(args, options);
    if (result.code !== 0) throw new CliError(m.checkStepFailed(label, tail(result)));
    deps.log(m.done(label, m.seconds(Math.round((deps.now() - started) / 1000))));
    return result;
  };
  const build = (label, args) => step(label, docker, ['build', '--progress', 'plain', ...args], { stream: verbose });

  const out = join(dir, '.whity');
  mkdirSync(out, { recursive: true });
  for (const [name, text] of checkFiles(product)) writeFileSync(join(out, name), text);

  // Whity's own source, for the web app's build. Of a checkout, what is committed.
  const source = join(out, core ? 'whity-checkout' : `whity-${version}`);
  const known = core ? { code: 1 } : await deps.git(['rev-parse', 'HEAD'], { cwd: out, env: { ...deps.processEnv, GIT_DIR: join(source, '.git') } });
  if (known.code !== 0) {
    rmSync(source, { recursive: true, force: true });
    await step(m.checkSource(core ? basename(resolve(core)) : version), deps.git, [
      '-c', 'core.autocrlf=false', '-c', 'core.longpaths=true', '-c', 'advice.detachedHead=false', 'clone', '--quiet', '--depth', '1',
      ...(core ? [pathToFileURL(resolve(core)).href] : ['--branch', version, `${REPO}.git`]), source,
    ], { env: deps.processEnv });
  }
  const head = await deps.git(['rev-parse', 'HEAD'], { cwd: source, env: deps.processEnv });

  let base = `${IMAGES[0]}:${version}`;
  if (core) {
    base = `${slug}-whity`;
    await build(m.checkBase(), ['--target', 'release', '--tag', base, source]);
  }
  await build(m.checkApp(), ['--file', join(out, 'app.Dockerfile'), '--build-arg', `WHITY=${base}`, '--tag', app, dir]);

  const loaded = await docker(['run', '--rm', '--network', 'none', '--entrypoint', 'php',
    '--volume', `${join(out, 'check.php')}:/tmp/check.php:ro`, app, '/tmp/check.php', product.plugin]);
  const report = /^WHITY-CHECK (.*)$/m.exec(loaded.stdout)?.[1];
  if (!report) throw new CliError(m.checkStepFailed(m.checkLoads(), tail(loaded)));
  const { problems, notes } = JSON.parse(report);
  for (const note of notes) deps.log(m.checkNote(note));
  if (problems.length > 0) throw new CliError(m.checkProblems(core ? basename(resolve(core)) : version, problems));
  deps.log(m.done(m.checkLoads()));

  const screens = join(source, 'plugins', product.plugin);
  rmSync(screens, { recursive: true, force: true });
  cpSync(join(dir, 'plugin'), screens, { recursive: true, filter: (path) => basename(path) !== 'node_modules' });
  await build(m.checkWeb(), ['--file', join(source, 'web', 'Dockerfile'), '--build-arg', `WHITY_BUILD_COMMIT=${head.stdout.trim()}`,
    // For screens whose libraries come from a private registry. Docker reads the variable itself.
    ...(deps.processEnv.PLUGIN_NPM_TOKEN ? ['--secret', 'id=plugin_npm_token,env=PLUGIN_NPM_TOKEN'] : []),
    '--tag', web, source]);

  if (save) {
    moveProduct(dir, version, await sdkOf(version, deps));
    deps.log(m.done(m.checkSaved(version)));
  }
  deps.log(m.checkReady(core ? basename(resolve(core)) : version, app, web));
}

/** The end of a command's output, where the reason is. */
const tail = ({ stdout, stderr }) => `${stdout}\n${stderr}`.trim().split('\n').slice(-40).join('\n');
