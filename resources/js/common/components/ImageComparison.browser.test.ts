import '../../../css/cp.css';
import '@craftcms/ui/components/action-menu/action-menu';
import '@craftcms/ui/components/badge/badge';
import '@craftcms/ui/components/button/button';
import {createApp, h, ref} from 'vue';
import {afterEach, beforeEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {contrast} from '../../../../packages/craftcms-ui/test/contrast';
import {pixels} from '../../../../packages/craftcms-ui/test/pixels';
import ImageComparison from './ImageComparison.vue';
import type {
  ComparedDetail,
  ComparedImage,
  ImageComparisonView,
} from './imageComparison';
import ImageComparisonViews from './ImageComparisonViews.vue';

let teardown: () => void;
let thumb: string;

beforeEach(async () => {
  await page.viewport(1200, 800);
  const canvas = new OffscreenCanvas(30, 20);
  canvas.getContext('2d')!.fillRect(0, 0, 30, 20);
  const blob = await canvas.convertToBlob();
  thumb = await new Promise<string>((resolve) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result as string);
    reader.readAsDataURL(blob);
  });
});

afterEach(() => {
  teardown?.();
  document.body.replaceChildren();
  delete document.documentElement.dataset.theme;
});

const details: ComparedDetail[] = [
  {key: 'filename', label: 'Filename'},
  {key: 'size', label: 'File size'},
  {key: 'uploaded', label: 'Uploaded', compared: false},
];

function image(
  key: string,
  title: string,
  values: Record<string, string | null> = {},
  extra: Partial<ComparedImage> = {}
): ComparedImage {
  return {
    key,
    title,
    src: thumb,
    details: {filename: 'harbor.jpg', size: '72 kB', uploaded: null, ...values},
    ...extra,
  };
}

/** Mounts the comparison with its views' buttons beside it, as a host would. */
function mount(
  from: ComparedImage,
  to: ComparedImage[],
  props: {hideHeadings?: boolean} = {}
) {
  const view = ref<ImageComparisonView>('sideBySide');
  const comparison = ref<{slidable: boolean} | null>(null);
  const host = document.createElement('div');
  document.body.append(host);
  const app = createApp({
    render: () =>
      h('div', [
        comparison.value?.slidable
          ? h(ImageComparisonViews, {
              modelValue: view.value,
              'onUpdate:modelValue': (value: ImageComparisonView) =>
                (view.value = value),
            })
          : null,
        h(ImageComparison, {
          ref: comparison,
          from,
          to,
          fromLabel: 'Before',
          toLabel: 'After',
          details,
          view: view.value,
          'onUpdate:view': (value: ImageComparisonView) => (view.value = value),
          ...props,
        }),
      ]),
  });
  app.mount(host);
  teardown = () => app.unmount();
}

/** The details whose rows say they differ, by their row headers. */
function marked(): string[] {
  return [...document.querySelectorAll('th[scope="rowgroup"]')]
    .filter((header) => header.querySelector('.image-comparison__badge'))
    .map((header) => header.firstChild!.textContent!.trim());
}

it('marks the details that differ, but not those it isn’t told to compare', async () => {
  mount(image('a', 'Harbor', {uploaded: '11/1/26'}), [
    image(
      'b',
      'Harbor copy',
      {filename: 'harbor-copy.jpg', uploaded: '11/2/26'},
      {url: '/assets/b'}
    ),
  ]);

  await expect.poll(marked).toEqual(['Filename']);
  await expect
    .element(page.getByRole('columnheader', {name: 'Before'}))
    .toBeVisible();

  const link = page.getByRole('link', {
    name: 'Harbor copy (opens in a new window)',
  });
  await expect.element(link).toHaveAttribute('href', '/assets/b');
  const header = page
    .getByRole('columnheader', {name: /After/})
    .element()
    .getBoundingClientRect();
  expect(
    header.right - (link.element() as HTMLElement).getBoundingClientRect().right
  ).toBeLessThan(40);
});

it('describes each image by its own alternative text, and leaves one without it undescribed', async () => {
  mount(image('a', 'Harbor', {}, {alt: 'Boats moored at dawn'}), [
    image('b', 'Harbor copy'),
  ]);
  /** Only the image with alternative text is an image to a screen reader. */
  const described = async () => {
    await expect
      .element(page.getByRole('img', {name: 'Boats moored at dawn'}))
      .toBeVisible();
    expect(page.getByRole('img').elements()).toHaveLength(1);
  };
  /** The other's `alt` is empty, not missing, so its URL isn't read in its place. */
  const alts = () =>
    [...document.querySelectorAll('[data-image-comparison] img')].map((img) =>
      img.getAttribute('alt')
    );

  await described();
  expect(alts()).toEqual(['Boats moored at dawn', '']);

  await page.getByRole('button', {name: 'Slider'}).click();
  await described();
  expect(alts()).toEqual(['', 'Boats moored at dawn']);
});

it('switches between several images from a menu in place of the heading', async () => {
  mount(image('a', 'Harbor'), [
    image('b', 'Harbor at dusk'),
    image('c', 'Harbor at night', {size: '80 kB'}),
  ]);
  await expect
    .element(page.getByRole('button', {name: 'Harbor at dusk Choose an image'}))
    .toBeVisible();
  expect(marked()).toEqual([]);
  expect(page.getByRole('columnheader', {name: 'After'}).query()).toBeNull();

  await page
    .getByRole('button', {name: 'Harbor at dusk Choose an image'})
    .click();
  await page
    .getByRole('button', {name: 'Harbor at night', exact: true})
    .click();

  await expect.poll(marked).toEqual(['File size']);
  await expect
    .element(
      page.getByRole('button', {name: 'Harbor at night Choose an image'})
    )
    .toBeVisible();
});

it('slides a divider between the images, by keyboard or a single click', async () => {
  mount(image('a', 'Harbor'), [image('b', 'Harbor copy')]);
  await page.getByRole('button', {name: 'Slider'}).click();
  const slider = page.getByRole('slider', {
    name: 'Divider between Before and After',
  });
  await expect.element(slider).toBeVisible();
  const box = document
    .querySelector('.image-comparison__slider')!
    .getBoundingClientRect();
  const handleCenter = () => {
    const handle = document
      .querySelector('.image-comparison__slider-handle')!
      .getBoundingClientRect();
    return (handle.left + handle.right) / 2;
  };
  expect(Math.abs(handleCenter() - (box.left + box.width * 0.5))).toBeLessThan(
    1.5
  );

  await userEvent.click(slider, {
    position: {x: box.width * 0.75, y: box.height / 2},
  });
  await expect
    .poll(() => Number((slider.element() as HTMLInputElement).value))
    .toBeGreaterThan(70);
  const value = Number((slider.element() as HTMLInputElement).value);
  expect(value).toBeLessThan(80);
  expect(
    Math.abs(handleCenter() - (box.left + (box.width * value) / 100))
  ).toBeLessThan(1.5);

  await userEvent.keyboard('{ArrowLeft}{ArrowLeft}');
  await expect.element(slider).toHaveValue(String(value - 2));
  // Its value says how much of each image shows, so the ends aren't just numbers.
  await expect
    .element(slider)
    .toHaveAttribute(
      'aria-valuetext',
      `${value - 2}% Before, ${102 - value}% After`
    );
  await userEvent.keyboard('{End}');
  await expect
    .element(slider)
    .toHaveAttribute('aria-valuetext', '100% Before, 0% After');
});

/** An image filled with one color. */
const solid = (fill: string) =>
  `data:image/svg+xml,${encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="300" height="200"><rect width="300" height="200" fill="${fill}"/></svg>`
  )}`;

/** Each theme, with images the ring is hardest to see on, its focus blue among them. */
const ringBackdrops = (['light', 'dark'] as const).flatMap((theme) =>
  [
    ['white', '#ffffff'],
    ['black', '#000000'],
    ['its focus blue', theme === 'light' ? '#3c75f1' : '#6c98f7'],
    ['mid gray', '#777777'],
  ].map(([name, fill]) => [theme, name!, fill!] as const)
);

it.each(ringBackdrops)(
  'rings the focused slider’s handle in the %s theme in two tones that show on %s',
  async (theme, _, fill) => {
    document.documentElement.dataset.theme = theme;
    // Small enough that the test frame isn't scaled to fit, which pixels() needs.
    await page.viewport(414, 720);
    mount(image('a', 'Harbor', {}, {src: solid(fill)}), [
      image('b', 'Harbor copy', {}, {src: solid(fill)}),
    ]);
    await page.getByRole('button', {name: 'Slider'}).click();
    const slider = page.getByRole('slider', {
      name: 'Divider between Before and After',
    });
    await expect.element(slider).toBeVisible();
    const box = document.querySelector<HTMLElement>(
      '.image-comparison__slider'
    )!;
    await expect
      .poll(() =>
        [...box.querySelectorAll('img')].every((img) => img.naturalWidth > 0)
      )
      .toBe(true);

    /**
     * The colors across the handle's edge, at its vertical middle, on both
     * sides, where the divider line doesn't cross: 2px in (the handle's
     * fill, clear of its icon), 1px out (the inner ring), 3px out (the outer
     * ring) and 8px out (the image, past the ring).
     */
    const bands = async () => {
      const handle = box
        .querySelector('.image-comparison__slider-handle craft-button')!
        .getBoundingClientRect();
      const shot = await pixels(box);
      const y = (handle.top + handle.bottom) / 2;
      return [
        [handle.left + 2, handle.left - 1, handle.left - 3, handle.left - 8],
        [
          handle.right - 2,
          handle.right + 1,
          handle.right + 3,
          handle.right + 8,
        ],
      ].map(([fill, inner, outer, image]) => ({
        fill: shot.atPoint(fill!, y),
        inner: shot.atPoint(inner!, y),
        outer: shot.atPoint(outer!, y),
        image: shot.atPoint(image!, y),
      }));
    };

    // Unfocused, there's no ring: what's beside the handle is the image.
    for (const side of await bands()) {
      expect([side.inner, side.outer]).toEqual([side.image, side.image]);
    }

    for (let i = 0; i < 5 && document.activeElement !== slider.element(); i++) {
      await userEvent.keyboard('{Tab}');
    }
    expect(document.activeElement).toBe(slider.element());

    for (const side of await bands()) {
      expect(
        Math.max(
          contrast(side.inner, side.image),
          contrast(side.outer, side.image)
        )
      ).toBeGreaterThanOrEqual(4.5);
      // Two tones, not one: the rings contrast with each other too.
      expect(contrast(side.inner, side.outer)).toBeGreaterThanOrEqual(4.5);
      // The inner ring stands off the handle, so focus reads as a ring
      // around it rather than the handle growing.
      expect(contrast(side.inner, side.fill)).toBeGreaterThanOrEqual(3);
    }
  }
);

it('offers no slider without a preview of each image', async () => {
  mount(image('a', 'Harbor'), [image('b', 'Harbor copy', {}, {src: null})]);
  await expect.element(page.getByText('Preview not available.')).toBeVisible();
  expect(page.getByRole('button', {name: 'Slider'}).query()).toBeNull();
});

it('caps how tall the images get, however wide it is', async () => {
  await page.viewport(2400, 1000);
  mount(image('a', 'Harbor'), [image('b', 'Harbor copy')]);
  await expect.poll(() => document.querySelectorAll('img').length).toBe(2);

  const previews = [
    ...document.querySelectorAll('.image-comparison__preview'),
  ].map((preview) => preview.getBoundingClientRect());
  // 30 × 20 images, in columns 1200px wide, would be 800px tall uncapped.
  expect(previews.map((preview) => Math.round(preview.height))).toEqual([
    384, 384,
  ]);
  expect(previews[0]!.width).toBeCloseTo(576, 0);

  await page.getByRole('button', {name: 'Slider'}).click();
  const slider = document
    .querySelector('.image-comparison__slider')!
    .getBoundingClientRect();
  expect(slider.height).toBeLessThanOrEqual(640);
  expect(slider.width / slider.height).toBeCloseTo(1.5, 1);
});

it('names the columns only for screen readers when the host already does', async () => {
  mount(image('a', 'Harbor'), [image('b', 'Harbor copy', {}, {url: '/b'})], {
    hideHeadings: true,
  });
  const header = page.getByRole('columnheader', {name: 'After'});
  await expect.element(header).toBeInTheDocument();
  expect(
    (header.element() as HTMLElement).getBoundingClientRect().height
  ).toBeLessThan(2);
  expect(page.getByRole('link').query()).toBeNull();
});
