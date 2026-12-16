import type {InertiaPageComponent} from '@/bootstrap/inertia-pages';
import type {ScreenPageProps} from '@/common/composables/screen';
import {openSlideoutWith, type OpenSlideoutOptions} from '@/common/slideouts';
import type {BaseOption} from '@/common/types';
import type {SystemMessageData} from '@/modules/utilities/types/utilities';
import SystemMessageEditor from './SystemMessageEditor.vue';

/**
 * Opens a system message in the message editor slideout, in the primary
 * language.
 */
export function openSystemMessageEditor(
  message: Omit<SystemMessageData, 'language'>,
  locales: Array<BaseOption>,
  primaryLanguage: string,
  options: OpenSlideoutOptions
): void {
  // SAFETY: The slideout host renders this imported Vue SFC exactly like its
  // Inertia page components; it does not require an Inertia page module.
  const editor = SystemMessageEditor as InertiaPageComponent;
  // SAFETY: The triggers came from the server as JSON, so they are plain data
  // even though their type allows a `renderOption` callback.
  const editedMessage = {
    ...message,
    language: primaryLanguage,
  } as unknown as ScreenPageProps;

  openSlideoutWith(
    editor,
    {
      message: editedMessage,
      locales: locales.map(({label, value}) => ({label, value})),
    },
    options
  );
}
