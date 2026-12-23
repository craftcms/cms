import siteCss from '../../../css/site.css?inline';
import {userEvent} from 'vite-plus/test/browser';
import {afterEach, beforeAll, beforeEach, expect, it} from 'vite-plus/test';
import {loadComponents} from './loader';
import {siteComponents} from './registry';

const RESETS = {
  'a universal reset': '* {margin: 0; padding: 0; outline: 0}',
  'Tailwind’s preflight': `@layer base {
    *, ::after, ::before {box-sizing: border-box; margin: 0; padding: 0; border: 0 solid}
    button, input, select, textarea {font: inherit; color: inherit; background-color: transparent; border-radius: 0}
  }`,
  'styled native inputs':
    'input, textarea, select {border: 5px dotted red; padding: 30px; background-color: red; border-radius: 9px; font: 30px serif; margin: 10px}',
};

const MARKUP = `
  <craft-button>Fill</craft-button>
  <craft-button variant="primary" href="/x">Link</craft-button>
  <craft-button variant="outline" size="small">Outline</craft-button>
  <craft-button variant="plain" flush>Plain</craft-button>
  <craft-button icon="x" aria-label="Close"></craft-button>
  <craft-callout variant="info">Callout</craft-callout>
  <craft-card label="Card">Body</craft-card>
  <craft-pane label="Pane">Body</craft-pane>
  <craft-badge>Badge</craft-badge>
  <craft-chip>Chip</craft-chip>
  <craft-tabs><craft-tab slot="tab">One</craft-tab><div slot="panel">Panel</div></craft-tabs>
  <craft-input label="Input" name="a"></craft-input>
  <craft-input-search label="Search" name="s"></craft-input-search>
  <craft-input-password label="Password" name="p"></craft-input-password>
  <craft-textarea label="Textarea" name="b"></craft-textarea>
  <craft-select label="Select"><select slot="input"><option>One</option></select></craft-select>
  <craft-checkbox label="Checkbox" name="c"></craft-checkbox>
  <craft-switch label="Switch" name="d"></craft-switch>
  <craft-radio-group label="Radios" name="r"><craft-radio label="One" value="1"></craft-radio></craft-radio-group>
  <craft-combobox label="Combobox" name="e"><craft-option value="1">One</craft-option></craft-combobox>
  <craft-select-rich label="Rich" name="f"><craft-option value="1">One</craft-option></craft-select-rich>
  <craft-input-date label="Date" name="g"></craft-input-date>
  <craft-input-money label="Money" name="h"></craft-input-money>
  <craft-input-color label="Color" name="i"></craft-input-color>
  <craft-nav-list><craft-nav-item href="#">Item</craft-nav-item></craft-nav-list>
  <craft-breadcrumbs><craft-breadcrumb-item href="#">Item</craft-breadcrumb-item></craft-breadcrumbs>
  <craft-disclosure open><craft-button slot="invoker">More</craft-button><div slot="content">Content</div></craft-disclosure>
  <craft-empty label="Nothing"></craft-empty>
  <craft-progress-bar label="Progress" value="50"></craft-progress-bar>
  <craft-timeline-item>Event</craft-timeline-item>
`;

const PROPERTIES = [
  ...['top', 'right', 'bottom', 'left'].flatMap((side) => [
    `margin-${side}`,
    `padding-${side}`,
    `border-${side}-width`,
    `border-${side}-style`,
    `border-${side}-color`,
  ]),
  'border-top-left-radius',
  'background-color',
  'color',
  'font-family',
  'font-size',
  'height',
];

const canvas = document
  .createElement('canvas')
  .getContext('2d', {willReadFrequently: true})!;

function rgb(color: string): [number, number, number] {
  canvas.clearRect(0, 0, 1, 1);
  canvas.fillStyle = color;
  canvas.fillRect(0, 0, 1, 1);
  const [r, g, b, a] = canvas.getImageData(0, 0, 1, 1).data;
  expect(a, color).toBe(255);
  return [r!, g!, b!];
}

function luminance(color: string): number {
  const [r, g, b] = rgb(color).map((channel) => {
    const value = channel / 255;
    return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r! + 0.7152 * g! + 0.0722 * b!;
}

function contrast(a: string, b: string): number {
  const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (light! + 0.05) / (dark! + 0.05);
}

const added: Element[] = [];

function addStyle(css: string) {
  const style = document.createElement('style');
  style.textContent = css;
  document.head.append(style);
  added.push(style);
}

async function mount(html: string): Promise<HTMLElement> {
  const root = document.createElement('div');
  root.innerHTML = html;
  document.body.append(root);
  added.push(root);

  for (const element of root.querySelectorAll<
    HTMLElement & {updateComplete?: Promise<unknown>}
  >('*')) {
    await element.updateComplete;
  }

  return root;
}

function boxes(root: HTMLElement) {
  return [...root.querySelectorAll('*')]
    .filter(
      (element) =>
        element.localName.startsWith('craft-') ||
        element.matches('input, textarea, select')
    )
    .map((element) => {
      const style = getComputedStyle(element);
      return {
        element: `${element.parentElement!.localName} > ${element.localName}`,
        ...Object.fromEntries(
          PROPERTIES.filter(
            (name) =>
              !/^border-\w+-(style|color)$/.test(name) ||
              style.getPropertyValue(name.replace(/\w+$/, 'width')) !== '0px'
          ).map((name) => [name, style.getPropertyValue(name)])
        ),
      };
    });
}

beforeAll(async () => {
  await loadComponents(Object.keys(siteComponents));
}, 60_000);

beforeEach(() => addStyle(siteCss));

afterEach(() => added.splice(0).forEach((element) => element.remove()));

it('defines every component in the registry', () => {
  expect(
    Object.keys(siteComponents).filter((tag) => !customElements.get(tag))
  ).toEqual([]);
});

it.each(Object.entries(RESETS))(
  'keeps its own box under %s',
  async (_, css) => {
    const root = await mount(MARKUP);
    const before = boxes(root);
    const native = await mount('<p><input></p>');
    const nativeStyle = () =>
      ['p', 'input'].map((tag) => {
        const {margin, padding} = getComputedStyle(native.querySelector(tag)!);
        return {margin, padding};
      });
    const nativeBefore = nativeStyle();

    addStyle(css);

    expect(nativeStyle()).not.toEqual(nativeBefore);
    expect(boxes(root)).toEqual(before);
  }
);

it.each(['craft-button', 'craft-input'])(
  'keeps the focus ring on %s under an outline reset',
  async (tag) => {
    addStyle('* {outline: 0} :focus {outline: none}');
    const root = await mount(`<${tag} label="Name">Name</${tag}>`);
    const target =
      root.querySelector('input') ?? root.querySelector<HTMLElement>(tag)!;

    await userEvent.tab();

    expect(document.activeElement).toBe(target);
    const {outlineStyle, outlineWidth} = getComputedStyle(target);
    expect({outlineStyle, outlineWidth}).toEqual({
      outlineStyle: 'solid',
      outlineWidth: '2px',
    });
  }
);

it.each(Object.keys(siteComponents))(
  'renders %s without the control panel’s globals',
  async (tag) => {
    const errors: unknown[] = [];
    const onError = (event: ErrorEvent | PromiseRejectionEvent) => {
      event.preventDefault();
      errors.push('reason' in event ? event.reason : event.message);
    };
    addEventListener('error', onError);
    addEventListener('unhandledrejection', onError);

    const root = await mount(`<${tag} label="Label" name="name"></${tag}>`);
    await new Promise((resolve) => setTimeout(resolve));

    removeEventListener('error', onError);
    removeEventListener('unhandledrejection', onError);
    expect('Cp' in globalThis || 'Craft' in globalThis).toBe(false);
    expect(root.querySelector(`${tag}:defined`)).not.toBeNull();
    expect(errors).toEqual([]);
  }
);

it.each(['light', 'dark'])(
  'gives every field the page’s font and readable text in the %s theme',
  async (theme) => {
    const root = await mount(
      `<div data-theme="${theme}" style="font-family: Georgia; background: var(--c-surface-default)">${MARKUP}</div>`
    );
    const wrapper = root.querySelector('div')!;
    const surface = getComputedStyle(wrapper).backgroundColor;
    const fields = [
      ...root.querySelectorAll(
        'input:not([type=checkbox], [type=radio], [type=color], [type=hidden]), textarea, select'
      ),
    ];

    expect(fields.length).toBeGreaterThan(5);

    for (const field of fields) {
      const {color, fontFamily} = getComputedStyle(field);
      const name = `${field.parentElement!.localName} > ${field.localName}`;

      // Hex values are monospaced.
      if (!field.closest('craft-input-color')) {
        expect.soft(fontFamily, name).toBe('Georgia');
      }

      expect.soft(contrast(color, surface), name).toBeGreaterThan(4.5);
    }
  }
);

it.each(['light', 'dark'])(
  'draws a visible progress bar in a dark brand color in the %s theme',
  async (theme) => {
    const root = await mount(
      `<div data-theme="${theme}" style="--c-brand: #3b0a8f; background: var(--c-surface-default)"><craft-progress-bar label="Progress" progress="50"></craft-progress-bar></div>`
    );
    const fill = root
      .querySelector('craft-progress-bar')!
      .shadowRoot!.querySelector('.progress-bar__fill')!;

    expect(
      contrast(
        getComputedStyle(fill).backgroundColor,
        getComputedStyle(root.querySelector('div')!).backgroundColor
      )
    ).toBeGreaterThanOrEqual(3);
  }
);

it.each([
  ['', {small: 24, medium: 32, large: 44}],
  ['--c-size-control-md: 48px', {small: 36, medium: 48, large: 66}],
])(
  'makes buttons and inputs of a size the same height with "%s"',
  async (css, heights) => {
    addStyle(`:root, [data-theme] {${css}}`);

    for (const [size, height] of Object.entries(heights)) {
      const root = await mount(
        `<div data-theme="light" style="font: 12px/1 sans-serif">
          <craft-button size="${size}">Go</craft-button>
          <craft-input size="${size}" label="Name"></craft-input>
        </div>`
      );

      expect(
        ['craft-button', 'craft-input > input'].map(
          (selector) =>
            root.querySelector(selector)!.getBoundingClientRect().height
        ),
        size
      ).toEqual([height, height]);
    }
  }
);

it('leaves the page’s own styles alone', async () => {
  addStyle(':root {--spacing: 7px; --color-slate-500: rgb(1, 2, 3)}');
  const root = await mount('<craft-card><p>Body</p></craft-card>');
  const style = getComputedStyle(root.querySelector('p')!);

  expect(style.getPropertyValue('--spacing')).toBe('7px');
  expect(style.getPropertyValue('--color-slate-500')).toBe('rgb(1, 2, 3)');
  expect(getComputedStyle(document.documentElement).colorScheme).toBe('normal');
});

it('only declares prefixed variables', () => {
  const unprefixed = [
    ...siteCss.matchAll(/(?<=[{;]\s*)--(?!c-)[\w-]+(?=\s*:)/g),
  ];

  expect(siteCss).toContain('--c-theme-spacing');
  expect(unprefixed.map(([name]) => name)).toEqual([]);
});

const BRANDS = [
  '#000000',
  '#ffffff',
  '#767676',
  '#777777',
  '#ffff00',
  '#0000ff',
  '#ff0000',
  '#00ff00',
  ...[0.15, 0.3, 0.45, 0.55, 0.65, 0.8, 0.92].flatMap((l) =>
    [0, 60, 120, 180, 240, 300].map((h) => `oklch(${l} 0.15 ${h})`)
  ),
];

it.each(['light', 'dark'])(
  'keeps text readable on every brand color in the %s theme',
  async (theme) => {
    const root = await mount(`<div data-theme="${theme}"><i></i></div>`);
    const wrapper = root.querySelector('div')!;
    const probe = root.querySelector('i')!;
    const resolve = (token: string) => {
      probe.style.color = `var(${token})`;
      return getComputedStyle(probe).color;
    };
    const failures: string[] = [];

    for (const brand of BRANDS) {
      wrapper.style.setProperty('--c-brand', brand);
      expect(rgb(resolve('--c-color-accent-fill-loud'))).toEqual(rgb(brand));

      for (const [text, fill] of [
        ['on-loud', 'fill-loud'],
        ['on-loud', 'fill-loud-hover'],
        ['on-loud', 'fill-loud-active'],
        ['on-normal', 'fill-normal'],
        ['on-quiet', 'fill-quiet'],
      ]) {
        const ratio = contrast(
          resolve(`--c-color-accent-${text}`),
          resolve(`--c-color-accent-${fill}`)
        );

        if (ratio < 4.5) {
          failures.push(`${brand} ${text}/${fill}: ${ratio.toFixed(2)}`);
        }
      }

      for (const [text, surface, minimum] of [
        ['--c-color-accent-on-quiet', '--c-surface-default', 4.5],
        ['--c-color-accent-border-normal', '--c-surface-default', 3],
        ['--c-color-accent-border-loud', '--c-surface-default', 3],
      ] as const) {
        const ratio = contrast(resolve(text), resolve(surface));

        if (ratio < minimum) {
          failures.push(`${brand} ${text}: ${ratio.toFixed(2)}`);
        }
      }
    }

    expect(failures).toEqual([]);
  }
);

it('keeps the default accent without a brand color', async () => {
  const root = await mount('<div data-theme="light"><i></i></div>');
  const probe = root.querySelector('i')!;

  for (const role of ['fill', 'on', 'border']) {
    for (const level of ['loud', 'normal', 'quiet']) {
      const style = getComputedStyle(probe);
      expect(style.getPropertyValue(`--c-color-accent-${role}-${level}`)).toBe(
        style.getPropertyValue(`--c-color-blue-${role}-${level}`)
      );
    }
  }
});

it('takes a brand color set on the root into a dark section', async () => {
  addStyle(':root {--c-brand: rgb(124, 58, 237)}');
  const root = await mount(
    '<div data-theme="dark"><craft-button variant="primary">Go</craft-button></div>'
  );
  const style = getComputedStyle(root.querySelector('craft-button')!);

  expect(rgb(style.backgroundColor)).toEqual([124, 58, 237]);
  expect(rgb(style.color)).toEqual([255, 255, 255]);
});
