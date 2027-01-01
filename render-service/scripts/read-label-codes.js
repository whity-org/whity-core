#!/usr/bin/env node
'use strict';

/**
 * Reads the code on every label of scripts/draw-label-codes.js, as a phone
 * would: the label lies on something black, so a code without its own empty
 * border fails here. Each is read as drawn and again as a printer that feeds
 * 1 mm to the right prints it, what falls off the label being lost. Four empty
 * squares are required on every side both times.
 *
 * Usage: node scripts/draw-label-codes.js | node scripts/read-label-codes.js
 */

const jsQR = require('jsqr');

const SHIFT_MM = 1;
const QUIET_SQUARES = 4;
const ROUND_MM = 4;

/** The label moved right by `shift` dots, on black, as one array of 0 (white) and 1. */
function lay(rows, shift, ground) {
  const width = rows[0].length + 2 * ground;
  const height = rows.length + 2 * ground;
  const at = (x, y) => {
    const [column, row] = [x - ground, y - ground];
    if (row < 0 || row >= rows.length || column < 0 || column >= rows[0].length) return 1;
    return column < shift ? 0 : Number(rows[row][column - shift]);
  };
  return { width, height, at };
}

function read({ width, height, at }) {
  const pixels = new Uint8ClampedArray(width * height * 4);
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) pixels.fill(at(x, y) ? 0 : 255, (y * width + x) * 4, (y * width + x) * 4 + 3);
  }
  return jsQR(pixels, width, height, { inversionAttempts: 'dontInvert' });
}

/** The first side with something in its empty border, or null. */
function crowded({ at }, { version, location }) {
  const { topLeftCorner: a, bottomRightCorner: b } = location;
  const square = (b.x - a.x) / (17 + 4 * version);
  // Half a square either way: the reader gives its corners to about a dot.
  const [near, far] = [0.5 * square, (QUIET_SQUARES - 0.5) * square];
  for (let out = near; out <= far; out += 0.5) {
    for (let along = -far; along <= b.x - a.x + far; along += 0.5) {
      const dark = (x, y) => at(Math.round(x), Math.round(y)) === 1;
      if (dark(a.x - out, a.y + along)) return 'left';
      if (dark(b.x + out, a.y + along)) return 'right';
      if (dark(a.x + along, a.y - out)) return 'top';
      if (dark(a.x + along, b.y + out)) return 'bottom';
    }
  }
  return null;
}

let input = '';
process.stdin.on('data', (chunk) => { input += chunk; }).on('end', () => {
  const pictures = JSON.parse(input);
  const failures = pictures.length === 0 ? ['no labels to read'] : [];
  for (const { name, value, dotsPerMm, rows } of pictures) {
    for (const shiftMm of [0, SHIFT_MM]) {
      const label = lay(rows, Math.round(shiftMm * dotsPerMm), Math.round(ROUND_MM * dotsPerMm));
      const tag = `${name}${shiftMm ? `, ${shiftMm} mm to the right` : ''}`;
      const code = read(label);
      if (code === null || code.data !== value) failures.push(`${tag}: the code can't be read`);
      else if (crowded(label, code)) failures.push(`${tag}: fewer than ${QUIET_SQUARES} empty squares on the code's ${crowded(label, code)} side`);
    }
  }
  if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exit(1);
  }
  console.log(`label codes: ${pictures.length * 2} read, each with its empty border`);
});
