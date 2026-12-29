// Builds GitHub's wiki from docs/wiki, into a clone of the wiki's repository.
//   node scripts/build-wiki.mjs <wiki clone> [ref for links]
//   node scripts/build-wiki.mjs <wiki clone> --one-page     one page that points to docs.whity.dev
// Pages that docs/wiki doesn't have (any more) are removed, with --one-page all the others. Prints what changes; publishes nothing.
import { existsSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { join, posix } from 'node:path';

const onePage = process.argv.includes('--one-page');
const [out, ref = 'main'] = process.argv.slice(2).filter((a) => a !== '--one-page');
if (!out || !existsSync(out)) {
  console.error('Usage: node scripts/build-wiki.mjs <wiki clone> [ref] [--one-page]');
  process.exit(2);
}
const source = 'docs/wiki';
const repo = 'https://github.com/whity-org/whity-core';
const pages = readdirSync(source).filter((f) => f.endsWith('.md'));
// GitHub's wiki opens Home.md, spelled so.
const named = (file) => (file === 'HOME.md' ? 'Home.md' : file);
const problems = [];

/** A page links to a page by its name; everything else is a file in the repository. */
function target(link, page) {
  if (/^([a-z][a-z+.-]*:|#|\/\/)/i.test(link)) return link;
  const [path, anchor] = link.split('#');
  const file = posix.normalize(posix.join(source, decodeURI(path)));
  const hash = anchor === undefined ? '' : `#${anchor}`;
  if (posix.dirname(file) === source && pages.includes(posix.basename(file))) {
    return `${repo}/wiki/${named(posix.basename(file)).slice(0, -3)}${hash}`;
  }
  if (file.startsWith('..')) problems.push(`${page}: ${link} leaves the repository`);
  return `${repo}/${posix.extname(file) === '' ? 'tree' : 'blob'}/${ref}/${file.replace(/\/$/, '')}${hash}`;
}

/** Links outside code only: an example stays as it is written. */
function rewrite(text, page) {
  let fence = null;
  return text.split('\n').map((line) => {
    const mark = line.match(/^\s*(?:>\s*)*(`{3,}|~{3,})/)?.[1];
    if (mark && (fence === null || (mark[0] === fence[0] && mark.length >= fence.length))) {
      fence = fence === null ? mark : null;
      return line;
    }
    if (fence !== null) return line;
    return line
      .replace(/(`+)(?:(?!\1).)+\1|\]\(([^)\s]+)((?:\s+"[^"]*")?)\)/g, (all, code, link, title) =>
        code ? all : `](${target(link, page)}${title})`)
      .replace(/^(\[[^\]]+\]:\s+)(\S+)/, (all, label, link) => label + target(link, page));
  }).join('\n');
}

const built = new Map(pages.map((page) => [named(page), rewrite(readFileSync(join(source, page), 'utf8').replaceAll('\r\n', '\n'), page)]));
if (onePage) {
  built.clear();
  built.set('Home.md', `# Whity

The documentation is at **[docs.whity.dev](https://docs.whity.dev)**, with search.

- [Install Whity](https://docs.whity.dev/wiki/whity-cli/) ([العربية](https://docs.whity.dev/wiki/whity-cli-ar/))
- [Go live](https://docs.whity.dev/wiki/go-live-checklist/)
- [Build a plugin](https://docs.whity.dev/wiki/plugin-development/)
- [REST API](https://docs.whity.dev/wiki/rest-api-reference/)

The pages are written in [docs/wiki](${repo}/tree/${ref}/${source}).
`);
} else {
  built.set('_Sidebar.md', `- [[Home]]
- [[Install Whity|Whity-CLI]] ([[العربية|Whity-CLI-ar]])
- [[Setup pitfalls|Setup-Pitfalls]]
- [[Go live|Go-Live-Checklist]]
- [[Plugins|Plugin-Development]]
- [[REST API|REST-API-Reference]]

The same pages with search: [docs.whity.dev](https://docs.whity.dev)
`);
  built.set('_Footer.md', `These pages come from [docs/wiki](${repo}/tree/${ref}/${source}): a change made here is overwritten. [Licence](${repo}/blob/${ref}/LICENSE)\n`);
}

const say = { added: [], changed: [], removed: [] };
const there = readdirSync(out);
for (const old of there.filter((f) => f.endsWith('.md') && !built.has(f))) {
  rmSync(join(out, old));
  say.removed.push(old);
}
for (const [file, text] of built) {
  const at = join(out, file);
  const before = there.includes(file) ? readFileSync(at, 'utf8').replaceAll('\r\n', '\n') : null;
  if (before === text) continue;
  writeFileSync(at, text);
  say[before === null ? 'added' : 'changed'].push(file);
}
for (const [what, files] of Object.entries(say)) console.log(`${what} (${files.length}): ${files.sort().join(', ') || 'none'}`);
if (problems.length > 0) {
  console.error(problems.join('\n'));
  process.exit(1);
}
