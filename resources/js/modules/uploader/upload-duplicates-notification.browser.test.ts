import '../../../css/cp.css';
import '../../../css/messages.css';
import '@craftcms/ui/components/chip/chip';
import {afterEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {
  type UploadDuplicate,
  UploadDuplicatesNotificationElement,
} from './upload-duplicates-notification.ce';

afterEach(() => {
  document.body.innerHTML = '';
});

const duplicate = (id: number): UploadDuplicate => ({
  id,
  title: `Harbor at dusk, from the north pier ${id}`,
  url: `/admin/assets/edit/${id}`,
  chipHtml: `<craft-chip><a href="/admin/assets/edit/${id}">Harbor at dusk, from the north pier ${id}</a></craft-chip>`,
  thumbUrl: null,
  alt: null,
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

async function render(count: number): Promise<void> {
  const messages = document.createElement('div');
  messages.className = 'cp-messages';
  messages.style.inlineSize = '320px';
  const element = new UploadDuplicatesNotificationElement();
  element.newWindow = true;
  element.duplicates = Array.from({length: count}, (_, i) => duplicate(i + 1));
  messages.append(element);
  document.body.append(messages);
  await element.updateComplete;
}

it('says how many images are cut off, matching what can be reached', async () => {
  await render(5);
  const more = page.getByText(/and \d more/);
  await expect.element(more).toBeVisible();
  const hidden = Number(more.element().textContent!.match(/\d/)![0]);
  expect(hidden).toBeGreaterThan(0);
  const start = document.createElement('button');
  document.body.prepend(start);
  start.focus();
  const reached: string[] = [];
  for (let i = 0; i < 6; i++) {
    await userEvent.keyboard('{Tab}');
    const href = document.activeElement?.getAttribute('href');
    if (href) reached.push(href);
  }
  expect(new Set(reached).size).toBe(5 - hidden);
});

it('says nothing more when every image fits', async () => {
  await render(1);

  await expect.element(page.getByRole('link')).toBeVisible();
  expect(page.getByText(/and \d more/).elements()).toHaveLength(0);
});
