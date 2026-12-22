'use strict';

/**
 * The payload half of the render contract (WHIT-1720).
 *
 * An app accepts any renderer that serves its contract, whatever the two
 * releases are. That is only safe while "contract 3" means one fixed set of
 * payloads. So the words a payload may use are written down in
 * contract-vocabulary.json together with the contract they belong to, and
 * adding one here without raising the contract fails.
 *
 * Words are the block types, theme keys and so on, and every field the
 * validators read off a block or the payload itself. The printed half (what
 * those payloads look like) is scripts/check-render-layout.js.
 *
 * After raising the contract (src/Core/Document/Render/RenderContract.php says
 * when), or after a refactor that adds no field a caller can send:
 *
 *   UPDATE_RENDER_VOCABULARY=1 npx jest contract-vocabulary
 */

const fs = require('node:fs');
const path = require('node:path');

const { readRenderContract } = require('../scripts/write-build-info');
const { VOCABULARY } = require('../src/flow/document');
const { LABEL_BLOCK_TYPES } = require('../src/flow/labels');
const { SECTION_STYLES, LETTERHEAD_LAYOUTS } = require('../src/flow/form');

const STORED = path.join(__dirname, 'contract-vocabulary.json');
const READS_PAYLOADS = ['document.js', 'form.js', 'paper.js', 'chart.js', 'labels.js'];

function fieldsRead() {
  const fields = new Set();
  for (const file of READS_PAYLOADS) {
    const source = fs.readFileSync(path.join(__dirname, '..', 'src', 'flow', file), 'utf8');
    for (const [, owner, name] of source.matchAll(/\b(block|payload|cell|item|spec)\.([a-zA-Z]\w*)/g)) {
      fields.add(`${owner}.${name}`);
    }
  }
  return [...fields].sort();
}

function current() {
  return {
    ...VOCABULARY,
    labelBlockTypes: [...LABEL_BLOCK_TYPES],
    sectionStyles: [...SECTION_STYLES],
    letterheadLayouts: [...LETTERHEAD_LAYOUTS],
    fields: fieldsRead(),
  };
}

test('a payload word added or removed raises the render contract', () => {
  const now = { contract: readRenderContract().render_contract, vocabulary: current() };
  if (process.env.UPDATE_RENDER_VOCABULARY === '1') {
    fs.writeFileSync(STORED, `${JSON.stringify(now, null, 2)}\n`);
  }
  // Failing here? Raise RenderContract::CURRENT if callers can now send
  // something new, then update the stored file as the note above says.
  expect(now).toEqual(JSON.parse(fs.readFileSync(STORED, 'utf8')));
});

test('the scan still finds the fields it is there to watch', () => {
  const fields = fieldsRead();
  expect(fields).toEqual(expect.arrayContaining(['block.type', 'block.widthPercent', 'payload.coverPages']));
  expect(fields.length).toBeGreaterThan(60);
});
