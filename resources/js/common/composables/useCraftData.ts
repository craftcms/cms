import {computed, type Ref} from 'vue';
import {toRefs} from '@vueuse/core';
import {usePage} from '@inertiajs/vue3';
import type {CanaryUpdatePageData} from '@/modules/canary/auto-update';
import type {BreadcrumbItem, UserAvatarData} from '@/common/types';
import type {CreatableSection} from '@/modules/elements/composables/useCreatableEntryTypes';

export interface CpUser {
  username: string | null;
  email: string | null;
  id: number | null;
  thumbHtml: string | null;
  /** The `<craft-avatar>` attributes that show the user, at the account menu’s 40px size. */
  avatar: UserAvatarData;
  /** Whether `thumbHtml` comes from the user field layout’s thumb sources but isn’t an image, so it should be shown instead of the avatar. */
  customThumb: boolean;
  /** The two `--color-{name}-500` palette colors of the user’s default photo’s gradient. */
  photoColors: [string, string];
  name: string | null;
  admin: boolean;
  /** The "Use shapes to represent statuses" accessibility preference. */
  useShapes: boolean;
  /** The "Underline links" accessibility preference. */
  underlineLinks: boolean;
  /** Whether the user can use the AI assistant, and it can run. */
  aiAssistant: boolean;
  /** The account screen for the user’s own AI guidance, while they can use the assistant. */
  personalGuidanceUrl: string | null;
  /** The AI Guidance & Skills utility’s Guidance page, if the user can use it. */
  aiGuidanceUrl: string | null;
  /** The same utility’s Skills page, if the user can use it. */
  aiSkillsUrl: string | null;
  /** Whether the user's account has a Permissions screen. */
  showPermissions: boolean;
  /** Whether the user's account has a Tokens screen. */
  showTokens: boolean;
  /** Whether the browser has pushed its element index view states this session. */
  elementIndexViewStatesSynced: boolean;
}

export interface CraftData {
  /** The control panel theme: the user's preference, or `system`. */
  theme: 'light' | 'dark' | 'system';
  csrfTokenValue: string | null;
  csrfTokenName: string | null;
  system: {
    name: string;
    /** The control panel icon's decorative HTML: an inline SVG or an `<img>`. */
    icon: string | null;
    /** The sign-in screens' logo's decorative HTML: an inline SVG or an `<img>`. */
    logo: string | null;
  };
  app: {
    version: string;
    /**
     * The Craft CMS Canary version.
     *
     * @internal
     */
    canaryVersion: string;
    /**
     * Craft CMS Canary's updates, for admins while auto-updates are on.
     *
     * @internal
     */
    canaryUpdate: CanaryUpdatePageData | null;
    edition: {
      name: 'Solo' | 'Team' | 'Pro' | 'Enterprise';
      handle: 'solo' | 'team' | 'pro' | 'enterprise';
      value: 0 | 1 | 2 | 3;
    };
    /**
     * Whether the “About Craft CMS” view has updates or trials to act on, as
     * far as Craft knows without checking.
     */
    needsAttention: boolean;
  };
  site: {
    id: number;
    name: string;
    handle: string;
    url: string;
  } | null;
  readOnly: boolean;
  maintenanceMode: boolean;
  devMode: boolean;
  allowAdminChanges: boolean;
  currentUser: CpUser | null;
  general: {
    allowUpdates: boolean;
    cpTrigger: string | null;
    actionTrigger: string | null;
    csrfTokenName: string | null;
    useEmailAsUsername: boolean;
    rememberedUserSessionDuration: number;
    defaultCpLocale: string;
    notifications: CraftCms.Cms.Cp.Data.NotificationData[];
    creatableSections: CreatableSection[];
  };
  nav: CraftCms.Cms.Cp.Data.NavItem[];
  /**
   * The site switcher that leads the breadcrumbs, or null when there's only
   * one site to work in. Carries no href — see `withNavCrumbMenus()`.
   *
   * Typed as the crumb it becomes rather than the `ActionItem` the server
   * builds it from, the same way `crumbs` is.
   */
  siteCrumb: BreadcrumbItem | null;
  /**
   * Badge counts by nav item id, kept apart from `nav` because they change
   * without the tree's shape changing — `nav` is sent once and held, these
   * come with every response.
   */
  navBadges: Record<string, number>;
  /** The CP language's writing direction. */
  orientation: 'ltr' | 'rtl';
  actionUrl: string;
  cpUrl: string;
  baseApiUrl: string;
}

function getUrl(baseUrl: string, path: string) {
  const url = new URL(baseUrl);
  const cleanPath = path.startsWith('/') ? path.slice(1) : path;
  url.pathname = `${url.pathname}/${cleanPath}`;
  return url.toString();
}

/**
 * @TODO move to NPM package
 */
export function useHelpers() {
  const {actionUrl, cpUrl, baseApiUrl} = useCraftData();

  return {
    // @TODO move to NPM package
    getActionUrl(action: string) {
      return getUrl(actionUrl.value, action);
    },
    // @TODO move to NPM package
    getCpUrl(action: string) {
      return `${cpUrl.value}${action}`;
    },
    getApiUrl(path: string) {
      return getUrl(baseApiUrl.value, path);
    },
  };
}

/**
 * Points the site crumb's links at the given page URL, keeping each link's
 * `site` param.
 *
 * The server builds the links from the query of the request that sent the
 * crumb. Partial reloads such as an element index's search, sort or paging
 * change the URL without sending the crumb again, so its links would bring
 * back the old query.
 */
function withSiteCrumbUrl<T>(item: T, pageUrl: string): T {
  const {href, items} = item as {href?: unknown; items?: unknown};
  const updated = {...item} as Record<string, unknown>;

  if (Array.isArray(items)) {
    updated.items = items.map((child) => withSiteCrumbUrl(child, pageUrl));
  }

  if (typeof href === 'string' && href !== '') {
    const linked = new URL(href, window.location.origin);
    const url = new URL(pageUrl, linked);
    url.searchParams.delete('fresh');

    const site = linked.searchParams.get('site');
    if (site !== null) {
      url.searchParams.set('site', site);
    }

    updated.href = url.href;
  }

  return updated as T;
}

export default function useCraftData(): {
  [Key in keyof CraftData]-?: Readonly<Ref<CraftData[Key]>>;
} {
  const page = usePage<{
    craft: CraftData;
  }>();

  return toRefs(
    computed(() => {
      const craft = page.props.craft;

      return craft?.siteCrumb
        ? {...craft, siteCrumb: withSiteCrumbUrl(craft.siteCrumb, page.url)}
        : craft;
    })
  );
}
