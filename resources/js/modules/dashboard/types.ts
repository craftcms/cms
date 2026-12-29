import type {UiPayload, UiValues} from '@/modules/ui/types';
import type {UserAvatarData} from '@/common/types';

export type WidgetType = CraftCms.Cms.Dashboard.Data.WidgetTypeData;

export type DashboardWidget = Omit<
  CraftCms.Cms.Dashboard.Data.WidgetData,
  'settings'
> & {
  settings: UiValues;
  /**
   * The settings' UI, once it's loaded. The dashboard loads it when the
   * settings open (see `hasSettings`).
   */
  settingsUi?: UiPayload | null;
};

/** A dashboard tab as the settings sidebar lists it, with its widgets. */
export type DashboardSettingsTab = {
  key: string;
  name: string;
  widgets: DashboardWidget[];
};

/**
 * Where a widget's settings are sent instead of being saved, such as the
 * dashboard builder's, which renders the widget from them, unsaved. `params`
 * are sent along with the widget's type and settings. `forProjectConfig` is
 * set when the settings will be kept in project config, so the settings UI
 * only offers what works there.
 */
export type WidgetPreview = {
  url: string;
  params: Record<string, unknown>;
  forProjectConfig?: boolean;
};

/** An item in an `EntryList`. */
export type EntryListItem = {
  id: number;
  /** The entry's edit URL, which its title links to and its thumbnail opens in a slideout. */
  url: string | null;
  title: string;
  /** The entry's thumbnail markup, such as its `getThumbHtml()`. */
  thumbHtml?: string | null;
};

/** A person in an `AvatarStack`. */
export type AvatarStackPerson = {
  id?: number | string | null;
  /** Shown in the avatar's tooltip, and read by screen readers. */
  name: string;
  /** The `<craft-avatar>` attributes that show a user, such as their `getAvatar()`. Takes precedence over `thumbHtml`. */
  avatar?: UserAvatarData | null;
  /** The avatar's thumbnail markup, such as an element's `getThumbHtml()`. */
  thumbHtml?: string | null;
};
