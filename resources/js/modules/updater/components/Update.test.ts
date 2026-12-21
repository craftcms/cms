import {createApp, nextTick} from 'vue';
import {afterEach, expect, it} from 'vite-plus/test';
import Update from './Update.vue';

let app: ReturnType<typeof createApp>;
let container: HTMLElement;

const renewalUrl = 'https://console.craftcms.com/licenses/renew';

it.each([
  {status: 'expired', abandoned: false},
  {status: 'eligible', abandoned: true},
])('renders formatted update notices: $status, $abandoned', async (props) => {
  container = document.createElement('div');
  document.body.append(container);
  app = createApp(Update, {
    ...props,
    statusText:
      '<strong>License notice</strong> <a href="https://craftcms.com">Learn more</a>',
  });
  app.mount(container);
  await nextTick();

  const notice = container.querySelector('blockquote');
  expect(notice?.querySelector('strong')?.textContent).toBe('License notice');
  expect(notice?.querySelector('a')?.getAttribute('href')).toBe(
    'https://craftcms.com'
  );
  expect(notice?.textContent).toBe('License notice Learn more');
});

afterEach(() => {
  app?.unmount();
  container?.remove();
});

it.each([
  {allowPurchases: true, ctaUrl: renewalUrl, visible: true},
  {allowPurchases: false, ctaUrl: renewalUrl, visible: false},
  {allowPurchases: true, ctaUrl: false, visible: false},
])(
  'separates license actions from package updates: $allowPurchases, $ctaUrl',
  async ({allowPurchases, ctaUrl, visible}) => {
    container = document.createElement('div');
    document.body.append(container);
    app = createApp(Update, {
      name: 'Craft CMS',
      latestVersion: '100.0.0',
      status: 'expired',
      ctaText: 'Renew for $99',
      ctaUrl: ctaUrl as string | false,
      allowUpdates: false,
      allowPurchases,
    });
    app.mount(container);
    await nextTick();

    const renewal = container.querySelector(`[href="${renewalUrl}"]`);
    expect(renewal !== null).toBe(visible);
    if (renewal) {
      expect(renewal.textContent).toContain('Renew for $99');
      expect(renewal.getAttribute('target')).toBe('_blank');
    }
    expect(container.querySelector('form')).toBeNull();
  }
);

it.each([
  {severity: 'critical', marked: true},
  {severity: 'high', marked: false},
] as const)(
  'marks a release that patches a $severity advisory: $marked',
  async ({severity, marked}) => {
    container = document.createElement('div');
    document.body.append(container);
    app = createApp(Update, {
      name: 'Craft CMS',
      releases: [
        {
          version: '6.0.1',
          date: null,
          critical: false,
          notes: '<p>Fixed a vulnerability.</p>',
          securityAdvisories: [
            {
              ghsaId: 'GHSA-aaaa-bbbb-cccc',
              cveId: null,
              severity,
              summary: 'Stored XSS',
              url: null,
              affectedVersions: '>= 6.0.0, < 6.0.1',
            },
          ],
        },
      ],
    });
    app.mount(container);
    await nextTick();

    const release = container.querySelector<HTMLElement & {collapsed: boolean}>(
      'craft-card.release'
    )!;
    expect(release.dataset.color === 'red').toBe(marked);
    // Critical releases start open.
    expect(release.collapsed).toBe(!marked);
  }
);

it('leaves a release without notes as a plain card', async () => {
  container = document.createElement('div');
  document.body.append(container);
  app = createApp(Update, {
    name: 'Craft CMS',
    releases: [{version: '6.0.1', date: '2026-01-05', notes: null}],
  });
  app.mount(container);
  await nextTick();

  const release = container.querySelector<
    HTMLElement & {collapsible: boolean; label: string}
  >('craft-card.release')!;
  expect(release.collapsible).toBe(false);
  expect(release.label).toBe('6.0.1');
  expect(release.querySelector(':scope > [slot="subtitle"]')).not.toBeNull();
});

it('stays collapsed when its advisories popover opens', async () => {
  container = document.createElement('div');
  document.body.append(container);
  app = createApp(Update, {
    name: 'Craft CMS',
    releases: [{version: '6.0.1', date: null, notes: '<p>Fixed a bug.</p>'}],
  });
  app.mount(container);
  await nextTick();

  const release = container.querySelector<HTMLElement & {collapsed: boolean}>(
    'craft-card.release'
  )!;
  const badge = document.createElement('span');
  badge.slot = 'badge';
  release.append(badge);
  badge.dispatchEvent(new CustomEvent('craft-show', {bubbles: true}));
  await nextTick();

  expect(release.collapsed).toBe(true);
});
