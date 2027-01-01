#!/usr/bin/env node
'use strict';

/**
 * An app and its print service are not updated in the same minute, and one
 * service shared by several apps may wait weeks (WHIT-1720, WHIT-2324). So CI
 * prints every reference document with the two at different ages:
 *
 *   this app, with an older print service   (pinned in test/older-print-service.json)
 *   the older app, with this print service  (the same commit's own code)
 *
 * and holds each PDF, line by line and shape by shape, to what THAT app's own
 * test/layout-expectations.json promises.
 *
 *   node check-across-contracts.js payloads <app's root> \
 *     | RENDER_SHARED_SECRET=... php print-as-app.php <app's root> <service's address> \
 *     | node check-across-contracts.js compare <app's root>
 *
 * Only a payload that needs more than the service serves (RenderContract::
 * neededBy) may be refused, and it must be: an older service ignores a word it
 * doesn't know and prints something else. Or the app may send it the same
 * document in older words (RenderContract::forOlder), which then prints as the
 * payload `<name>-older` does.
 *
 * WHEN IT FAILS after raising the contract, CURRENT went up and ORDINARY went
 * with it, or neededBy() doesn't name the new thing. If every document really
 * must print differently, older services can't serve this app: say so in the
 * pull request, and set stopsOlderPrinting to the new ORDINARY. Move the pin to
 * a published image of the new contract after the merge, and clear it.
 */

const fs = require('node:fs');
const path = require('node:path');

/** What is wrong with what one app got from one service; empty when nothing is. */
function judge(sides, prints, expected, compare) {
  if (!sides.ready) return [`the app refuses this print service for EVERY document: ${sides.why}`];
  const problems = [];
  for (const name of Object.keys(expected)) {
    const print = prints.find((p) => p.name === name);
    if (!print) problems.push(`${name}: was never printed`);
    else if (print.failed) problems.push(`${name}: ${print.failed}`);
    else if (print.simplified) {
      const older = expected[`${name}-older`];
      if (print.needs <= sides.service) problems.push(`${name}: was printed the older way, though ${sides.service} is enough`);
      else if (!older) problems.push(`${name}: was printed the older way, and has no "${name}-older" to compare with`);
      else problems.push(...compare(older, print.layout).slice(0, 5).map((line) => `${name}, the older way: ${line}`));
    } else if (print.needs > sides.service) {
      if (!print.refused) problems.push(`${name}: needs contract ${print.needs} and was taken from a service on ${sides.service}`);
      else if (!print.reason || print.reason === 'print_rejected') problems.push(`${name}: was refused without a reason a screen can explain`);
    } else if (print.refused) problems.push(`${name}: refused, though ${sides.service} is enough: ${print.refused}`);
    else problems.push(...compare(expected[name], print.layout).slice(0, 5).map((line) => `${name}: ${line}`));
  }
  for (const { name } of prints) if (!expected[name]) problems.push(`${name}: has no expectation`);
  return problems;
}

async function main([step, root]) {
  const at = (...rest) => path.resolve(root, 'render-service', ...rest);
  if (step === 'payloads') {
    process.stdout.write(JSON.stringify(require(at('scripts', 'layout-payloads.js')).PAYLOADS));
    return 0;
  }
  if (step !== 'compare') throw new Error('Say payloads or compare, then the root of the app');

  const { readLayout, differences } = require('./check-render-layout');
  const [sides, ...prints] = fs.readFileSync(0, 'utf8').trim().split('\n').map((line) => JSON.parse(line));
  const title = `App on contract ${sides.app}, print service on ${sides.service}`;
  const pin = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'test', 'older-print-service.json'), 'utf8'));
  if (pin.stopsOlderPrinting !== null && pin.stopsOlderPrinting === sides.ordinary && sides.service < sides.ordinary) {
    console.log(`${title}: NOT CHECKED. This change knowingly stops printing with services before ${sides.ordinary}.`);
    return 0;
  }
  for (const print of prints) if (print.pdf) print.layout = await readLayout(Buffer.from(print.pdf, 'base64'));
  const { layouts } = JSON.parse(fs.readFileSync(at('test', 'layout-expectations.json'), 'utf8'));
  const problems = judge(sides, prints, layouts, differences);
  if (problems.length > 0) {
    console.error(`${title}: printing breaks where only one of the two is updated.`);
    for (const line of problems) console.error(`  ${line}`);
    console.error('What to do is at the top of render-service/scripts/check-across-contracts.js.');
    return 1;
  }
  const refused = prints.filter((p) => p.refused).map((p) => p.name);
  console.log(`${title}: ${prints.length - refused.length} documents print as promised${prints.some((p) => p.simplified) ? `; the older way: ${prints.filter((p) => p.simplified).map((p) => p.name).join(', ')}` : ''}${refused.length ? `; refused with a reason: ${refused.join(', ')}` : ''}`);
  return 0;
}

if (require.main === module) {
  main(process.argv.slice(2)).then((code) => { process.exitCode = code; }).catch((err) => {
    console.error(err && err.message ? err.message : err);
    process.exitCode = 1;
  });
}

module.exports = { judge };
