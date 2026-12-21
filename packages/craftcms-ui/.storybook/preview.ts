import type {
  Preview,
  WebComponentsRenderer,
} from '@storybook/web-components-vite';
import '../src/styles/cp.css';
import './preview.css';
import {withThemeByDataAttribute} from '@storybook/addon-themes';
import {ThemedDocsContainer} from './themed-docs-container';
import './syntax-highlighting';
import {renderedMarkup} from './source';

/**
 * Gives an arg named for a property and its attribute's arg (`hideIcon` and
 * `hide-icon`) one value, the one a story or control set. Otherwise a template
 * sets one after the other, and the default can undo what the story set.
 */
function syncPropertyAndAttributeArgs(
  args: Record<string, unknown>,
  initialArgs: Record<string, unknown>
): Record<string, unknown> {
  const synced = {...args};
  const changed = (name: string) => args[name] !== initialArgs[name];

  for (const name of Object.keys(args)) {
    const attribute = name.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`);
    if (attribute === name || !(attribute in args)) {
      continue;
    }

    // Storybook 11 doesn't give the preview the manifest's defaults, so the
    // attribute arg wins unless it's unset or only the property's control
    // changed.
    const value =
      args[attribute] === undefined || (changed(name) && !changed(attribute))
        ? args[name]
        : args[attribute];
    synced[name] = value;
    synced[attribute] = value;
  }

  return synced;
}

/** The CP's surfaces, as backgrounds that follow the theme. */
const SURFACES = [
  'default',
  'raised',
  'sunken',
  'form',
  'overlay',
  'page',
  'details',
];

const preview: Preview = {
  parameters: {
    backgrounds: {
      options: Object.fromEntries(
        SURFACES.map((name) => [
          name,
          {name: `Surface: ${name}`, value: `var(--c-surface-${name})`},
        ])
      ),
    },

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
      source: {transform: renderedMarkup},
      container: ThemedDocsContainer,
    },

    a11y: {
      // 'todo' - show a11y violations in the test UI only
      // 'error' - fail CI on a11y violations
      // 'off' - skip a11y checks entirely
      test: 'error',
      config: {
        // The tests run with the “Underline links” preference on (see
        // `beforeEach` below), so `link-in-text-block` checks the case where
        // someone relies on it.
        rules: import.meta.env.VITEST
          ? []
          : [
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
        args: syncPropertyAndAttributeArgs(context.args, context.initialArgs),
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
  beforeEach() {
    if (import.meta.env.VITEST) {
      document.body.classList.add('underline-links');
    }
  },
  tags: ['autodocs'],
};

export default preview;
