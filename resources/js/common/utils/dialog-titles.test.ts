import {globSync, readFileSync} from 'node:fs';
import {join} from 'node:path';
import {expect, it} from 'vite-plus/test';

/**
 * A confirmation or prompt dialog's title names the action and what it applies
 * to, such as “Delete route”, not a bare verb such as “Delete”. Screen readers
 * announce the title first, before the question (WCAG 2.4.6). See “Dialog
 * titles” in `.github/instructions/a11y.instructions.md`.
 *
 * Checks every `confirmInDialog()` and `promptInDialog()` call whose `label`
 * is a literal `t()` string, or falls back to one. Labels built elsewhere
 * aren't checked.
 */

const ROOT = join(import.meta.dirname, '../../../..');
const SOURCES = [
  'resources/js/**/*.{ts,vue}',
  'yii2-adapter/resources/js/**/*.{ts,vue}',
  'packages/*/src/**/*.{ts,js}',
];
const CALL = /\b(?:confirmInDialog|promptInDialog)\(\{([\s\S]*?)\}\)/g;
// A literal title, or the literal a computed one falls back to: `label: t('…')`
// or `label: label || t('…')`.
const LABEL = /\blabel:\s*(?:[^,\n]*\|\|\s*)?t\(\s*'((?:[^'\\]|\\.)*)'/;

function literalTitles(): Array<{file: string; title: string}> {
  const titles: Array<{file: string; title: string}> = [];

  for (const pattern of SOURCES) {
    for (const file of globSync(pattern, {cwd: ROOT})) {
      if (/\.(test|stories)\.|\/node_modules\//.test(file)) {
        continue;
      }
      const source = readFileSync(join(ROOT, file), 'utf8');
      for (const [, body] of source.matchAll(CALL)) {
        const title = body!.match(LABEL)?.[1];
        if (title !== undefined) {
          titles.push({file, title});
        }
      }
    }
  }

  return titles;
}

it('titles every confirmation and prompt with the action and what it applies to', () => {
  const titles = literalTitles();
  // The scan has to find the dialogs it guards, or it passes by finding none.
  expect(titles.length).toBeGreaterThan(20);

  const bare = titles.filter(
    ({title}) => !/\s/.test(title.trim()) || /^are you sure/i.test(title)
  );

  expect(bare).toEqual([]);
});
