import type {StorybookConfig} from '@storybook/web-components-vite';

import {dirname} from 'path';
import {fileURLToPath} from 'url';
import {mergeConfig} from 'vite';
import remarkGfm from 'remark-gfm';

/**
 * This function is used to resolve the absolute path of a package.
 * It is needed in projects that use Yarn PnP or are set up within a monorepo.
 */
function getAbsolutePath(value: string): string {
  return dirname(fileURLToPath(import.meta.resolve(`${value}/package.json`)));
}

const config: StorybookConfig = {
  stories: ['../src/**/*.mdx', '../src/**/*.stories.@(js|jsx|mjs|ts|tsx)'],
  // `craft-icon` fetches `/vendor/craft/icons/<family>/<name>.svg` by default,
  // as in the CP. Serving Craft's own set covers the light and custom icons
  // that Font Awesome Free doesn't have.
  staticDirs: [
    {from: '../../../cms-assets/resources/icons', to: '/vendor/craft/icons'},
  ],
  addons: [
    getAbsolutePath('@chromatic-com/storybook'),
    getAbsolutePath('@storybook/addon-themes'),
    {
      name: getAbsolutePath('@storybook/addon-docs'),
      // GitHub-flavored Markdown, so docs can use tables.
      options: {
        mdxPluginOptions: {mdxCompileOptions: {remarkPlugins: [remarkGfm]}},
      },
    },
    getAbsolutePath('@storybook/addon-a11y'),
    getAbsolutePath('@storybook/addon-vitest'),
  ],
  framework: {
    name: getAbsolutePath('@storybook/web-components-vite'),
    options: {
      customElementsManifest: '../dist/custom-elements.json',
      // The repository root's vite.config.js builds the Laravel app, not this
      // package, so Storybook shouldn't look for one.
      builder: {viteConfigPath: null},
    },
  },

  viteFinal(config, {configType}) {
    return mergeConfig(config, {
      resolve: {
        tsconfigPaths: true,
      },
    });
  },
  storySorts: [
    {
      method: 'alphabetical',
      // Everything else sorts alphabetically beneath these. Getting Started
      // leads because a first-time reader lands on the sidebar, and Tokens
      // trails because it explains what the component pages reference.
      order: [
        'Getting Started',
        ['Introduction', 'Installation', 'Theming'],
        'Components',
        'Form Controls',
        ['Choice Controls', 'Select Controls', 'Text Controls'],
        'JavaScript API',
        ['Factory', 'Utilities', 'Services', 'Reactive Controllers'],
        'Tokens',
      ],
    },
  ],
};
export default config;
