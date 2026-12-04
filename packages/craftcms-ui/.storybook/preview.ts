import type {
  Preview,
  WebComponentsRenderer,
} from '@storybook/web-components-vite';
import '../src/styles/cp.css';
import './preview.css';
import {withThemeByDataAttribute} from '@storybook/addon-themes';
import {ThemedDocsContainer} from './themed-docs-container';
import './syntax-highlighting';
import {setCustomElementsManifest} from '@storybook/web-components';
import manifest from '../dist/custom-elements.json' with {type: 'json'};
import {setStorybookHelpersConfig} from '@wc-toolkit/storybook-helpers';
import {
  createUrlIconResolver,
  getIconUrl,
  setIconResolver,
} from '../src/utilities/icons.js';

setStorybookHelpersConfig({
  /** hides the `arg ref` label on each control */
  hideArgRef: false,
  /** sets the custom type reference in the Custom Elements Manifest */
  typeRef: 'parsedTypes',
  /** Adds a <script> tag where a `component` variable will reference the story's component */
  setComponentVariable: false,
  /** renders default values for attributes and CSS properties */
  renderDefaultValues: false,
});

setCustomElementsManifest(manifest);

const FONT_AWESOME_CDN_URL =
  'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@7.0.0/svgs';

// The control panel's custom icons are in the repo, so stories can show them too.
const CUSTOM_ICONS_DIR = '../../../cms-assets/resources/icons/custom-icons';
const CUSTOM_ICONS = import.meta.glob<string>(
  '../../../cms-assets/resources/icons/custom-icons/*.svg',
  {query: '?url', import: 'default', eager: true}
);

setIconResolver(
  createUrlIconResolver((name, family, variant) => {
    const custom =
      name.startsWith('custom-icons/') ||
      family === 'custom-icons' ||
      variant === 'custom-icons'
        ? CUSTOM_ICONS[
            `${CUSTOM_ICONS_DIR}/${name.replace(/^custom-icons\//, '')}.svg`
          ]
        : undefined;

    if (custom) {
      return custom;
    }

    if (family === 'custom-icons' || variant === 'custom-icons') {
      return null;
    }

    return getIconUrl(name, family, variant, FONT_AWESOME_CDN_URL);
  })
);

/**
 * Gives an arg named for a property and its attribute's arg (`hideIcon` and
 * `hide-icon`) one value, the one a story or control set. Otherwise a template
 * sets one after the other, and the default can undo what the story set.
 */
function syncPropertyAndAttributeArgs(
  args: Record<string, unknown>,
  argTypes: Record<string, {defaultValue?: unknown}>
): Record<string, unknown> {
  const synced = {...args};
  const isSet = (name: string) =>
    args[name] !== undefined && args[name] !== argTypes[name]?.defaultValue;

  for (const name of Object.keys(args)) {
    const attribute = name.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`);
    if (attribute === name || !(attribute in args)) {
      continue;
    }

    const value =
      isSet(attribute) || args[name] === undefined
        ? args[attribute]
        : args[name];
    synced[name] = value;
    synced[attribute] = value;
  }

  return synced;
}

const preview: Preview = {
  parameters: {
    controls: {
      expanded: true,
      matchers: {
        color: /(background|color)$/i,
        date: /Date$/i,
      },
    },

    docs: {
      // Show each story's source in a "Code" panel alongside Controls, so the
      // markup is available from the story view and not only from the docs
      // page. Stories that pin `docs.source.code` supply that value here too.
      codePanel: true,
      container: ThemedDocsContainer,
    },

    options: {
      storySort: {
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
    },

    a11y: {
      // 'todo' - show a11y violations in the test UI only
      // 'error' - fail CI on a11y violations
      // 'off' - skip a11y checks entirely
      test: 'error',
      config: {
        rules: [
          {
            // Links in running text are told apart from it by color alone,
            // unless the user turns on the “Underline links” accessibility
            // preference, which underlines them everywhere.
            id: 'link-in-text-block',
            enabled: false,
          },
        ],
      },
    },
  },
  decorators: [
    (story, context) =>
      story({
        ...context,
        args: syncPropertyAndAttributeArgs(context.args, context.argTypes),
      }),
    withThemeByDataAttribute<WebComponentsRenderer>({
      themes: {
        light: 'light',
        dark: 'dark',
      },
      defaultTheme: 'light',
      attributeName: 'data-theme',
    }),
  ],
  tags: ['autodocs'],
};

export default preview;
