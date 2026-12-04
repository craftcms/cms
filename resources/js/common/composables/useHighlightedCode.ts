import {watchPostEffect, type Ref} from 'vue';

const CODE_BLOCKS = 'code[data-language], pre > code[class*="language-"]';

/**
 * Highlights the code blocks in server-rendered HTML each time it renders.
 * See `highlightCodeBlocks()`. The highlighter only loads once there's code.
 */
export function useHighlightedCode(
  root: Readonly<Ref<HTMLElement | null>>,
  html: () => string | null | undefined
): void {
  watchPostEffect(async () => {
    const element = root.value;

    if (!html() || !element?.querySelector(CODE_BLOCKS)) {
      return;
    }

    const {highlightCodeBlocks} = await import('@/common/utils/highlight-code');
    highlightCodeBlocks(element);
  });
}
