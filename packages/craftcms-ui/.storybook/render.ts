import type {Args, StoryContext} from '@storybook/web-components-vite';
import {render as renderStory} from '@storybook/web-components/entry-preview';
import {render, type TemplateResult} from 'lit';

/**
 * Renders a story the way Storybook's default render does, binding each arg by
 * its key, then renders `content` into the element's default slot. Use it for
 * stories whose slotted content is a Lit template rather than an HTML string,
 * which the `default-slot` arg takes.
 */
export function renderWithContent(
  args: Args,
  context: StoryContext,
  content: TemplateResult
): DocumentFragment {
  const fragment = renderStory(args, context);
  render(content, fragment.lastElementChild as HTMLElement);
  return fragment;
}
