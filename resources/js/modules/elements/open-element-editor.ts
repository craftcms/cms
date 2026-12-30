import EditElementController from '@/actions/CraftCms/Cms/Http/Controllers/Elements/EditElementController';
import {getUrl} from '@/common/craft/url';
import {
  openSlideout,
  type OpenSlideoutOptions,
  type SlideoutInstance,
} from '@/common/slideouts';

/** An element, as much of it as its editor needs. */
export interface EditableElement {
  id: number;
  siteId?: number | string | null;
  cpEditUrl?: string | null;
}

/**
 * Opens an element's editor in a slideout: its own edit screen, or the generic
 * one for an element type that has none. `query` adds editor params, such as
 * `prevalidate`.
 */
export function openElementEditor(
  element: EditableElement,
  elementType: string,
  options: OpenSlideoutOptions = {},
  query: Record<string, string | number> = {}
): Promise<SlideoutInstance | null> {
  const href = element.cpEditUrl
    ? getUrl(element.cpEditUrl, query)
    : EditElementController['/{cpTrigger?}/{actionTrigger?}/elements/edit'].url(
        undefined,
        {
          query: {
            elementType,
            elementId: element.id,
            siteId: element.siteId ?? null,
            ...query,
          },
        }
      );

  return openSlideout(href, options);
}
