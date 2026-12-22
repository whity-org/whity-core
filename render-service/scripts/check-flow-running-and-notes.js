#!/usr/bin/env node
'use strict';

/**
 * In a real browser, two opt-in layouts and their defaults:
 *
 * - A running band with `slotWidths: "content"` prints a long code at one side
 *   whole, where the default thirds cut it with an ellipsis.
 * - A question with `notePosition: "afterText"` prints its note above its
 *   choices; by default the note stays below them.
 *
 * Run inside the render image: node scripts/check-flow-running-and-notes.js
 */

const loadPuppeteer = async () => {
  const mod = await import('puppeteer-core');

  return mod.default ?? mod;
};

const { normaliseFlowDocument } = require('../src/flow/document');
const { buildFlowHtml } = require('../src/flow/html');

const CODE = 'DEPT-2026-2027-SEMESTER-ONE-MIDTERM-PAPER-0001';

function measure() {
  const slot = document.querySelector('#flow-body-pages .flow-running-footer .flow-running-slot-start');
  const centre = document.querySelector('#flow-body-pages .flow-running-footer .flow-running-slot-center');
  const note = document.querySelector('#flow-body-pages .flow-question-note');
  const choices = document.querySelector('#flow-body-pages .flow-choices');
  return {
    problems: (window.__FLOW_RESULT__ && window.__FLOW_RESULT__.problems) || [],
    cut: slot ? slot.scrollWidth > slot.clientWidth + 1 : null,
    centreText: centre ? centre.textContent : null,
    noteAbove: note && choices ? note.getBoundingClientRect().bottom <= choices.getBoundingClientRect().top + 1 : null,
  };
}

async function main() {
  const puppeteer = await loadPuppeteer();
  const browser = await puppeteer.launch({
    executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/usr/bin/chromium',
    headless: true,
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu'],
  });
  const failures = [];
  const render = async (direction, footerExtra, questionExtra) => {
    const doc = normaliseFlowDocument({
      direction,
      page: { preset: 'a4', margin: { topMm: 20, rightMm: 18, bottomMm: 20, leftMm: 18 } },
      footer: { start: CODE, center: 'Page {{page}} of {{pages}}', end: 'Signed by the department', ...footerExtra },
      content: [{
        type: 'question',
        number: '1',
        text: direction === 'rtl' ? 'اختر الإجابة الصحيحة' : 'Choose the right answer',
        note: direction === 'rtl' ? 'Choose the right answer' : 'اختر الإجابة الصحيحة',
        choices: { columns: 2, items: [{ label: 'A', text: 'one' }, { label: 'B', text: 'two' }] },
        ...questionExtra,
      }],
    });
    const page = await browser.newPage();
    try {
      await page.setContent(buildFlowHtml(doc), { waitUntil: 'load', timeout: 60000 });
      await page.waitForFunction('window.__FLOW_READY__ === true', { timeout: 60000 });
      return await page.evaluate(measure);
    } finally {
      await page.close();
    }
  };
  try {
    for (const direction of ['ltr', 'rtl']) {
      const plain = await render(direction, {}, {});
      const fitted = await render(direction, { slotWidths: 'content' }, { notePosition: 'afterText' });
      for (const [name, r] of [['default', plain], ['opted in', fitted]]) {
        if (r.problems.length > 0) failures.push(`[${direction} ${name}] paginator problems: ${JSON.stringify(r.problems)}`);
        if (!/Page 1 of 1/.test(r.centreText || '')) failures.push(`[${direction} ${name}] the centre slot lost its page number: ${r.centreText}`);
      }
      if (plain.cut !== true) failures.push(`[${direction}] the default thirds were expected to cut the long code (the case this option is for)`);
      if (fitted.cut !== false) failures.push(`[${direction}] slotWidths "content" still cuts the code`);
      if (plain.noteAbove !== false) failures.push(`[${direction}] by default the note must stay below the choices`);
      if (fitted.noteAbove !== true) failures.push(`[${direction}] notePosition "afterText" did not put the note above the choices`);
    }
  } finally {
    await browser.close();
  }
  if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
  }
  console.log('running band widths and question notes: ok (ltr, rtl)');
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
