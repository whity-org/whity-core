/**
 * For a skin's own tests (SDK 1.238), with any runner:
 *
 *   import { expectGoodSkin } from '@whity/plugin-sdk/skin/testing';
 *   test('the skin is good', () => expectGoodSkin(skin, { hasAsset, allowChanged: 2 }));
 */
import { NON_TEXT_PAIRS, TEXT_PAIRS, contrast, validateSkin, type ResolvedSkin, type Skin, type ValidateOptions } from '#skin/index';

export interface ExpectOptions extends ValidateOptions {
  /** Fail when the guard rails adjust more colours than this. Default: any number. */
  allowChanged?: number;
  /** Fail on warnings too, such as missing Arabic. */
  strict?: boolean;
}

/** Throws one error that lists everything wrong; returns the compiled skin for further checks. */
export function expectGoodSkin(skin: Skin, options: ExpectOptions = {}): ResolvedSkin {
  const report = validateSkin(skin, options);
  const changed = report.issues.filter((issue) => issue.level === 'changed');
  const bad = [
    ...report.issues.filter((issue) => issue.level === 'error' || (options.strict && issue.level === 'warning')),
    ...(changed.length > (options.allowChanged ?? Infinity) ? changed : []),
  ];
  if (bad.length > 0 || !report.resolved) throw new Error(`${skin.id}:\n${bad.map((issue) => `- ${issue.message} ${issue.fix}`).join('\n')}`);
  return report.resolved;
}

/** Every text and edge pair with its contrast, per mode: for a table in a test's output. */
export function contrastTable(resolved: ResolvedSkin): { mode: 'light' | 'dark'; on: string; role: string; ratio: number; needed: number }[] {
  return (['light', 'dark'] as const).flatMap((mode) =>
    [...TEXT_PAIRS.map((pair) => [...pair, 4.5] as const), ...NON_TEXT_PAIRS.map((pair) => [...pair, 3] as const)].flatMap(([on, role, needed]) => {
      const colours = resolved.colours[mode];
      return colours[on] && colours[role] ? [{ mode, on, role, needed, ratio: Math.round(contrast(colours[on], colours[role]) * 100) / 100 }] : [];
    })
  );
}
