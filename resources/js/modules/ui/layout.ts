/** A node's layout. See `Nodes\Concerns\HasLayout`. */
export type UiLayout = {
  direction: 'vertical' | 'horizontal';
  gap?: 'none' | 'xs' | 'sm' | 'md' | 'lg' | 'xl' | '2xl';
  align?: 'start' | 'center' | 'end' | 'baseline' | 'stretch';
  wrap?: boolean;
};

/** The classes of the element a layout's nodes are rendered in. See `.ui-layout` in cp.css. */
export function layoutClasses(layout: UiLayout): string[] {
  return [
    'ui-layout',
    ...(layout.direction === 'horizontal' ? ['ui-layout--horizontal'] : []),
    ...(layout.wrap ? ['ui-layout--wrap'] : []),
    ...(layout.align ? [`ui-layout--align-${layout.align}`] : []),
  ];
}

export function layoutStyle(
  layout: Pick<UiLayout, 'gap'>
): Record<string, string> | undefined {
  if (!layout.gap) {
    return undefined;
  }

  return {
    '--ui-layout-gap':
      layout.gap === 'none' ? '0px' : `var(--c-spacing-${layout.gap})`,
  };
}
