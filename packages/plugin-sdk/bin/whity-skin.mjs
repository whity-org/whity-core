#!/usr/bin/env node
/** whity-skin validate|build|preview <folder> [--base <folder>] [--port <n>] */
import { buildSkin, formatReport, previewSkin, validateSkinFolder } from '../src/skin/node.ts';

const [command, folder, ...rest] = process.argv.slice(2);
const option = (name) => (rest.includes(name) ? rest[rest.indexOf(name) + 1] : undefined);
const baseFolder = option('--base');
if (!folder || !['validate', 'build', 'preview'].includes(command)) {
  console.error('Usage: whity-skin validate|build|preview <folder> [--base <folder>] [--port <n>]');
  process.exit(2);
}
if (command === 'preview') {
  const { url } = await previewSkin({ folder, baseFolder, port: Number(option('--port') ?? 4400) });
  console.log(`Preview: ${url} (reloads when you save; Ctrl+C stops it)`);
} else {
  const report = await (command === 'build' ? buildSkin : validateSkinFolder)(folder, { baseFolder });
  console.log(formatReport(report));
  process.exit(report.ok ? 0 : 1);
}
