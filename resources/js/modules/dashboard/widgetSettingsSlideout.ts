import type {InertiaPageComponent} from '@/bootstrap/inertia-pages';
import {openSlideoutWith, type SlideoutInstance} from '@/common/slideouts';
import WidgetSettingsSlideout from './WidgetSettingsSlideout.vue';

export interface OpenWidgetSettingsOptions {
  title: () => string;
  /** The settings as they stand, serialized, so the panel can tell when they've changed. */
  settings: () => string;
  /** Receives the panel's body to teleport the settings into, or `null` once it's gone. */
  mount: (target: HTMLElement | null) => void;
  /** Saves the settings. The opener closes the panel once they're saved. */
  save: () => void;
  opener?: HTMLElement | null;
  returnFocus?: () => HTMLElement | null | undefined;
  onClosed: () => void;
}

export type WidgetSettingsContext = Pick<
  OpenWidgetSettingsOptions,
  'title' | 'settings' | 'mount' | 'save'
>;

const contexts = new Map<string, WidgetSettingsContext>();
let nextContextId = 0;

export function takeWidgetSettingsContext(id: string): WidgetSettingsContext {
  const context = contexts.get(id);
  contexts.delete(id);
  if (!context) {
    throw new Error('Widget settings context was not found.');
  }
  return context;
}

/**
 * Opens a widget's settings in a slideout. The panel only provides the
 * chrome: the dashboard teleports the settings into it, so they stay in step
 * with the widget they're for.
 */
export function openWidgetSettings({
  opener,
  returnFocus,
  onClosed,
  ...context
}: OpenWidgetSettingsOptions): SlideoutInstance | null {
  const contextId = `widget-settings-${++nextContextId}`;
  contexts.set(contextId, context);

  // SAFETY: The slideout host renders this Vue SFC exactly like its Inertia
  // page components; it does not require an Inertia page module.
  const panel = openSlideoutWith(
    WidgetSettingsSlideout as InertiaPageComponent,
    {contextId},
    {opener, returnFocus, onClosed}
  );

  if (!panel) {
    contexts.delete(contextId);
  }

  return panel;
}
