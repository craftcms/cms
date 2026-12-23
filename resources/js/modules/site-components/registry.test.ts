import {globSync, readFileSync} from 'node:fs';
import {expect, it} from 'vite-plus/test';
import {cpOnlyComponents, siteComponents} from './registry';

it('says whether site pages can use each web component', () => {
  const defined = globSync('packages/craftcms-ui/src/components/*/*.ts')
    .filter((file) => !/\.(test|stories)\.ts$/.test(file))
    .flatMap((file) => [
      ...readFileSync(file, 'utf8').matchAll(
        /customElements\.define\(\s*'(craft-[a-z-]+)'/g
      ),
    ])
    .map(([, tag]) => tag);

  expect(
    [...Object.keys(siteComponents), ...Object.keys(cpOnlyComponents)].sort()
  ).toEqual(defined.sort());
});
