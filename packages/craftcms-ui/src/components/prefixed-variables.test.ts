import {globSync, readFileSync} from 'node:fs';
import {join} from 'node:path';
import {expect, it} from 'vite-plus/test';

const SRC = join(import.meta.dirname, '..');

/**
 * Site pages only get the theme's `--c-*` variables. The palette and Tailwind's
 * theme share unprefixed names with the site's own theme, so a component
 * reading one would take the site's value.
 */
it('reads the theme through prefixed variables', () => {
  const theme = new Set(
    ['variables.css', 'color-palette.css'].flatMap((file) =>
      [
        ...readFileSync(join(SRC, 'styles/shared', file), 'utf8').matchAll(
          /^\s*(--(?!c-)[\w-]+):/gm
        ),
      ].map(([, name]) => name!)
    )
  );
  expect(theme.size).toBeGreaterThan(200);

  const reads = globSync(join(SRC, '{components,mixins,styles}/**/*.ts'))
    .filter((file) => !/\.(test|stories)\.ts$/.test(file))
    .flatMap((file) =>
      [...readFileSync(file, 'utf8').matchAll(/var\(\s*(--[\w-]+)/g)]
        .filter(([, name]) => theme.has(name!))
        .map(([, name]) => `${file.slice(SRC.length + 1)}: ${name}`)
    );

  expect(reads).toEqual([]);
});
