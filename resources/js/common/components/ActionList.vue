<script setup lang="ts">
  /**
   * Renders a list of `ActionItem` descriptors as real controls.
   *
   * One set of descriptors, three presentations: buttons where there's room
   * for them, menu items where there isn't, and nav items when the same list
   * is the navigation.
   *
   * `craft-button` and `craft-action-item` each take the declarative `action`
   * / `feedback` primitives, so an action behaves the same either way and only
   * its rendering changes. `craft-nav-item` doesn't take them at all, so a nav
   * descriptor carrying one does nothing — they're left off there rather than
   * passed and ignored.
   *
   * The nav presentation is the one that nests: it draws `subnav` recursively,
   * where the flat presentations ignore it. That's the whole reason the
   * descriptor carries children — so a nav and the menu standing in for it are
   * the same description, not two that drifted.
   *
   * This is deliberately not `ActionMenu`, which owns a whole menu. This
   * renders items a caller places itself — `ActionMenu` uses it for the items
   * inside its own `content` slot.
   */
  import {config, router} from '@inertiajs/vue3';
  import {computed, type Component} from 'vue';
  import {t} from '@craftcms/ui/utilities/translate';
  import {attrs as serverAttributes} from '@craftcms/ui/utilities/attrs';
  import type {BaseAction} from '@craftcms/ui';
  import CpLink from '@/common/components/CpLink.vue';
  import {useNavItemActions} from '@/common/composables/useNavItemActions';
  import type {
    ActionItem,
    ActionItemBadge,
    ActionItemButton,
    ActionItemGroup,
    ActionItemLink,
    ActionItems,
    ActionItemSubmenu,
  } from '@/common/types';

  /** One descriptor flattened to what the elements are actually given. */
  interface RenderedAction {
    /**
     * The descriptor's `id`, else its kind and link or label, numbered when
     * repeated — so an item keeps its element when items before it change.
     */
    key: string;
    kind: 'hr' | 'heading' | 'display' | 'submenu' | 'link' | 'button';
    is?: Component;
    /** A submenu's items. */
    items?: ActionItems;
    hidden?: boolean;
    disabled?: boolean;
    href?: string;
    external?: boolean;
    label?: string;
    iconSvg?: string;
    status?: string;
    badge?: ActionItemBadge;
    onClick?: (event: Event) => void;
    /**
     * Everything optional, with the unset keys left out entirely. Binding an
     * `undefined` would overwrite the element's own default rather than leave
     * it alone: Vue assigns it as a property, and Lit reflects the result — so
     * an unset `variant` would land as `variant=""` instead of `neutral`.
     *
     * `.`-prefixed keys are set as DOM properties, which `action`, `feedback`
     * and `shortcut` need since they're objects rather than strings, and
     * `checked` and `disabled` since Lit reads a `"false"` attribute as on.
     */
    attrs: Record<string, unknown>;
  }

  /** How long a nav item's page, fetched while it's pointed at, is kept. */
  const NAV_PREFETCH_CACHE_FOR = '5s';

  const {
    actions = [],
    as = 'craft-button',
    size,
    mode = 'trail',
    iconOnly = false,
  } = defineProps<{
    actions?: ActionItems;
    /** The element each action renders as. */
    as?: 'craft-button' | 'craft-action-item' | 'craft-nav-item';
    /** Passed to `craft-button`; menu items take their size from the menu. */
    size?: 'small' | 'medium' | 'large';
    /**
     * Nav only. Flyouts and indentation do different jobs: a flyout is for
     * *getting* somewhere, indentation is for *being* somewhere. `trail`
     * expands the branch you're in and flyouts the rest; `flyout` and `inline`
     * force one or the other.
     */
    mode?: 'trail' | 'flyout' | 'inline';
    /** Nav only. Collapsed to a rail: labels become tooltips, all flyout. */
    iconOnly?: boolean;
  }>();

  defineSlots<{
    /**
     * Added to a nav item's row, beside its link. Give it `slot="actions"`.
     * Passed on to nested items too.
     */
    'item-actions'?(props: {
      action: ActionItemGroup | ActionItemButton | ActionItemLink;
    }): unknown;
  }>();

  const isNav = computed(() => as === 'craft-nav-item');

  function defined(attrs: Record<string, unknown>): Record<string, unknown> {
    return Object.fromEntries(
      Object.entries(attrs).filter(([, value]) => value !== undefined)
    );
  }

  /**
   * Whether this list is a choice rather than a set of commands. The checkmark
   * gutter goes on every item once any of them claims to be current, so the
   * labels line up instead of the selected one sitting alone in its own
   * indent.
   */
  const selectable = computed(() =>
    actions
      .flatMap((action) => (action.type === 'group' ? action.items : [action]))
      .some((action) => 'selected' in action && action.selected != null)
  );

  /**
   * `hr` only means something in a list of menu items — between buttons it's a
   * stray rule — so it's dropped when rendering as buttons rather than asking
   * every caller to keep two lists.
   */
  const rendered = computed<Array<RenderedAction>>(() => {
    const seen = new Map<string, number>();

    return actions.flatMap(renderAction).map((action) => {
      const base = `${action.kind}:${String(action.attrs.id ?? action.href ?? action.label ?? '')}`;
      const count = seen.get(base) ?? 0;
      seen.set(base, count + 1);

      return {...action, key: count ? `${base}#${count}` : base};
    });
  });

  function renderAction(
    action: ActionItem
  ): Array<Omit<RenderedAction, 'key'>> {
    if (action.type === 'hr') {
      return as === 'craft-action-item' ? [{kind: 'hr', attrs: {}}] : [];
    }

    if (action.type === 'display') {
      return [{kind: 'display', is: action.is, attrs: {}}];
    }

    if (action.type === 'group') {
      // The heading and its items come back as siblings rather than nested in
      // a container: a menu's roving focus and search filter walk the item
      // list, and a wrapper would hide the grouped items from both.
      return [
        ...(action.heading && as === 'craft-action-item'
          ? [{kind: 'heading' as const, label: action.heading, attrs: {}}]
          : []),
        ...action.items.flatMap(renderAction),
      ];
    }

    if (action.type === 'submenu') {
      return renderSubmenu(action);
    }

    return renderControl(action);
  }

  /**
   * Whether a submenu's items can be listed in its place, outside a menu. A
   * hidden or disabled one's can't: there's no item left to show it's
   * unavailable, and a link can't be drawn disabled.
   */
  function isAvailable(action: ActionItemSubmenu): boolean {
    return !action.hidden && !action.disabled;
  }

  /**
   * A menu opens the items beside it; anywhere else they're listed in its
   * place, as there's nothing to open them from.
   */
  function renderSubmenu(
    action: ActionItemSubmenu
  ): Array<Omit<RenderedAction, 'key'>> {
    if (as !== 'craft-action-item') {
      return isAvailable(action) ? action.items.flatMap(renderAction) : [];
    }

    return [
      {
        kind: 'submenu',
        label: action.label,
        items: action.items,
        hidden: action.hidden,
        disabled: action.disabled,
        attrs: defined({
          id: action.id,
          icon: action.icon,
          'icon-color': action.iconColor,
          'data-keywords': action.keywords,
        }),
      },
    ];
  }

  /**
   * Names the dialog that asks an action's `confirm` question after the item
   * that runs it, such as “Delete draft”, unless the action names it already.
   */
  function namedConfirm(
    action: BaseAction | undefined,
    label: string
  ): BaseAction | undefined {
    if (
      !action ||
      !('confirm' in action) ||
      typeof action.confirm !== 'string' ||
      !action.confirm
    ) {
      return action;
    }

    return {...action, confirm: {message: action.confirm, label}};
  }

  function renderControl(
    action: ActionItemButton | ActionItemLink
  ): Array<Omit<RenderedAction, 'key'>> {
    const isItem = as === 'craft-action-item';
    const marks = isItem && selectable.value;
    const attrs = defined({
      icon: action.icon,
      hidden: action.hidden || undefined,
      // `craft-action-item` draws the checkmark gutter for its `checkbox`
      // type only; the others have no such notion.
      type: marks ? 'checkbox' : undefined,
      '.checked': marks ? Boolean(action.selected) : undefined,
      variant: action.variant,
      'icon-color': action.iconColor,
      '.action': namedConfirm(action.action, action.label),
      '.feedback': action.feedback,
      // Menu affordances; neither of the others renders them.
      '.shortcut': isItem ? action.shortcut : undefined,
      'data-keywords': isItem ? action.keywords : undefined,
      id: action.id,
      ...serverAttributes(action.attributes),
      ...action.attrs,
    });

    // A bare `href` makes it a link even without `type: 'link'`.
    const link = action as Partial<ActionItemLink>;
    if (action.type === 'link' || link.href) {
      return [
        {
          kind: 'link',
          href: link.href,
          // A link that opens elsewhere isn't an Inertia visit, which would
          // take over this tab instead.
          external: link.external || Boolean(link.target),
          label: action.label,
          iconSvg: isItem ? action.iconSvg : undefined,
          status: isItem ? action.status : undefined,
          badge: isItem ? action.badge : undefined,
          onClick: action.onClick,
          attrs: defined({...attrs, target: link.target, size}),
        },
      ];
    }

    return [
      {
        kind: 'button',
        label: action.label,
        iconSvg: isItem ? action.iconSvg : undefined,
        status: isItem ? action.status : undefined,
        badge: isItem ? action.badge : undefined,
        onClick: action.onClick,
        attrs: defined({
          ...attrs,
          '.disabled': action.disabled,
          size: isItem ? undefined : size,
        }),
      },
    ];
  }

  // ---------------------------------------------------------------------------
  // Nav presentation
  // ---------------------------------------------------------------------------

  type NavItem = ActionItemGroup | ActionItemButton | ActionItemLink;

  /** `items` with each submenu, at any depth, replaced by its items. */
  function withoutSubmenus(items: ActionItems): ActionItems {
    return items.flatMap((action) =>
      action.type !== 'submenu'
        ? [action]
        : isAvailable(action)
          ? withoutSubmenus(action.items)
          : []
    );
  }

  /**
   * The nav draws every descriptor that stands for somewhere in the tree. A
   * submenu stands for nowhere itself, so its items take its place.
   */
  const navActions = computed<Array<NavItem>>(() =>
    withoutSubmenus(actions).filter(
      (action): action is NavItem =>
        action.type !== 'hr' &&
        action.type !== 'display' &&
        action.type !== 'submenu'
    )
  );

  /**
   * A group keeps its children in `items`; anything else keeps them in
   * `subnav`. Two keys for the same idea, because a group is a heading over a
   * run of siblings while a subnav hangs off the thing above it.
   */
  function childrenOf(action: NavItem): ActionItems {
    // Flattened like the top level, so a selected item in a submenu still
    // puts its branch on the trail.
    return withoutSubmenus(
      action.type === 'group' ? action.items : (action.subnav ?? [])
    );
  }

  function isGroup(action: NavItem): boolean {
    return action.type === 'group';
  }

  function labelOf(action: NavItem): string {
    return action.type === 'group' ? (action.heading ?? '') : action.label;
  }

  function hrefOf(action: NavItem): string | undefined {
    return action.type === 'link' ? action.href : undefined;
  }

  function isSelected(action: NavItem): boolean {
    return action.type !== 'group' && Boolean(action.selected);
  }

  /**
   * Whether this is the page you're on rather than an ancestor of it.
   * Selection marks the whole trail, so the page is the selected item with
   * nothing selected beneath it, unless the item says it's only on the trail.
   */
  function isCurrent(action: NavItem): boolean {
    if (action.type !== 'group' && action.current === false) {
      return false;
    }

    return (
      isSelected(action) &&
      !childrenOf(action).some(
        (child) =>
          child.type !== 'hr' &&
          child.type !== 'display' &&
          onTrail(child as NavItem)
      )
    );
  }

  /** Whether the selection is this item or anywhere beneath it. */
  function onTrail(action: NavItem): boolean {
    return (
      isSelected(action) ||
      childrenOf(action).some(
        (child) =>
          child.type !== 'hr' &&
          child.type !== 'display' &&
          onTrail(child as NavItem)
      )
    );
  }

  /**
   * Where a branch keeps its children: indented in place, or in a flyout.
   *
   * A group is a heading over a run of siblings, so it always indents. Past
   * that it's the mode's call — `trail` indents the branch you're in and flies
   * the rest out, which needs the room a docked sidebar has. Collapsed to a
   * rail there's no room to indent into, so every branch flies out — the one
   * you're in included.
   */
  function subnavDisplay(action: NavItem): 'inline' | 'flyout' {
    if (isGroup(action) || mode === 'inline') {
      return 'inline';
    }

    return mode === 'trail' && !iconOnly && onTrail(action)
      ? 'inline'
      : 'flyout';
  }

  /**
   * Whether a branch starts open — only the one you're in does, whatever the
   * mode. Deliberately separate from where it renders: `inline` makes every
   * branch expandable, not expanded, or a floating nav would open as the whole
   * tree at once.
   *
   * A flyout has no toggle, so this is ignored there; `craft-nav-item` re-reads
   * it when it changes, which is what lets the open branch follow the selection
   * across an Inertia visit.
   */
  function initialState(action: NavItem): 'open' | 'closed' {
    return isGroup(action) || onTrail(action) ? 'open' : 'closed';
  }

  /**
   * An item that brought its own SVG rather than naming an icon — a plugin's
   * `icon.svg`. It goes in the same slot the named icon would fill.
   */
  function iconSvgOf(action: NavItem): string | undefined {
    return action.type === 'group' ? undefined : action.iconSvg;
  }

  /** A status dot, filling the same slot an icon would. */
  function statusOf(action: NavItem): string | undefined {
    return action.type === 'group' ? undefined : action.status;
  }

  function countOf(action: NavItem): number | undefined {
    return action.type === 'group' ? undefined : action.count;
  }

  function countLabelOf(action: NavItem): string {
    if (action.type === 'group') {
      return '';
    }

    return (
      action.countLabel ??
      t('{num, number} {num, plural, =1{item} other{items}}', {
        num: action.count,
      })
    );
  }

  const actionsLentTo = useNavItemActions();

  /**
   * Whatever the page you're on has lent this item — the gear that opens
   * Customize Sources, on an index. Branches only: a gear belongs beside the
   * chevron, and the leaf that shares its branch's href hasn't got one.
   */
  function lentActions(action: NavItem): Array<ActionItemButton> {
    return childrenOf(action).length ? actionsLentTo(hrefOf(action)) : [];
  }

  /**
   * Whether the descriptor owns its own click.
   *
   * `CpLink` takes its props from Inertia's `Link`, which declares `onClick` —
   * so a handler passed through it is swallowed as a prop rather than reaching
   * the DOM. An element index's sources arrive this way: a real href, so the
   * item is a focusable anchor, but selecting one is a partial visit that
   * keeps the list's scroll and state rather than a navigation.
   */
  function ownsClick(action: NavItem): boolean {
    return action.type === 'link' && Boolean(action.onClick);
  }

  /**
   * What a nav item renders as.
   *
   * Straight to the element when there's nothing for `CpLink` to do: a group
   * heads its children rather than being somewhere to follow, and a descriptor
   * that owns its click handles its own navigation. Everything else goes
   * through `CpLink`, which turns the href into an Inertia visit.
   */
  function navIs(action: NavItem): Component | string {
    return !hrefOf(action) || ownsClick(action) ? 'craft-nav-item' : CpLink;
  }

  /**
   * Everything the item is given, so the two cases differ in their bindings
   * rather than in a second copy of the markup — the label, the icon and the
   * recursive subnav are the same either way, and were drifting apart.
   */
  function navBindings(action: NavItem): Record<string, unknown> {
    const shared = {
      ...navAttrs(action),
      href: hrefOf(action),
      '.active': isSelected(action),
      '.current': isCurrent(action),
      '.indicator': action.type !== 'group' && Boolean(action.indicator),
    };

    if (navIs(action) === 'craft-nav-item') {
      return shared;
    }

    const external = action.type === 'link' && Boolean(action.external);

    return {
      ...shared,
      as: 'craft-nav-item',
      '.external': external,
      inertia: !external,
      // Fetched on press, as other links are, and kept only briefly: long
      // enough to cover the wait for the click, not so long that the page
      // could be out of date when it's shown.
      prefetch: 'click',
      cacheFor: NAV_PREFETCH_CACHE_FOR,
      ...(shared.href && !external ? hoverPrefetchHandlers(shared.href) : {}),
    };
  }

  let hoverPrefetch: ReturnType<typeof setTimeout> | undefined;

  /**
   * Pointing at a nav item says where you're going well before the click, so
   * the page is fetched then, and is usually there by the time you click.
   *
   * Inertia's `Link` can't do this alongside fetching on press: given both
   * modes, it drops the press, so a click quicker than the hover delay waited
   * for the click to fetch, then fetched the page a second time once the delay
   * ran out. This fetches the page the same way `Link` does, so whichever
   * starts first, the other and the click's visit reuse it.
   */
  function hoverPrefetchHandlers(href: string): Record<string, unknown> {
    const cancel = () => clearTimeout(hoverPrefetch);

    return {
      onMouseenter: () => {
        cancel();
        hoverPrefetch = setTimeout(
          () =>
            router.prefetch(
              href,
              {method: 'get'},
              {cacheFor: NAV_PREFETCH_CACHE_FOR}
            ),
          config.get('prefetch.hoverDelay')
        );
      },
      onMouseleave: cancel,
      // The press fetches it now; `Link` keeps `mousedown` to itself.
      onPointerdown: cancel,
    };
  }

  /**
   * Handlers ride in with the attributes rather than as `@click`, because a
   * template handler has to be a plain member expression: Vue compiles
   * anything else — a ternary picking between a function and `undefined`, say
   * — as an inline statement, so it evaluates the expression on click and
   * throws the function away.
   */
  function navAttrs(action: NavItem): Record<string, unknown> {
    if (action.type === 'group') {
      return defined({
        group: true,
        // Collapsed, a heading has no room for its name and becomes the rule
        // between the runs it separates — but only if it's told it's collapsed.
        'icon-only': iconOnly || undefined,
        'subnav-display': subnavDisplay(action),
        'initial-state': initialState(action),
      });
    }

    return defined({
      icon: action.icon,
      hidden: action.hidden || undefined,
      'icon-only': iconOnly || undefined,
      'subnav-display': subnavDisplay(action),
      'initial-state': initialState(action),
      onClick: action.onClick,
      onMousedown: action.onMousedown,
      ...action.attrs,
    });
  }
</script>

<template>
  <!-- The nav nests, so it's drawn recursively rather than flattened. -->
  <template v-if="isNav">
    <component
      :is="navIs(action)"
      v-for="(action, index) in navActions"
      :key="hrefOf(action) || labelOf(action) || index"
      v-bind="navBindings(action)"
    >
      <craft-icon
        v-if="iconSvgOf(action)"
        class="nav-icon"
        slot="icon"
        v-html="iconSvgOf(action)"
      ></craft-icon>
      <craft-indicator
        v-else-if="statusOf(action)"
        slot="icon"
        :fill="statusOf(action)"
      ></craft-indicator>

      {{ labelOf(action) }}

      <craft-badge-indicator
        v-if="countOf(action)"
        slot="actions"
        variant="inverse"
        :badge-count="countOf(action)"
        :max.prop="Infinity"
        :alt-text="countLabelOf(action)"
      ></craft-badge-indicator>

      <craft-button
        v-for="lent in lentActions(action)"
        :key="lent.label"
        slot="actions"
        type="button"
        size="small"
        :icon="lent.icon"
        variant="plain"
        :aria-label="lent.label"
        @click="lent.onClick"
      ></craft-button>

      <!-- Whatever the caller adds to the row; give it `slot="actions"`. -->
      <slot name="item-actions" :action="action"></slot>

      <craft-nav-list v-if="childrenOf(action).length" slot="subnav">
        <ActionList
          :actions="childrenOf(action)"
          as="craft-nav-item"
          :mode="iconOnly ? 'flyout' : mode"
          :icon-only="iconOnly && subnavDisplay(action) === 'inline'"
        >
          <template
            v-if="$slots['item-actions']"
            #item-actions="{action: child}"
          >
            <slot name="item-actions" :action="child"></slot>
          </template>
        </ActionList>
      </craft-nav-list>
    </component>
  </template>

  <template v-else>
    <template v-for="action in rendered" :key="action.key">
      <hr v-if="action.kind === 'hr'" class="action-list__separator" />

      <!-- `role="presentation"`: it labels its items visually but must never
      take focus or be matched by the menu's item selector. -->
      <div
        v-else-if="action.kind === 'heading'"
        :class="{
          'action-list__heading': true,
          'action-list__heading--marked': selectable,
        }"
        role="presentation"
      >
        {{ action.label }}
      </div>

      <component v-else-if="action.kind === 'display'" :is="action.is" />

      <!-- The submenu takes its invoker and content as slots, which it leaves
      where they are, so Vue keeps patching both. -->
      <craft-action-menu
        v-else-if="action.kind === 'submenu'"
        submenu
        :hidden="action.hidden || undefined"
        .disabled="action.disabled ?? false"
      >
        <craft-action-item slot="invoker" v-bind="action.attrs">
          {{ action.label }}
        </craft-action-item>
        <div slot="content">
          <ActionList :actions="action.items" as="craft-action-item" />
        </div>
      </craft-action-menu>

      <!-- Routed through `CpLink` so a link action is an Inertia visit, unless
      the descriptor owns its click (see `ownsClick`). The element keeps its
      `href`, so the anchor in its shadow root still gives real link semantics;
      `CpLink` adds the handler on the host that cancels the navigation in
      favor of a visit. -->
      <component
        v-else-if="action.kind === 'link' && action.onClick"
        v-bind="action.attrs"
        :is="as"
        :href="action.href"
        @click="action.onClick"
      >
        <craft-icon
          v-if="action.iconSvg"
          slot="icon"
          v-html="action.iconSvg"
        ></craft-icon>
        <craft-indicator
          v-else-if="action.status"
          slot="icon"
          :fill="action.status"
        ></craft-indicator>
        {{ action.label }}
        <craft-badge
          v-if="action.badge"
          class="action-list__badge"
          :fill="action.badge.fill ?? 'gray'"
          size="small"
        >
          <craft-icon
            v-if="action.badge.icon"
            :name="action.badge.icon"
            slot="prefix"
          ></craft-icon>
          {{ action.badge.label }}
        </craft-badge>
      </component>

      <CpLink
        v-else-if="action.kind === 'link'"
        v-bind="action.attrs"
        :as="as"
        :href="action.href!"
        :inertia="!action.external"
      >
        <craft-icon
          v-if="action.iconSvg"
          slot="icon"
          v-html="action.iconSvg"
        ></craft-icon>
        <craft-indicator
          v-else-if="action.status"
          slot="icon"
          :fill="action.status"
        ></craft-indicator>
        {{ action.label }}
        <craft-badge
          v-if="action.badge"
          class="action-list__badge"
          :fill="action.badge.fill ?? 'gray'"
          size="small"
        >
          <craft-icon
            v-if="action.badge.icon"
            :name="action.badge.icon"
            slot="prefix"
          ></craft-icon>
          {{ action.badge.label }}
        </craft-badge>
      </CpLink>

      <component
        v-else
        type="button"
        v-bind="action.attrs"
        :is="as"
        @click="action.onClick"
      >
        <craft-icon
          v-if="action.iconSvg"
          slot="icon"
          v-html="action.iconSvg"
        ></craft-icon>
        <craft-indicator
          v-else-if="action.status"
          slot="icon"
          :fill="action.status"
        ></craft-indicator>
        {{ action.label }}
        <craft-badge
          v-if="action.badge"
          class="action-list__badge"
          :fill="action.badge.fill ?? 'gray'"
          size="small"
        >
          <craft-icon
            v-if="action.badge.icon"
            :name="action.badge.icon"
            slot="prefix"
          ></craft-icon>
          {{ action.badge.label }}
        </craft-badge>
      </component>
    </template>
  </template>
</template>

<style scoped lang="css">
  /* Beside the label it's about, rather than across at the item's far end. */
  .action-list__badge {
    margin-inline-start: var(--c-spacing-xs);
    vertical-align: middle;
  }

  /* Matching what `craft-action-menu` applies inline to the separators in a
     menu, for the lists that aren't in one. */
  .action-list__separator {
    margin-block: calc(var(--c-spacing-sm) - var(--c-spacing-xs));
    margin-inline: 0;
    border: 0;
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }

  /* Matching what `craft-action-menu` applies to the headings it generates
     itself, which it has to set inline for the same reason: the shadow
     `::slotted()` rule can't reach inside the slotted content. */
  .action-list__heading {
    padding-block: var(--c-spacing-xs);
    /* Starts where the items' labels do: past their 1px border, inline
       padding, and the label's own margin. */
    padding-inline: calc(var(--c-spacing-sm) * 2 + 1px) var(--c-spacing-md);
    font-size: var(--c-text-sm);
    font-weight: bold;
  }

  /* Set off from the items above it, as the global nav's group headings are.
     Keyed on a preceding item rather than :first-child, since a searchable
     menu prepends its search input. */
  craft-action-item ~ .action-list__heading,
  craft-action-menu ~ .action-list__heading {
    margin-block-start: var(--c-spacing-md);
  }

  /* Past the checkmark column too, when the items have one. It's 1lh wide at
     the items' font size rather than the heading's smaller one, so the spacer
     takes theirs. */
  .action-list__heading--marked::before {
    content: '';
    display: inline-block;
    font-size: var(--c-text-base);
    inline-size: 1lh;
  }
</style>
