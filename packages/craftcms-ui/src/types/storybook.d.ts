declare module '@storybook/web-components/entry-preview' {
  import type {Args, StoryContext} from '@storybook/web-components-vite';

  /** Storybook's default web components render, which ships without types. */
  export function render(args: Args, context: StoryContext): DocumentFragment;
}
