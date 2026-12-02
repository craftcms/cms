import '../../../css/cp.css';
import '@craftcms/ui/components/action-menu/action-menu';
import '@craftcms/ui/components/badge/badge';
import '@craftcms/ui/components/button/button';
import {createApp, h, ref} from 'vue';
import {afterEach, beforeEach, expect, it} from 'vite-plus/test';
import {cdp} from 'vite-plus/test/browser';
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
  props: {hideHeadings?: boolean; fromLabel?: string; toLabel?: string} = {}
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

/** The rows that differ, by row header; throws unless screen readers and the badges agree. */
async function marked(): Promise<string[]> {
  const said: string[] = [];
  const badged: string[] = [];
  for (const row of page.getByRole('row').all()) {
    const header = row.getByRole('rowheader').query()?.textContent?.trim();
    if (!header) {
      continue;
    }
    if (row.getByRole('cell').first().query()?.textContent?.trim() === 'Yes') {
      said.push(header);
    }
    if (row.element().querySelector('.image-comparison__badge')) {
      badged.push(header);
    }
  }
  expect(badged).toEqual(said.filter((header) => header !== 'Preview'));
  return said;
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

it('marks each side of a changed row with a bar in forced colors', async () => {
  // Small enough that the test frame isn't scaled to fit, which pixels() needs.
  await page.viewport(414, 720);
  await cdp().send('Emulation.setEmulatedMedia', {
    features: [{name: 'forced-colors', value: 'active'}],
  });
  try {
    mount(image('a', 'Harbor'), [
      image('b', 'Harbor copy', {filename: 'harbor-copy.jpg'}),
    ]);
    await expect.poll(marked).toEqual(['Filename']);
    /** A row's two visible cells, by its row header. */
    const sides = (name: string) =>
      page
        .getByRole('row')
        .all()
        .find((row) => row.getByRole('rowheader', {name, exact: true}).query())!
        .getByRole('cell')
        .all()
        .slice(1)
        .map((cell) => cell.element().getBoundingClientRect());
    const changed = sides('Filename');
    const unchanged = sides('File size');
    const shot = await pixels(
      document.querySelector('[data-image-comparison] table')!
    );
    const middle = (cell: DOMRect) => (cell.top + cell.bottom) / 2;

    // 4px wide, so it isn't the 1px hairline between the sides.
    const bar = shot.atPoint(changed[0]!.left + 1, middle(changed[0]!));
    for (const cell of changed) {
      expect(shot.atPoint(cell.left + 1, middle(cell))).toBe(bar);
      expect(shot.atPoint(cell.left + 3, middle(cell))).toBe(bar);
      expect(
        contrast(bar, shot.atPoint(cell.left + 10, middle(cell)))
      ).toBeGreaterThanOrEqual(3);
    }
    for (const cell of unchanged) {
      expect(shot.atPoint(cell.left + 3, middle(cell))).toBe(
        shot.atPoint(cell.left + 10, middle(cell))
      );
    }

    // The Compare screen's field rows share the bar, through compare.css.
    const fieldRow = document.createElement('div');
    fieldRow.className = 'cp-compare-changed';
    fieldRow.innerHTML =
      '<div data-compare-side="from">Harbor</div><div data-compare-side="to">Harbor copy</div>';
    document.body.append(fieldRow);
    for (const side of fieldRow.children) {
      const style = getComputedStyle(side);
      expect(style.borderInlineStartStyle).toBe('solid');
      expect(style.borderInlineStartWidth).toBe('4px');
    }
  } finally {
    await cdp().send('Emulation.setEmulatedMedia', {features: []});
  }
});

it('lays out one row per detail, headed by its name, saying whether it differs before its values', async () => {
  mount(image('a', 'Harbor', {uploaded: 'Monday'}), [
    image('b', 'Harbor copy', {
      filename: 'harbor-copy.jpg',
      uploaded: 'Tuesday',
    }),
  ]);
  await expect.poll(marked).toEqual(['Filename']);

  expect(
    document.querySelectorAll('[data-image-comparison] tbody')
  ).toHaveLength(1);
  expect(
    page
      .getByRole('columnheader')
      .elements()
      .map((header) => header.textContent!.trim())
  ).toEqual(['Property name', 'Different', 'Before', 'After']);

  /** Each row's cells as a screen reader reads them across: header, then cells. */
  const rows = page
    .getByRole('row')
    .all()
    .slice(1)
    .map((row) => [
      row.getByRole('rowheader').element().textContent!.trim(),
      ...row
        .getByRole('cell')
        .all()
        .map((cell) => cell.query()?.textContent?.trim() ?? ''),
    ]);
  expect(rows[1]).toEqual([
    'Filename',
    'Yes',
    expect.stringContaining('harbor.jpg'),
    expect.stringContaining('harbor-copy.jpg'),
  ]);
  expect(rows[2]!.slice(0, 2)).toEqual(['File size', 'No']);
  // Left blank for a detail it isn't told to compare, however it differs.
  expect(rows[3]!.slice(0, 2)).toEqual(['Uploaded', '']);

  // The label above each value is for sighted users: the row header names it.
  await expect
    .element(page.getByRole('cell', {name: 'harbor-copy.jpg', exact: true}))
    .toBeInTheDocument();
  const before = page.getByRole('columnheader', {name: 'Before'}).element();
  expect(
    before.getBoundingClientRect().left -
      document
        .querySelector('[data-image-comparison] table')!
        .getBoundingClientRect().left
  ).toBeLessThan(1);
});

it('tells screen readers whether the images look like copies of each other', async () => {
  const differs = () =>
    page
      .getByRole('row')
      .all()
      .find((row) => row.getByRole('rowheader', {name: 'Preview'}).query())!
      .getByRole('cell')
      .first()
      .element()
      .textContent!.trim();

  mount(image('a', 'Harbor'), [
    image('b', 'Lighthouse', {}, {looksDifferent: true}),
  ]);
  await expect.poll(differs).toBe('Yes');
  await page.getByRole('button', {name: 'Slider'}).click();
  await expect.element(page.getByRole('slider')).toBeVisible();
  expect(differs()).toBe('Yes');
  teardown();
  document.body.replaceChildren();

  for (const [looksDifferent, said] of [
    [false, 'No'],
    [null, 'Not known'],
    [undefined, 'Not known'],
  ] as const) {
    mount(image('a', 'Harbor'), [
      image('b', 'Harbor copy', {}, {looksDifferent}),
    ]);
    await expect.poll(differs).toBe(said);
    teardown();
    document.body.replaceChildren();
  }
  teardown = () => {};
});

it('says a detail’s difference isn’t known when either side has no value', async () => {
  mount(image('a', 'Harbor'), [image('b', 'Harbor copy', {size: null})]);
  const sizeRow = () =>
    page
      .getByRole('row')
      .all()
      .find((row) =>
        row.getByRole('rowheader', {name: 'File size', exact: true}).query()
      )
      ?.getByRole('cell')
      .first()
      .element()
      .textContent?.trim();

  await expect.poll(sizeRow).toBe('Not known');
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
  expect(await marked()).toEqual([]);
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

/** Each theme and handle tone, over the images a ring is hardest to see on. */
const ringBackdrops = (['light', 'dark'] as const).flatMap((theme) =>
  (['dark', 'light'] as const).flatMap((handle) =>
    [
      ['white', '#ffffff'],
      ['black', '#000000'],
      ['its focus blue', theme === 'light' ? '#3c75f1' : '#6c98f7'],
      ['mid gray', '#777777'],
    ].map(([name, fill]) => [theme, handle, name!, fill!] as const)
  )
);

it.each(ringBackdrops)(
  'rings the focused slider’s %s-theme %s handle in two tones that show on %s',
  async (theme, handleTone, _, fill) => {
    document.documentElement.dataset.theme = theme;
    // Small enough that the test frame isn't scaled to fit, which pixels() needs.
    await page.viewport(414, 720);
    // Luminance that draws the handle for light images, or none, for dark ones.
    const luminance =
      handleTone === 'light'
        ? [[[0.3, 0.95] as const, [0.9, 1] as const]]
        : null;
    mount(image('a', 'Harbor', {}, {src: solid(fill), luminance}), [
      image('b', 'Harbor copy', {}, {src: solid(fill), luminance}),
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
    expect(box.querySelector<HTMLElement>('craft-button')!.dataset.theme).toBe(
      handleTone
    );

    /** Colors 2px inside the handle, then 1px, 3px and 8px outside it, on both sides. */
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
      expect(contrast(side.inner, side.outer)).toBeGreaterThanOrEqual(4.5);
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

it.each([
  ['wide', 1280],
  ['narrow', 360],
] as const)(
  'keeps the slider’s two image names apart however long they are, %s and with text spacing',
  async (_, width) => {
    await page.viewport(width, 800);
    // Each far longer than half the box, even at the wide size.
    const long =
      'Harbor at dawn, wide shot from the north pier, edited for print, second crop, final';
    mount(image('a', 'Harbor'), [image('b', 'Harbor copy')], {
      fromLabel: long,
      toLabel: `${long} again`,
    });
    await page.getByRole('button', {name: 'Slider'}).click();
    await expect.element(page.getByRole('slider')).toBeVisible();
    // WCAG 1.4.12's text spacing, which widens the text.
    const spacing = document.createElement('style');
    spacing.textContent =
      '* { line-height: 1.5 !important; letter-spacing: 0.12em !important; word-spacing: 0.16em !important; }';
    document.head.append(spacing);

    try {
      const box = document
        .querySelector('.image-comparison__slider')!
        .getBoundingClientRect();
      const [from, to] = [
        ...document.querySelectorAll<HTMLElement>(
          '.image-comparison__slider-tag'
        ),
      ].map((tag) => tag.getBoundingClientRect());
      expect(from!.right).toBeLessThan(to!.left);
      expect(from!.left).toBeGreaterThanOrEqual(box.left);
      expect(to!.right).toBeLessThanOrEqual(box.right);
      expect(from!.height).toBeCloseTo(to!.height, 0);
      expect(from!.top).toBeCloseTo(to!.top, 0);
      // At body size, as the values in the table are.
      const value = document.querySelector(
        '.image-comparison__detail td.image-comparison__side'
      )!;
      for (const tag of document.querySelectorAll(
        '.image-comparison__slider-tag'
      )) {
        expect(getComputedStyle(tag).fontSize).toBe(
          getComputedStyle(value).fontSize
        );
      }
    } finally {
      spacing.remove();
    }
  }
);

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

const light = [[[0.3, 0.95] as const, [0.9, 1] as const]];
// Light on the whole, but with one region whose darker part is too dark for dark ink.
const mostlyLight = [[[0.9, 1] as const, [0.2, 0.95] as const]];

it.each([
  ['both images are light throughout', light, light, 'light'],
  ['one image is only mostly light', light, mostlyLight, 'dark'],
  ['one image’s luminance isn’t known', light, null, 'dark'],
] as const)(
  'draws the slider’s divider for the images’ tone when %s',
  async (_, fromLuminance, toLuminance, theme) => {
    mount(image('a', 'Harbor', {}, {luminance: fromLuminance}), [
      image('b', 'Harbor copy', {}, {luminance: toLuminance}),
    ]);
    await page.getByRole('button', {name: 'Slider'}).click();
    const handle = document.querySelector<HTMLElement>(
      '.image-comparison__slider-handle'
    )!;
    await expect.poll(() => handle.isConnected).toBe(true);

    expect(handle.querySelector('craft-button')!.dataset.theme).toBe(theme);
    expect(getComputedStyle(handle, '::before').backgroundColor).toBe(
      theme === 'light' ? 'rgba(0, 0, 0, 0.72)' : 'rgba(255, 255, 255, 0.72)'
    );
  }
);
