'use strict';

/**
 * How a label's blocks are arranged (WHIT-2324).
 *
 * `plain`: one under the other, as every label printed until now.
 * `band`: what a shop floor reads from a step away. The opening heading is white
 * on a black band, a heading right after it stands at the band's other end (the
 * name, then the number); the codes stand beside the facts instead of under
 * them; what follows the last divider is the line at the label's foot.
 *
 * The blocks say nothing about places, so the same label prints either way.
 * The band is black, not the brand's colour: label printers have one ink.
 */

const LABEL_LAYOUTS = ['plain', 'band'];

const isCode = (block) => block.type === 'qr' || block.type === 'barcode';

/** @returns {{ band: object[], facts: object[], codes: object[], foot: object[] }} */
function partsOf(blocks) {
  let start = 0;
  while (start < 2 && blocks[start] && blocks[start].type === 'heading') start += 1;
  const rest = blocks.slice(start);
  const line = rest.map((block) => block.type).lastIndexOf('divider');
  // A code is never in the foot: it needs the height.
  const foot = line === -1 ? [] : rest.slice(line + 1).filter((block) => !isCode(block));
  const middle = line === -1 ? rest : [...rest.slice(0, line), ...rest.slice(line + 1).filter(isCode)];
  return { band: blocks.slice(0, start), facts: middle.filter((block) => !isCode(block)), codes: middle.filter(isCode), foot };
}

/** The label's inner HTML; `draw` renders a list of blocks. */
function arrangeLabel(blocks, draw) {
  const { band, facts, codes, foot } = partsOf(blocks);
  const part = (name, list) => (list.length > 0 ? `<div class="flow-label-${name}">${draw(list)}</div>` : '');
  // A barcode needs the label's width; only QR codes stand beside the facts.
  const beside = facts.length > 0 && codes.length > 0 && codes.every((block) => block.type === 'qr');
  return (
    part('band', band) +
    `<div class="flow-label-middle${beside ? ' flow-label-beside' : ''}">${part('facts', facts)}${part('codes', codes)}</div>` +
    part('foot', foot)
  );
}

const LABEL_LAYOUT_CSS = `
.flow-label-banded { display: flex; flex-direction: column; gap: 1.4mm; }
.flow-label-banded > * { margin: 0 !important; flex: none; }
.flow-label-band { display: flex; align-items: center; justify-content: space-between; gap: 3mm; padding: 1.4mm 2.4mm; border-radius: 3mm 3mm 0.8mm 0.8mm; background: #000; color: #fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.flow-label-band .flow-heading { margin: 0; color: #fff; line-height: 1.15; }
.flow-label-band .flow-heading + .flow-heading { flex: none; white-space: nowrap; }
.flow-label-banded .flow-label-middle { flex: 1 0 auto; }
.flow-label-beside { display: grid; grid-template-columns: minmax(0, 1fr) auto; column-gap: 3mm; align-items: start; }
.flow-label-banded :is(.flow-label-facts, .flow-label-codes) > * { margin: 0 0 0.6mm; }
.flow-label-banded .flow-facts { display: grid; grid-template-columns: fit-content(45%) minmax(0, 1fr); column-gap: 2mm; border: 0; border-radius: 0; }
.flow-label-banded .flow-fact { display: contents; }
.flow-label-banded .flow-fact-value { overflow-wrap: anywhere; }
/* Words such as "Scan for status", close under the code: its own empty border is the gap. */
.flow-label-banded .flow-qr { text-align: center; }
.flow-label-banded .flow-qr-reference { margin-top: 0; font-family: inherit; letter-spacing: normal; }
.flow-label-foot { display: flex; align-items: baseline; justify-content: space-between; gap: 3mm; border-top: 0.5mm solid #000; padding-top: 1mm; font-weight: 600; }
.flow-label-foot > * { margin: 0; }
.flow-label-foot > :not(:first-child) { text-align: end; }
`;

module.exports = { LABEL_LAYOUTS, LABEL_LAYOUT_CSS, arrangeLabel, partsOf };
