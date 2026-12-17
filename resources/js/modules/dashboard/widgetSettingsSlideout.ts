import type {InertiaPageComponent} from '@/bootstrap/inertia-pages';
import {openSlideoutWith, type SlideoutInstance} from '@/common/slideouts';
import WidgetSettingsSlideout from './WidgetSettingsSlideout.vue';

export interface OpenWidgetSettingsOptions {
  title: () => string;
  /** The settings, serialized, for the unsaved-changes prompt. */
  settings: () => string;
  /** Gets the body to teleport the settings into, or `null` once it's gone. */
  mount: (target: HTMLElement | null) => void;
  /** The opener closes the panel once they're saved. */
  save: () => void;
  returnFocus?: () => HTMLElement | null | undefined;
  onClosed: () => void;
}

type WidgetSettingsContext = Pick<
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

/** Opens a widget's settings in a slideout. */
export async function openWidgetSettings({
  returnFocus,
  onClosed,
  ...context
}: OpenWidgetSettingsOptions): Promise<SlideoutInstance | null> {
  const contextId = `widget-settings-${++nextContextId}`;
  contexts.set(contextId, context);

  // SAFETY: The slideout host renders this Vue SFC exactly like its Inertia
  // page components; it does not require an Inertia page module.
  const panel = await openSlideoutWith(
    WidgetSettingsSlideout as InertiaPageComponent,
    {contextId},
    {returnFocus, onClosed}
  );

  if (!panel) {
    contexts.delete(contextId);
  }

  return panel;
}
