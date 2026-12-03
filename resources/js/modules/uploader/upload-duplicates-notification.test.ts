import {describe, expect, it, vi} from 'vite-plus/test';
import {getRole} from 'dom-accessibility-api';

import {
  type UploadDuplicate,
  UploadDuplicatesNotificationElement,
} from './upload-duplicates-notification.ce';

const duplicate = (id: number, title: string): UploadDuplicate => ({
  id,
  title,
  url: `/admin/assets/edit/${id}`,
  chipHtml: `<craft-chip data-id="${id}"><a class="label-link" href="/admin/assets/edit/${id}"><span>${title}</span></a></craft-chip>`,
  thumbUrl: null,
  luminance: null,
  filename: 'photo.png',
  width: null,
  height: null,
  size: null,
  extension: 'png',
  location: 'Images',
  dateCreated: null,
  uploader: null,
});

async function notification(count = 2): Promise<{
  element: UploadDuplicatesNotificationElement;
  chips: HTMLElement[];
  links: HTMLAnchorElement[];
}> {
  const element = new UploadDuplicatesNotificationElement();
  element.duplicates = Array.from({length: count}, (_, index) =>
    duplicate(5 + index, 'Harbor at dusk')
  );
  document.body.replaceChildren(element);
  await element.updateComplete;

  return {
    element,
    chips: [
      ...element.querySelectorAll<HTMLElement>('.copied-chips craft-chip'),
    ],
    links: [...element.querySelectorAll('a')],
  };
}

function click(link: HTMLAnchorElement, init: MouseEventInit = {}): MouseEvent {
  const event = new MouseEvent('click', {
    bubbles: true,
    cancelable: true,
    ...init,
  });
  link.dispatchEvent(event);
  return event;
}

describe('craft-upload-duplicates-notification', () => {
  it('shows the closest image as a chip linked to its edit page', async () => {
    const {chips, links} = await notification(1);

    expect(chips).toHaveLength(1);
    expect(chips[0]!.dataset.id).toBe('5');
    expect(links[0]!.getAttribute('href')).toBe('/admin/assets/edit/5');
  });

  it('lists the images, one list item per image', async () => {
    const {element, chips} = await notification(3);

    const list = element.querySelector('.copied-chips')!;
    expect(getRole(list)).toBe('list');
    expect(chips.map((chip) => getRole(chip.parentElement!))).toEqual([
      'listitem',
      'listitem',
      'listitem',
    ]);
  });

  it('shows every image as a small rounded chip, side by side', async () => {
    const {chips, links} = await notification(3);

    expect(chips.map((chip) => chip.dataset.id)).toEqual(['5', '6', '7']);
    expect(chips.every((chip) => chip.getAttribute('size') === 'xsmall')).toBe(
      true
    );
    expect(chips.every((chip) => chip.hasAttribute('rounded'))).toBe(true);
    expect(links.map((link) => link.getAttribute('href'))).toEqual([
      '/admin/assets/edit/5',
      '/admin/assets/edit/6',
      '/admin/assets/edit/7',
    ]);
  });

  it('leaves links to be followed unless the navigation is handled', async () => {
    const {element, links} = await notification(1);

    expect(click(links[0]!).defaultPrevented).toBe(false);

    const navigate = vi.fn((event: Event) => event.preventDefault());
    element.addEventListener('craft-upload-navigate', navigate);

    expect(click(links[0]!).defaultPrevented).toBe(true);
    expect((navigate.mock.calls[0]![0] as CustomEvent<string>).detail).toBe(
      '/admin/assets/edit/5'
    );
  });

  it('opens the image in a new window when asked, saying so', async () => {
    const element = new UploadDuplicatesNotificationElement();
    element.newWindow = true;
    element.duplicates = [duplicate(5, 'Harbor at dusk')];
    document.body.replaceChildren(element);
    await element.updateComplete;
    const navigate = vi.fn((event: Event) => event.preventDefault());
    element.addEventListener('craft-upload-navigate', navigate);
    const link = element.querySelector('a')!;

    expect(link.target).toBe('_blank');
    expect(link.rel).toBe('noopener');
    expect(link.querySelector('craft-icon')!.getAttribute('name')).toBe(
      'arrow-up-right-from-square'
    );
    expect(link.querySelector('.sr-only')!.textContent).toBe(
      'Opens in a new window'
    );

    // Records whether the element handled the click, then stops the test browser from opening the window
    let prevented: boolean | undefined;
    document.addEventListener(
      'click',
      (event) => {
        prevented = event.defaultPrevented;
        event.preventDefault();
      },
      {once: true}
    );
    click(link);
    expect(prevented).toBe(false);
    expect(navigate).not.toHaveBeenCalled();

    element.requestUpdate();
    await element.updateComplete;
    expect(link.querySelectorAll('craft-icon')).toHaveLength(1);
  });

  it('leaves modified clicks to the browser', async () => {
    const {element, links} = await notification(1);
    const navigate = vi.fn((event: Event) => event.preventDefault());
    element.addEventListener('craft-upload-navigate', navigate);

    expect(click(links[0]!, {metaKey: true}).defaultPrevented).toBe(false);
    expect(navigate).not.toHaveBeenCalled();
  });
});
