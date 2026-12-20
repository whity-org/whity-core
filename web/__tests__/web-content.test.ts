/**
 * @jest-environment node
 *
 * WHIT-1622: the worker follows what the browser runs, not the commit.
 */
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { webContentId } from '@/lib/web-content';

function repo(files: Record<string, string>): string {
  const root = mkdtempSync(path.join(tmpdir(), 'web-content-'));
  for (const [rel, body] of Object.entries(files)) {
    mkdirSync(path.dirname(path.join(root, rel)), { recursive: true });
    writeFileSync(path.join(root, rel), body);
  }
  return root;
}

const base = {
  'package-lock.json': '{}',
  'web/app/page.tsx': 'export default function Page() {}',
  'packages/ui/src/button.tsx': 'export const Button = 1;',
  'src/Core/CoreVersion.php': "const VERSION = '0.2.36';",
};

describe('webContentId', () => {
  const made: string[] = [];
  const make = (files: Record<string, string>) => {
    const root = repo(files);
    made.push(root);
    return root;
  };
  afterAll(() => made.forEach((root) => rmSync(root, { recursive: true, force: true })));

  it('is the same for the same web files, whatever else changed', () => {
    const a = webContentId(make(base));
    const b = webContentId(make({ ...base, 'src/Http/Kernel.php': '<?php // server only' }));
    const c = webContentId(make({ ...base, 'web/__tests__/page.test.tsx': 'test', 'web/app/page.stories.tsx': 's', 'web/node_modules/x/index.js': 'x', 'web/.next/BUILD_ID': 'abc' }));
    const d = webContentId(make({ ...base, 'web/app/page.tsx': 'export default function Page() {}'.replace(/\n/g, '\r\n') }));
    expect(a).toMatch(/^[0-9a-f]{16}$/);
    expect(b).toBe(a);
    expect(c).toBe(a);
    expect(d).toBe(a);
  });

  it('changes when a file the browser runs changes', () => {
    const a = webContentId(make(base));
    expect(webContentId(make({ ...base, 'packages/ui/src/button.tsx': 'export const Button = 2;' }))).not.toBe(a);
    expect(webContentId(make({ ...base, 'web/app/new/page.tsx': 'x' }))).not.toBe(a);
    expect(webContentId(make({ ...base, 'package-lock.json': '{"x":1}' }))).not.toBe(a);
  });

  it('follows a plugin web extension but not the plugin\'s PHP', () => {
    const withExtension = { ...base, 'plugins/Learnco/web/whity-web-extension.tsx': 'export default 1;' };
    const a = webContentId(make(withExtension));
    expect(a).not.toBe(webContentId(make(base)));
    expect(webContentId(make({ ...withExtension, 'plugins/Learnco/LearncoPlugin.php': '<?php' }))).toBe(a);
    expect(webContentId(make({ ...withExtension, 'plugins/Learnco/web/whity-web-extension.tsx': 'export default 2;' }))).not.toBe(a);
  });

  it('is null when there is nothing to fingerprint', () => {
    expect(webContentId(make({ 'README.md': 'x' }))).toBeNull();
  });
});
