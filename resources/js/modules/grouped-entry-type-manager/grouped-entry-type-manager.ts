import {
  Base,
  closestRegistered,
  nearestSibling,
  type GarnishBaseSettings,
} from '@craftcms/garnish';
import {create} from '@craftcms/ui/utilities/create';
import {promptInDialog} from '@/common/utils/prompt-dialog';
import {isRtl} from '@/common/craft/direction';
import {toHtmlElement} from '@craftcms/garnish/compat';
import type {ReorderDirection} from '@craftcms/ui';
import {html, render, type TemplateResult} from 'lit';
import {unsafeHTML} from 'lit/directives/unsafe-html.js';
import type {
  CraftComponentSelect,
  DefineChipActionsEventDetail,
} from '@/modules/component-select';
import {editEntryTypeOverrides} from './entry-type-override-settings';
import {groupedEntryTypeManagerData} from './support';
import {namespaceId, namespaceInputName} from '@/common/craft/namespace';
import {t} from '@craftcms/ui/utilities/translate';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {SortableList} from '@/common/utils/sortable-list';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';

declare const Craft: any;
/** `$defaultColumnsContainer` is accepted as a jQuery alias. */
export interface GroupedEntryTypeManagerSettings extends GarnishBaseSettings {
  /** Applied to cloned select ids and the default-columns inputs. */
  namespace?: string | null;
  /** Select markup for new groups, with `TEMP_ID` placeholder ids. */
  entryTypeSelectHtml?: string | null;
  /** May be a resolver, since it can be parsed after the manager boots. */
  defaultColumnsContainer?: Element | (() => Element | null) | null;
  /** Whether chips can override the entry type for this field. */
  allowOverrides?: boolean;
}

/** Re-booting replaces each group's entry. */
const groupData = new WeakMap<Element, Group>();

const chipActionsAttached = new WeakSet<Element>();

const GROUP_SELECTOR = 'li.entry-type-group';

/**
 * An empty last item in each chip list, so a chip can be dropped at the end
 * of a group, even an empty one.
 */
const CABOOSE_CLASS = 'entry-type-group--caboose';

/**
 * Render a template into a fresh fragment. Lit keeps one render per container,
 * so rendering straight into a shared parent would replace earlier output.
 */
function renderFragment(template: TemplateResult): DocumentFragment {
  const fragment = document.createDocumentFragment();
  render(template, fragment);
  return fragment;
}

function siblingGroup(
  group: HTMLElement,
  direction: 'previous' | 'next'
): HTMLElement | null {
  return nearestSibling(group, GROUP_SELECTOR, direction);
}

function managerFor(el: Element): GroupedEntryTypeManager | null {
  return closestRegistered(el, groupedEntryTypeManagerData);
}

/** Reads the attribute, since chips can be wired before the manager boots. */
function overridesAllowed(chip: HTMLElement): boolean {
  const el = chip.closest<HTMLElement>('craft-entry-type-manager');
  if (el) {
    return el.hasAttribute('allow-overrides');
  }
  return !!managerFor(chip)?.settings.allowOverrides;
}

function setChipGroupValue(chip: HTMLElement, name: string): void {
  const input = chip.querySelector('input');
  if (!input) {
    return;
  }
  try {
    const value = JSON.parse(input.value);
    value.group = name;
    input.value = JSON.stringify(value);
  } catch {
    // Not a JSON value; leave it alone.
  }
}

/** Stateless, so it works before the manager boots and survives a re-boot. */
function handleDefineChipActions(
  ev: CustomEvent<DefineChipActionsEventDetail>
): void {
  const {chip, actions} = ev.detail;
  const group = chip.closest<HTMLElement>('li.entry-type-group');
  if (!group) {
    return;
  }

  if (overridesAllowed(chip)) {
    // The built-in edit action changes the shared entry type; overrides apply
    // to this field only.
    chip.querySelector('[data-edit-action]')?.setAttribute('hidden', '');
    actions.push({
      icon: 'gear',
      label: t('Settings'),
      onActivate: () => void editEntryTypeOverrides(chip),
    });
  }

  const ltr = !isRtl();

  actions.push(
    {
      icon: ltr ? 'arrow-left' : 'arrow-right',
      label: t('Move to previous group'),
      onActivate: () => managerFor(chip)?.moveChipToGroup(chip, 'previous'),
      attributes: {
        'data-move-to-previous-group': true,
        hidden: !siblingGroup(group, 'previous') || null,
      },
    },
    {
      icon: ltr ? 'arrow-right' : 'arrow-left',
      label: t('Move to next group'),
      onActivate: () => managerFor(chip)?.moveChipToGroup(chip, 'next'),
      attributes: {
        'data-move-to-next-group': true,
        hidden: !siblingGroup(group, 'next') || null,
      },
    }
  );
}

/** Called before the manager boots, so chips wired early get move actions. */
export function attachChipMoveActions(container: Element): void {
  if (chipActionsAttached.has(container)) {
    return;
  }
  chipActionsAttached.add(container);
  // SAFETY: This named handler implements EventListener's single Event parameter contract.
  container.addEventListener(
    'define-chip-actions',
    handleDefineChipActions as EventListener
  );
}

/**
 * Chip sorting is owned here rather than by each select, since a per-select
 * sorter can't drop into another group's list.
 */
export class GroupedEntryTypeManager extends Base<GroupedEntryTypeManagerSettings> {
  container: HTMLElement | null = null;
  override settings: GroupedEntryTypeManagerSettings = {};
  groupsList: HTMLUListElement | null = null;
  addGroupBtn: HTMLElement | null = null;
  groupSort: SortableList | null = null;
  chipSort: SortableList | null = null;

  constructor(container?: any, settings?: any) {
    super();
    if (new.target === GroupedEntryTypeManager) {
      this.init(container, settings);
    }
  }

  init(container: any, settings: any = {}): void {
    this.container = toHtmlElement(container);
    this.settings = {
      namespace: settings?.namespace ?? null,
      entryTypeSelectHtml: settings?.entryTypeSelectHtml ?? null,
      defaultColumnsContainer:
        settings?.defaultColumnsContainer ??
        toHtmlElement(settings?.$defaultColumnsContainer),
      allowOverrides: settings?.allowOverrides ?? false,
    };

    if (!this.container) {
      return;
    }

    this.groupsList = this.container.querySelector('ul.entry-type-groups');
    if (!this.groupsList) {
      return;
    }

    groupedEntryTypeManagerData.set(this.container, this);

    // The element attaches this earlier; needed for standalone construction.
    attachChipMoveActions(this.container);

    this.container.addEventListener('change', this.handleChange);
    this.container.addEventListener(
      'craft-reorder-start',
      this.handleChipReorderStart
    );

    this.initAddGroupBtn();
    this.initGroupSort();
    this.initChipSort();

    for (const el of this.groupEls()) {
      this.initGroup(el);
    }
    // After the groups have their reorder buttons, which are the handles.
    this.groupSort?.refresh();

    // Selected ids aren't complete until every select has booted. Booting
    // isn't an edit, so it mustn't mark the settings form as changed.
    this.whenSelectsReady(() => this.refresh(false));
  }

  /** Titlebar wiring stays in the DOM and resolves the live Group. */
  override destroy(): void {
    this.container?.removeEventListener('change', this.handleChange);
    this.container?.removeEventListener(
      'craft-reorder-start',
      this.handleChipReorderStart
    );
    this.addGroupBtn?.removeEventListener('click', this.handleAddGroupClick);

    this.groupSort?.destroy();
    this.groupSort = null;

    this.chipSort?.destroy();
    this.chipSort = null;

    if (this.container) {
      groupedEntryTypeManagerData.delete(this.container);
    }

    super.destroy();
  }

  initGroup(el: HTMLElement): Group {
    return new Group(this, el);
  }

  groupEls(): HTMLElement[] {
    if (!this.groupsList) {
      return [];
    }
    return Array.from(
      this.groupsList.querySelectorAll<HTMLElement>(
        ':scope > li.entry-type-group'
      )
    );
  }

  get groups(): Group[] {
    return this.groupEls()
      .map((el) => groupData.get(el))
      .filter((group): group is Group => group !== undefined);
  }

  selects(): CraftComponentSelect[] {
    return this.groups
      .map((group) => group.select)
      .filter((select): select is CraftComponentSelect => select !== null);
  }

  initAddGroupBtn(): void {
    if (!this.container) {
      return;
    }

    let btn = this.container.querySelector<HTMLElement>(
      ':scope > .add-group-btn'
    );
    if (!btn) {
      btn = renderFragment(html`
        <craft-button
          class="add-group-btn"
          type="button"
          icon="plus"
          variant="dashed"
          --command="add-group"
          >${t('Add Group')}</craft-button
        >
      `).querySelector<HTMLElement>('craft-button')!;
      this.container.append(btn);
    }
    // The button survives a re-boot, but destroy removed its listener.
    btn.addEventListener('click', this.handleAddGroupClick);
    this.addGroupBtn = btn;

    this.addGroupBtn.classList.toggle(
      'hidden',
      !this.settings.entryTypeSelectHtml
    );
  }

  handleAddGroupClick = (): void => {
    void this.addGroup();
  };

  /**
   * Group sorting, with a shadow placeholder rather than a line, as in the
   * field layout designer. Groups flow in a wrapping row.
   */
  initGroupSort(): void {
    if (this.groupSort || !this.groupsList) {
      return;
    }

    this.groupSort = new SortableList({
      list: this.groupsList,
      getItems: () => this.groupEls(),
      // Scoped so the chips' reorder buttons can't grab a whole group.
      handle:
        ':scope > .entry-type-group--titlebar > .entry-type-group--actions > craft-reorder-button',
      orientation: 'horizontal',
      indicator: 'shadow',
      getLabel: (el) => el.dataset.name ?? el.innerText.trim(),
      onSort: () => this.refresh(),
    });
  }

  /**
   * One sorter for the chips of every group, so a chip can be dragged, or
   * moved from the keyboard, into another group. Each group's caboose ends
   * its list.
   */
  initChipSort(): void {
    if (this.chipSort || !this.groupsList) {
      return;
    }

    this.chipSort = new SortableList({
      list: this.groupsList,
      getItems: () => this.chipItems(),
      handle: 'craft-reorder-button',
      getLabel: (li) =>
        li.querySelector<HTMLElement>(':scope > craft-chip')?.dataset.label ??
        li.innerText.trim(),
      lists: {
        isEnd: (li) => li.classList.contains(CABOOSE_CLASS),
        getLabel: (caboose) =>
          caboose.closest<HTMLElement>(GROUP_SELECTOR)?.dataset.name ?? '',
      },
      // Re-stamps the moved chips' group values.
      onSort: () => this.refresh(),
    });
  }

  /** Each group's chip `li`s, then its caboose, in document order. */
  chipItems(): HTMLElement[] {
    return this.groups.flatMap((group) => {
      const caboose = group.select?.querySelector<HTMLElement>(
        `:scope > ul > li.${CABOOSE_CLASS}`
      );
      if (!caboose) {
        return [];
      }

      const lis = group
        .chips()
        .map((chip) => chip.closest<HTMLElement>('li'))
        .filter((li): li is HTMLElement => li !== null);
      return [...lis, caboose];
    });
  }

  /** The Move action of a chip's reorder button. */
  handleChipReorderStart = (ev: Event): void => {
    const btn = ev.target;
    const li =
      btn instanceof HTMLElement
        ? btn.closest<HTMLElement>('craft-component-select > ul > li')
        : null;
    if (li) {
      this.chipSort?.startKeyboardMove(li, btn as CraftReorderButton);
    }
  };

  async addGroup(): Promise<void> {
    if (!this.groupsList || !this.settings.entryTypeSelectHtml) {
      return;
    }

    const name = await promptInDialog({
      label: t('New group'),
      inputLabel: t('Group Name'),
      submitLabel: t('Add'),
    });
    if (!name) {
      return;
    }

    // Each cloned select needs its own id in place of TEMP_ID.
    const namespace = this.settings.namespace ?? null;
    const tempId = namespaceId('TEMP_ID', namespace);
    const id = namespaceId(
      `entry-type-select-${Math.floor(Math.random() * 1000000)}`,
      namespace
    );
    const selectHtml = this.settings.entryTypeSelectHtml.replaceAll(tempId, id);

    const el = renderFragment(html`
      <li class="entry-type-group" data-name=${name}>
        <div class="entry-type-group--titlebar"><span>${name}</span></div>
        ${unsafeHTML(selectHtml)}
      </li>
    `).querySelector<HTMLElement>('li')!;

    this.groupsList.append(el);
    this.initGroup(el);
    this.groupSort?.refresh();

    // The new select can only sync once it has booted.
    this.whenSelectsReady(() => this.refresh());
  }

  moveChipToGroup(chip: HTMLElement, direction: 'previous' | 'next'): void {
    const li = chip.closest('li');
    const groupEl = chip.closest<HTMLElement>('li.entry-type-group');
    if (!li || !groupEl) {
      return;
    }

    const target = siblingGroup(groupEl, direction);
    const targetSelect = target ? groupData.get(target)?.select : null;
    if (!target || !targetSelect) {
      return;
    }

    targetSelect.adoptChip(li);
    setChipGroupValue(chip, target.dataset.name ?? '');
    this.refresh();
  }

  /** Ignores native `change` events, such as from the menu's search input. */
  handleChange = (ev: Event): void => {
    if (
      !(ev.target instanceof Element) ||
      !ev.target.matches('craft-component-select')
    ) {
      return;
    }
    this.refresh();
    void this.updateDefaultColumns();
  };

  /**
   * An entry type selected in any group is hidden from every Choose menu.
   *
   * @param announce Whether to fire a `change` event for the update.
   */
  refresh(announce = true): void {
    const groups = this.groups;
    groups.forEach((group, index) => group.refresh(index, groups.length));

    this.syncChipSort();

    // Toggled through the select so its Choose button visibility stays in sync.
    const selects = this.selects();
    const selected = new Set(
      selects.flatMap((select) => select.selectedIds.map(String))
    );
    for (const select of selects) {
      // Skip the chips' own action menu items.
      const options = Array.from(
        select.querySelectorAll<HTMLElement>('craft-action-item[data-id]')
      ).filter((option) => !option.closest('craft-chip'));
      for (const option of options) {
        const id = option.dataset.id ?? '';
        if (selected.has(id)) {
          select.hideOption(id);
        } else {
          select.showOption(id);
        }
      }
    }

    if (announce) {
      this.announceChange();
    }
  }

  /** Chip values are rewritten in place, which fires no event of its own. */
  announceChange(): void {
    this.container?.dispatchEvent(new Event('change', {bubbles: true}));
  }

  syncChipSort(): void {
    if (!this.chipSort) {
      return;
    }

    for (const group of this.groups) {
      const select = group.select;
      const list = select?.querySelector<HTMLElement>(':scope > ul');
      if (!select || !list) {
        continue;
      }

      // Also re-releases a select that re-booted its own sorter.
      select.releaseSort();
      this.ensureCaboose(list);
    }

    this.chipSort.refresh();
  }

  /** Kept last, since chips added from the Choose menu are appended. */
  ensureCaboose(list: HTMLElement): HTMLElement {
    let caboose = list.querySelector<HTMLElement>(
      `:scope > li.${CABOOSE_CLASS}`
    );
    caboose ??= renderFragment(
      html`<li class=${CABOOSE_CLASS} aria-hidden="true"></li>`
    ).querySelector<HTMLElement>('li')!;
    if (caboose !== list.lastElementChild) {
      list.append(caboose);
    }
    return caboose;
  }

  async updateDefaultColumns(): Promise<void> {
    const {defaultColumnsContainer} = this.settings;
    const container =
      defaultColumnsContainer instanceof Function
        ? defaultColumnsContainer()
        : (defaultColumnsContainer ?? null);
    if (!container) {
      return;
    }

    const values = Array.from(
      container.querySelectorAll<HTMLInputElement>('input:checked')
    ).map((input) => input.value);

    try {
      const {data} = await actionClient.post<{
        options: {value: string; label: string}[];
      }>('matrix/default-table-column-options', {
        entryTypeIds: this.selects().flatMap((select) => select.selectedIds),
      });
      // Checked columns first, in their current order
      const position = (value: string) => {
        const index = values.indexOf(value);
        return index === -1 ? values.length : index;
      };
      const options = data.options
        .map(({value, label}) => ({
          value: String(value),
          label,
          checked: values.includes(String(value)),
        }))
        .sort((a, b) => position(a.value) - position(b.value));

      container.replaceChildren(
        create('craft-checkbox-select', {
          name: namespaceInputName(
            'defaultTableColumns',
            this.settings.namespace ?? null
          ),
          sortable: true,
          presentation: 'add-menu',
          options,
          attrs: {class: 'cp-checkbox-select'},
        })
      );
    } catch {
      // The next membership change retries.
    }
  }

  /** Polls, since each select boots on its own schedule. */
  whenSelectsReady(callback: () => void): void {
    const poll = (): void => {
      if (!this.container?.isConnected) {
        return;
      }
      if (this.selects().some((select) => !select.initialized)) {
        requestAnimationFrame(poll);
        return;
      }
      callback();
    };
    poll();
  }
}

/**
 * Titlebar handlers resolve the live Group through `groupData`, so a re-booted
 * manager takes over the existing DOM.
 */
export class Group extends Base {
  manager: GroupedEntryTypeManager;
  container: HTMLElement;

  constructor(manager?: GroupedEntryTypeManager, container?: any) {
    super();
    // Also assigned in init; here so TS sees them as definitely assigned.
    this.manager = manager!;
    this.container = toHtmlElement(container)!;
    if (new.target === Group) {
      this.init(manager!, container);
    }
  }

  init(manager: GroupedEntryTypeManager, container: any): void {
    this.manager = manager;
    this.container = toHtmlElement(container)!;

    groupData.set(this.container, this);

    const titlebar = this.container.querySelector<HTMLElement>(
      ':scope > .entry-type-group--titlebar'
    );
    if (titlebar && !titlebar.querySelector('.entry-type-group--actions')) {
      titlebar.append(
        renderFragment(html`
          <div class="entry-type-group--actions">
            ${this.actionMenuTemplate()} ${this.reorderButtonTemplate()}
          </div>
        `)
      );
    }

    // Read the name at call time so renames are reflected.
    const select = this.select;
    if (select) {
      select.getInputValue = (id) => {
        const numeric = Number(id);
        return JSON.stringify({
          id: id !== '' && !Number.isNaN(numeric) ? numeric : id,
          group: this.container.dataset.name ?? '',
        });
      };
    }
  }

  get name(): string {
    return this.container.dataset.name ?? '';
  }

  get select(): CraftComponentSelect | null {
    return this.container.querySelector('craft-component-select');
  }

  chips(): HTMLElement[] {
    return this.select?.chips ?? [];
  }

  actionMenuTemplate(): TemplateResult {
    const container = this.container;

    // Items generated from `.actions` don't close the menu on click.
    const close = (ev: Event): void => {
      if (!(ev.target instanceof Element)) {
        return;
      }
      ev.target.dispatchEvent(new Event('close-overlay', {bubbles: true}));
    };

    return html`
      <craft-action-menu
        .actions=${[
          {
            icon: 'pencil',
            label: t('Rename'),
            onClick: (ev: Event) => {
              close(ev);
              void groupData.get(container)?.rename();
            },
          },
          {type: 'hr'},
          {
            icon: 'xmark',
            label: t('Remove'),
            variant: 'danger',
            onClick: (ev: Event) => {
              close(ev);
              groupData.get(container)?.remove();
            },
          },
        ]}
      ></craft-action-menu>
    `;
  }

  /** `position` and `disabled` are kept current by {@link refresh}. */
  reorderButtonTemplate(): TemplateResult {
    const container = this.container;

    return html`
      <craft-reorder-button
        orientation="horizontal"
        move-mode
        @craft-reorder-start=${(event: Event) =>
          groupData
            .get(container)
            ?.manager.groupSort?.startKeyboardMove(
              container,
              event.target as CraftReorderButton
            )}
        @craft-reorder=${(event: CustomEvent<{direction: ReorderDirection}>) =>
          groupData.get(container)?.move(event.detail.direction)}
      ></craft-reorder-button>
    `;
  }

  async rename(): Promise<void> {
    const name = await promptInDialog({
      label: t('Rename group'),
      inputLabel: t('Group Name'),
      value: this.name,
      submitLabel: t('Save'),
    });
    if (!name) {
      return;
    }

    this.container.dataset.name = name;

    const heading = this.container.querySelector(
      ':scope > .entry-type-group--titlebar > span'
    );
    if (heading) {
      heading.textContent = name;
    }

    for (const chip of this.chips()) {
      setChipGroupValue(chip, name);
    }

    this.manager.announceChange();
  }

  /** The select tears itself down on disconnect. */
  remove(): void {
    this.container.remove();
    this.manager.groupSort?.refresh();
    this.manager.refresh();
    void this.manager.updateDefaultColumns();
    this.destroy();
  }

  move(direction: ReorderDirection): void {
    const sibling = siblingGroup(
      this.container,
      direction === 'up' ? 'previous' : 'next'
    );
    if (!sibling) {
      return;
    }

    if (direction === 'up') {
      sibling.before(this.container);
    } else {
      sibling.after(this.container);
    }

    this.manager.refresh();
  }

  /** Also re-stamps group values on chips dragged in from another group. */
  refresh(index: number, total: number): void {
    const btn = this.container.querySelector(
      ':scope > .entry-type-group--titlebar craft-reorder-button'
    );
    btn?.toggleAttribute('disabled', total < 2);
    btn?.setAttribute(
      'position',
      index === 0 ? 'first' : index === total - 1 ? 'last' : 'middle'
    );

    for (const chip of this.chips()) {
      setChipGroupValue(chip, this.name);
      chip
        .querySelector('[data-move-to-previous-group]')
        ?.toggleAttribute('hidden', index === 0);
      chip
        .querySelector('[data-move-to-next-group]')
        ?.toggleAttribute('hidden', index === total - 1);
    }
  }
}
