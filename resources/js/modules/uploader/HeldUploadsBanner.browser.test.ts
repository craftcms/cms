import '../../../css/cp.css';
import '@craftcms/ui/components/callout/callout';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/chip/chip';
import '@craftcms/ui/components/action-menu/action-menu';
import '@craftcms/ui/components/badge/badge';
import '@craftcms/ui/components/dialog/dialog';
import '@craftcms/ui/components/pane/pane';
import {createApp, h, watch} from 'vue';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {announcement} from '@/common/announcer';
import HeldUploadsBanner from './HeldUploadsBanner.vue';
import {openUploadDuplicatesModal} from './open-upload-duplicates-modal';
import {
  heldUploads,
  holdUpload,
  releaseUpload,
  type HeldUpload,
} from './held-uploads';

let teardown: () => void;
let nextId = 0;
const announced: string[] = [];
let stopWatching: () => void;

beforeEach(() => {
  announced.length = 0;
  stopWatching = watch(announcement, (text) => {
    if (text) announced.push(text);
  });
});

afterEach(() => {
  stopWatching();
  teardown?.();
  for (const {id} of heldUploads.value) releaseUpload(id);
  document.body.innerHTML = '';
});

function duplicate(id: number, title: string) {
  return {
    id,
    title,
    url: `/admin/assets/edit/${id}`,
    chipHtml: `<craft-chip><a href="/admin/assets/edit/${id}">${title}</a></craft-chip>`,
  } as unknown as HeldUpload['duplicates'][number];
}

function held(
  filename: string,
  titles: string[],
  actions: Partial<Pick<HeldUpload, 'keep' | 'compare'>> = {}
): HeldUpload {
  const id = ++nextId;
  return {
    id,
    filename,
    duplicates: titles.map((title, i) => duplicate(id * 10 + i, title)),
    keep: actions.keep ?? (() => releaseUpload(id)),
    compare: actions.compare ?? (() => {}),
  };
}

/** Mounts the banner before a page's `h1`, which `hidden` keeps from taking focus. */
function mount({hidden = false} = {}): void {
  const host = document.createElement('main');
  document.body.append(host);
  const app = createApp({
    render: () => [h(HeldUploadsBanner), h('h1', {hidden}, 'Local Filesystem')],
  });
  app.config.compilerOptions.isCustomElement = (tag) => tag.includes('-');
  app.mount(host);
  teardown = () => app.unmount();
}

it('lists each held upload, its matches and its choices, in a named region', async () => {
  holdUpload(held('portrait-copy.jpg', ['Portrait', 'Portrait inverse']));
  holdUpload(held('stripes-copy.jpg', ['Stripes']));
  mount();

  const region = page.getByRole('region', {
    name: '2 uploads are waiting for your choice',
  });
  await expect.element(region).toBeVisible();
  const uploads = region.getByRole('listitem').filter({
    has: page.getByRole('button', {name: 'Compare'}),
  });
  await expect
    .element(uploads.first())
    .toHaveTextContent(
      '“portrait-copy.jpg” looks like 2 images you already have.'
    );
  await expect
    .element(region.getByRole('link', {name: 'Portrait inverse'}))
    .toBeVisible();
  expect(region.getByRole('button', {name: 'Keep it'}).elements()).toHaveLength(
    2
  );
});

it('says nothing, and takes no space, with no held uploads', async () => {
  mount();

  await expect.element(page.getByRole('heading', {level: 1})).toBeVisible();
  expect(page.getByRole('region').elements()).toHaveLength(0);
});

it('moves focus to the updated count after a choice, with uploads still held', async () => {
  holdUpload(held('portrait-copy.jpg', ['Portrait']));
  holdUpload(held('stripes-copy.jpg', ['Stripes']));
  mount();

  await page.getByRole('button', {name: 'Keep it'}).first().click();

  const title = page.getByRole('heading', {
    name: '1 upload is waiting for your choice',
  });
  await expect.element(title).toHaveFocus();
});

it('moves focus to the page heading, and says so, after the last choice', async () => {
  holdUpload(held('portrait-copy.jpg', ['Portrait']));
  mount();

  await page.getByRole('button', {name: 'Keep it'}).click();

  await expect
    .element(page.getByRole('heading', {level: 1, name: 'Local Filesystem'}))
    .toHaveFocus();
  expect(page.getByRole('region').elements()).toHaveLength(0);
  await vi.waitFor(() => expect(announced).toContain('All uploads handled.'));
});

it('leaves focus alone when an upload is resolved from somewhere else', async () => {
  holdUpload(held('portrait-copy.jpg', ['Portrait']));
  holdUpload(held('stripes-copy.jpg', ['Stripes']));
  mount();
  const other = document.createElement('button');
  other.textContent = 'Elsewhere';
  document.body.append(other);
  other.focus();

  releaseUpload(heldUploads.value[0]!.id);

  await expect
    .element(
      page.getByRole('heading', {name: '1 upload is waiting for your choice'})
    )
    .toBeVisible();
  expect(document.activeElement).toBe(other);
});

it('announces a newly held upload once, not again when the page changes', async () => {
  mount();

  holdUpload(held('portrait-copy.jpg', ['Portrait']));
  await vi.waitFor(() =>
    expect(announced).toEqual([
      '“portrait-copy.jpg” looks like an image you already have.',
    ])
  );

  teardown();
  mount();
  await expect
    .element(
      page.getByRole('region', {name: '1 upload is waiting for your choice'})
    )
    .toBeVisible();
  await userEvent.keyboard('{Tab}');
  expect(announced).toHaveLength(1);
});

it('announces uploads held together in one message, so none is cut off', async () => {
  mount();

  holdUpload(held('portrait-copy.jpg', ['Portrait']));
  holdUpload(held('stripes-copy.jpg', ['Stripes', 'Stripes wide']));

  await vi.waitFor(() =>
    expect(announced).toEqual([
      '“portrait-copy.jpg” looks like an image you already have. “stripes-copy.jpg” looks like 2 images you already have.',
    ])
  );
});

it('announces why a choice failed', async () => {
  const upload = held('portrait-copy.jpg', ['Portrait'], {keep: () => {}});
  holdUpload(upload);
  mount();
  await vi.waitFor(() => expect(announced).toHaveLength(1));

  holdUpload({...upload, error: 'Couldn’t keep “portrait-copy.jpg”.'});

  await vi.waitFor(() =>
    expect(announced).toEqual([
      '“portrait-copy.jpg” looks like an image you already have.',
      'Couldn’t keep “portrait-copy.jpg”.',
    ])
  );
});

it('moves focus to the updated count when a choice releases one upload as another is held', async () => {
  const first = held('portrait-copy.jpg', ['Portrait'], {
    keep: () => {
      releaseUpload(first.id);
      holdUpload(held('stripes-copy.jpg', ['Stripes']));
    },
  });
  holdUpload(first);
  mount();

  await page.getByRole('button', {name: 'Keep it'}).click();

  await expect
    .element(
      page.getByRole('heading', {name: '1 upload is waiting for your choice'})
    )
    .toHaveFocus();
});

it('moves focus to the main content after the last choice, when the page heading can’t take it', async () => {
  holdUpload(held('portrait-copy.jpg', ['Portrait']));
  mount({hidden: true});

  await page.getByRole('button', {name: 'Keep it'}).click();

  await expect.element(page.getByRole('main')).toHaveFocus();
  await vi.waitFor(() => expect(announced).toContain('All uploads handled.'));
});

it('moves focus to the updated count after a choice made in the comparison is saved', async () => {
  const canvas = new OffscreenCanvas(30, 20);
  canvas.getContext('2d')!.fillRect(0, 0, 30, 20);
  const file = new File([await canvas.convertToBlob()], 'portrait-copy.png', {
    type: 'image/png',
  });
  const first = held('portrait-copy.png', ['Portrait'], {
    compare: async () => {
      const result = await openUploadDuplicatesModal({
        file,
        location: 'Local Filesystem',
        duplicates: [
          {
            ...first.duplicates[0]!,
            thumbUrl: '',
            luminance: null,
            filename: 'portrait.png',
            width: 30,
            height: 20,
            size: file.size,
            extension: 'png',
            location: 'Local Filesystem',
            dateCreated: '11/2/26, 9:41 AM',
            uploader: 'Iwona',
          },
        ],
      });
      // Saving the choice
      await new Promise((resolve) => setTimeout(resolve, 50));
      if (result) releaseUpload(first.id);
    },
  });
  holdUpload(first);
  holdUpload(held('stripes-copy.jpg', ['Stripes']));
  mount();

  await page.getByRole('button', {name: 'Compare'}).first().click();
  await page.getByRole('button', {name: 'Discard upload'}).click();

  await expect
    .element(
      page.getByRole('heading', {name: '1 upload is waiting for your choice'})
    )
    .toHaveFocus();
});
