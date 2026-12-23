import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/icon/icon';
import '@craftcms/ui/components/popover/popover';
import {createApp, nextTick} from 'vue';
import {afterEach, expect, it} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import type {SecurityAdvisory} from '@/common/types';
import SecurityAdvisoriesBadge from './SecurityAdvisoriesBadge.vue';

let app: ReturnType<typeof createApp> | undefined;
let container: HTMLElement | undefined;

afterEach(() => {
  app?.unmount();
  container?.remove();
});

function advisory(
  severity: SecurityAdvisory['severity'],
  ghsaId: string,
  affectedVersions: string
): SecurityAdvisory {
  return {
    ghsaId,
    cveId: null,
    severity,
    summary: `${severity} summary`,
    url: `https://github.com/acme/widgets/security/advisories/${ghsaId}`,
    affectedVersions,
  };
}

async function mount(props: Record<string, unknown>) {
  container = document.createElement('div');
  document.body.append(container);
  app = createApp(SecurityAdvisoriesBadge, props);
  app.mount(container);
  await nextTick();
  const popover = container.querySelector('craft-popover');
  await popover?.updateComplete;

  return container.querySelector<HTMLElement>('[slot="invoker"]');
}

function expectShield(host: Element) {
  const svg = host.querySelector('craft-icon svg')!;
  const box = svg.getBoundingClientRect();

  expect(svg.querySelector('path')?.getAttribute('d')).toMatch(/^M20\.618 /);
  expect(box.height).toBeGreaterThan(8);
  expect(getComputedStyle(svg).stroke).toBe(getComputedStyle(svg).color);
  expect(getComputedStyle(svg).fill).toBe('none');
}

const advisories = [
  advisory('low', 'GHSA-low', '>= 3.0.0, < 3.9.1'),
  advisory('high', 'GHSA-high', '>= 4.0.0, < 4.16.2 || >= 5.0.0, < 5.2.0'),
  advisory(
    'medium',
    'GHSA-medium',
    '>= 5.0.0-RC1, < 5.1.0 || >= 5.1.0, < 5.2.0 || >= 4.0.0, < 4.9.0'
  ),
];

it('names the worst severity and lists advisories most severe first', async () => {
  const invoker = await mount({version: '5.2.0', advisories});

  expect(invoker?.textContent).toContain('High');
  expect(invoker?.textContent).toContain('3 security fixes in 5.2.0');
  expectShield(invoker!);

  const rows = [...container!.querySelectorAll('li')];
  expect(
    rows.map((row) => row.querySelector('a')?.textContent?.trim())
  ).toEqual([
    expect.stringContaining('GHSA-high'),
    expect.stringContaining('GHSA-medium'),
    expect.stringContaining('GHSA-low'),
  ]);
  expect(
    rows.map((row) =>
      row.querySelector('.security-advisories__severity')?.textContent?.trim()
    )
  ).toEqual(['High', 'Moderate', 'Low']);
  expect(rows[0]!.querySelector('a')?.getAttribute('href')).toBe(
    'https://github.com/acme/widgets/security/advisories/GHSA-high'
  );
});

it('doesn’t link draft advisories, which have no URL', async () => {
  await mount({
    version: '5.2.0',
    advisories: [
      {...advisory('critical', 'GHSA-draft', '< 5.2.0'), url: null},
      advisory('high', 'GHSA-high', '< 5.2.0'),
    ],
  });

  const rows = [...container!.querySelectorAll('li')];
  expect(rows[0]!.querySelector('a')).toBeNull();
  expect(
    rows[0]!.querySelector('.security-advisories__id')?.textContent?.trim()
  ).toBe('GHSA-draft');
  expect(rows[1]!.querySelector('a')?.getAttribute('href')).toBe(
    'https://github.com/acme/widgets/security/advisories/GHSA-high'
  );
});

it('shows only the affected ranges for the release’s major version, or all of them when none match', async () => {
  await mount({version: '5.2.0', advisories});

  const affects = [...container!.querySelectorAll('li')].map((row) =>
    row.textContent!.match(/Affects (.*)$/m)?.[1]?.trim()
  );
  expect(affects).toEqual([
    '>= 5.0.0, < 5.2.0',
    '>= 5.0.0-RC1, < 5.1.0 or >= 5.1.0, < 5.2.0',
    '>= 3.0.0, < 3.9.1',
  ]);
});

it('joins the affected ranges in the interface language, not the formatting locale’s', async () => {
  const craft = window.Craft;
  window.Craft = {
    ...craft,
    language: 'en',
    formattingLocale: 'de-DE',
  } as typeof window.Craft;

  try {
    await mount({version: '5.2.0', advisories});

    expect(container!.textContent).toContain(
      '>= 5.0.0-RC1, < 5.1.0 or >= 5.1.0, < 5.2.0'
    );
  } finally {
    window.Craft = craft;
  }
});

it('returns focus to the badge when Escape or the close button closes it', async () => {
  const invoker = await mount({version: '5.2.0', advisories});
  const popover = container!.querySelector('craft-popover')!;

  await userEvent.click(invoker!);
  await expect.poll(() => popover.open).toBe(true);
  expect(invoker?.getAttribute('aria-expanded')).toBe('true');

  container!.querySelector<HTMLElement>('li a')!.focus();
  await userEvent.keyboard('{Escape}');
  await expect.poll(() => popover.open).toBe(false);
  expect(document.activeElement).toBe(invoker);

  await userEvent.click(invoker!);
  await expect.poll(() => popover.open).toBe(true);
  const close = container!.querySelector<HTMLElement>(
    '[slot="content"] craft-button'
  )!;
  await userEvent.click(close);
  await expect.poll(() => popover.open).toBe(false);
  expect(document.activeElement).toBe(invoker);

  await userEvent.click(invoker!);
  await expect.poll(() => popover.open).toBe(true);
  // Inside the test frame, which is 414px wide, and clear of the popover.
  await userEvent.click(document.body, {
    position: {x: 10, y: window.innerHeight - 10},
  });
  await expect.poll(() => popover.open).toBe(false);
});

it('keeps a plain Critical badge for a critical release without advisories', async () => {
  const invoker = await mount({
    version: '5.2.0',
    critical: true,
    advisories: [],
  });

  expect(invoker).toBeNull();
  expect(container!.querySelector('craft-popover')).toBeNull();
  const badge = container!.querySelector('.security-advisories__critical');
  expect(badge?.getAttribute('data-color')).toBe('red');
  expect(badge?.textContent?.trim()).toBe('Critical');
  expectShield(badge!);
});
