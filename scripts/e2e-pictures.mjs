#!/usr/bin/env node
// Writes the pictures attached to Playwright JSON reports as PNG files.
//
//   node scripts/e2e-pictures.mjs <folder with the reports> <folder for the pictures>
//
// See web/e2e/support/pictures.ts for how they are taken.

import { mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const [from, to] = process.argv.slice(2);
if (!from || !to) {
  console.error('usage: node scripts/e2e-pictures.mjs <reports folder> <pictures folder>');
  process.exit(2);
}
mkdirSync(to, { recursive: true });
let count = 0;
const visit = (suite) => {
  for (const spec of suite.specs ?? [])
    for (const test of spec.tests ?? [])
      for (const { name, contentType, body } of (test.results ?? []).at(-1)?.attachments ?? []) {
        if (contentType !== 'image/png' || !body) continue;
        const file = join(to, `${name.replace(/[^\w.-]+/g, '-')}.png`);
        writeFileSync(file, Buffer.from(body, 'base64'));
        console.log(file);
        count++;
      }
  for (const child of suite.suites ?? []) visit(child);
};
for (const name of readdirSync(from, { recursive: true })) {
  if (!String(name).endsWith('.json')) continue;
  for (const suite of JSON.parse(readFileSync(join(from, String(name)), 'utf8')).suites ?? []) visit(suite);
}
if (count === 0) {
  console.error('no pictures in these reports');
  process.exit(1);
}
