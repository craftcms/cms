import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {
  ComponentSelect,
  type ComponentSelectSettings,
} from './component-select';

const chip = (id: string, label: string): string =>
  `<craft-chip data-id="${id}" data-type="EntryType"><input type="hidden" name="entryTypes[]" value="${id}">${label}</craft-chip>`;

const settings: ComponentSelectSettings = {
  name: 'entryTypes',
  limit: null,
  sortable: false,
  selectable: false,
  showHandles: false,
  showDescription: false,
  showActionMenus: true,
  hyperlinks: false,
  createAction: null,
  checkboxOptions: false,
  disabled: false,
};

describe('ComponentSelect', () => {
  let container: HTMLElement;

  beforeEach(() => {
    (window as any).Craft = {
      t: (_category: string, message: string) => message,
      appendHeadHtml: vi.fn(),
      appendBodyHtml: vi.fn(),
    };
    vi.spyOn(actionClient, 'post').mockResolvedValue({
      data: {
        components: {EntryType: {3: [chip('3', 'Gallery')]}},
        headHtml: '',
        bodyHtml: '',
      },
    } as any);

    container = document.createElement('div');
    container.innerHTML = `
      <ul>
        <li>${chip('1', 'Article')}</li>
        <li>${chip('2', 'Video')}</li>
      </ul>
      <craft-action-menu>
        <craft-button slot="invoker" command="--choose-item"></craft-button>
        <craft-action-item data-id="3" data-type="EntryType">Gallery</craft-action-item>
      </craft-action-menu>
    `;
    document.body.append(container);
  });

  afterEach(() => {
    container.remove();
    vi.restoreAllMocks();
  });

  function selectedIds(): string[] {
    return [...container.querySelectorAll<HTMLElement>('ul > li > craft-chip')]
      .filter(
        (element) => !element.closest('li')?.hasAttribute('data-removing')
      )
      .map((element) => element.dataset.id ?? '');
  }

  it('moves a chip from the keyboard with its reorder button’s Move', () => {
    const select = new ComponentSelect(container, {
      ...settings,
      sortable: true,
    });
    const changed = vi.fn();
    select.on('change', changed);
    const button = container.querySelector<HTMLElement>(
      'li:first-child craft-reorder-button'
    )!;
    const press = (key: string) => {
      button.dispatchEvent(new KeyboardEvent('keydown', {key}));
      button.dispatchEvent(new KeyboardEvent('keyup', {key}));
    };

    button.dispatchEvent(
      new CustomEvent('craft-reorder-start', {bubbles: true, composed: true})
    );
    press('ArrowDown');
    press('Enter');

    expect(selectedIds()).toEqual(['2', '1']);
    expect(changed).toHaveBeenCalledOnce();
  });

  it('puts the chosen component in the place of the chip it replaces', async () => {
    new ComponentSelect(container, settings);
    const first = container.querySelector<HTMLElement>('craft-chip')!;

    first.dispatchEvent(
      new CustomEvent('replace-component', {
        bubbles: true,
        cancelable: true,
        detail: {chip: first},
      })
    );
    container
      .querySelector('craft-action-item')!
      .dispatchEvent(new MouseEvent('click', {bubbles: true}));
    await vi.waitFor(() => expect(selectedIds()).toEqual(['3', '2']));
  });

  it('adds a chosen component after the others when nothing is being replaced', async () => {
    new ComponentSelect(container, settings);

    container
      .querySelector('craft-action-item')!
      .dispatchEvent(new MouseEvent('click', {bubbles: true}));
    await vi.waitFor(() => expect(selectedIds()).toEqual(['1', '2', '3']));
  });

  it('opens a chip’s editor when it’s double-clicked', () => {
    const edit = vi.fn();
    const first = container.querySelector<HTMLElement>('craft-chip')!;
    first.insertAdjacentHTML(
      'beforeend',
      '<div slot="suffix"><craft-action-menu><div slot="content"><craft-action-item data-edit-action>Edit</craft-action-item></div></craft-action-menu></div>'
    );
    first.querySelector('[data-edit-action]')!.addEventListener('click', edit);
    new ComponentSelect(container, settings);

    first.dispatchEvent(new MouseEvent('dblclick', {bubbles: true}));

    expect(edit).toHaveBeenCalledOnce();
  });
});
