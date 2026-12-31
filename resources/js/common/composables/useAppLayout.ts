import {onScopeDispose, watchEffect} from 'vue';
import {setLayoutProps} from '@inertiajs/vue3';
import type {InertiaForm} from '@inertiajs/vue3';
import {useScreenPropsStore} from '@/common/composables/screen';
import type {
  ActionItem,
  ActionItemButton,
  FormSaveOptions,
} from '@/common/types';

export interface UseAppLayoutOptions {
  title?: string;
  saveDisabled?: boolean;
  /** See `ScreenProps.handlesReadOnly`. */
  handlesReadOnly?: boolean;
  /** See `ScreenProps.hideFooter`. */
  hideFooter?: boolean;
  submitButtonLabel?: string;
  form?: InertiaForm<any> | null;
  defaultFormActions?: Array<'saveAndContinueEditing'>;
  formActions?: Array<ActionItem>;
  formAdditionalActions?: Array<ActionItem>;
  formAdditionalButtons?: Array<ActionItemButton>;
  /** Controls below the secondary nav. See `ScreenProps.subnavActions`. */
  subnavActions?: Array<ActionItem>;
  /** The secondary nav itself. See `ScreenProps.subnav`. */
  subnav?: Array<CraftCms.Cms.Cp.Data.NavItem>;
  /** Caps and centers the content column. See `ScreenProps.contentMaxWidth`. */
  contentMaxWidth?: boolean | string;
  /** Ends the content header with a rule. See `ScreenProps.headerRule`. */
  headerRule?: boolean;
  /** The screen's own edit page. See `ScreenProps.editUrl`. */
  editUrl?: string | null;
  /**
   * Restores Craft 5's `#main-form`/`#content`/`#details`/`#page-container`/
   * `#toolbar`. See `ScreenProps.legacyIds`.
   */
  legacyIds?: boolean;
  onSave?: (options?: FormSaveOptions) => void;
}

/**
 * Configures the ambient `AppLayout` for pages that do NOT render
 * `<AppLayout>` inline (i.e. pages that keep the default Inertia layout
 * instead of opting out with `defineOptions({layout: []})`).
 *
 * Props are pushed into the layout via Inertia's layout-props store, and
 * unset when the page unmounts, so pages don't need to clean up after
 * themselves.
 *
 * Inside a slideout they go to the panel's own store instead: Inertia's
 * layout props address the single layout Inertia rendered, so a slideout
 * writing to them would reconfigure the base page underneath it.
 *
 * Pass a getter when any option derives from reactive state (a computed,
 * props that can change after mount, …); it re-applies whenever its
 * reactive dependencies change. A plain object is applied as a one-time
 * snapshot.
 */
export function useAppLayout(
  options: UseAppLayoutOptions | (() => UseAppLayoutOptions)
): void {
  const resolve = options instanceof Function ? options : () => options;
  const screenProps = useScreenPropsStore();

  if (screenProps) {
    watchEffect(() => screenProps.set(resolve()));
    return;
  }

  // Inertia keeps layout props through a visit that preserves state, which
  // `router.post()` and form submissions do by default, even when the
  // response renders another page. Unset this page's when it goes, so its
  // buttons don't carry over to the next page, such as an import plan's Save
  // and Run plan buttons to the run they start.
  const keys = new Set<string>();

  // `setLayoutProps` types its `props` argument as `Partial<LayoutProps>`,
  // which defaults to `Record<string, unknown>` (an index signature) unless
  // the app augments Inertia's `LayoutProps` config type. Cast through
  // `Record<string, unknown>` since `UseAppLayoutOptions` is structurally
  // compatible but doesn't declare an index signature.
  watchEffect(() => {
    const props = resolve();
    Object.keys(props).forEach((key) => keys.add(key));
    setLayoutProps<UseAppLayoutOptions>(props);
  });

  onScopeDispose(() =>
    setLayoutProps<UseAppLayoutOptions>(
      Object.fromEntries([...keys].map((key) => [key, undefined]))
    )
  );
}
