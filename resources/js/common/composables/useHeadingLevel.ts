import {inject, provide, type InjectionKey} from 'vue';

/**
 * The level of the heading that introduces the section a component renders
 * in, so its own headings nest under it rather than guessing a fixed level.
 */
const HEADING_LEVEL: InjectionKey<number> = Symbol('headingLevel');

/** Tells the content rendered inside this component what its heading is. */
export function provideHeadingLevel(level: number): void {
  provide(HEADING_LEVEL, level);
}

/**
 * The level of the heading this component renders under: the nearest
 * `provideHeadingLevel()`, otherwise the page's `h1`.
 */
export function useSectionHeadingLevel(): number {
  return inject(HEADING_LEVEL, 1);
}

/** An `h1`–`h6` tag `levels` below `level`, never past `h6`. */
export function headingTag(level: number, levels = 1): string {
  return `h${Math.min(level + levels, 6)}`;
}
