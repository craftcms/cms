import {afterEach, expect, it} from 'vite-plus/test';
import {JobStatus} from '@/modules/queue/types';
import type {JobInfo} from '@/modules/queue/types';
import '@craftcms/ui/components/nav-list/nav-list';
import '@craftcms/ui/components/nav-item/nav-item';
import '@craftcms/ui/styles/cp.css';
import './cp-queue-indicator';

afterEach(() => {
  document.body.innerHTML = '';
});

const description =
  'Generating image transform for Summer_Exhibition_Poster_Final_Version_2026.jpg';

/** A 216px nav, as wide as the CP's, with the indicator showing a job. */
async function renderIndicator(job: Partial<JobInfo>): Promise<HTMLElement> {
  document.body.innerHTML = `
    <craft-nav-list style="display: block; inline-size: 216px">
      <cp-queue-indicator></cp-queue-indicator>
    </craft-nav-list>
  `;
  const indicator = document.querySelector(
    'cp-queue-indicator'
  ) as HTMLElement & {
    displayedJob: JobInfo | null;
    updateComplete: Promise<boolean>;
  };
  indicator.displayedJob = {
    uid: 'job',
    description,
    dateCreated: '',
    progress: 40,
    progressLabel: '1 of 3',
    status: {label: JobStatus.Reserved, value: JobStatus.Reserved},
    delay: 0,
    label: '',
    ...job,
  };
  await indicator.updateComplete;
  const item = indicator.shadowRoot!.querySelector('craft-nav-item')!;
  await (item as unknown as {updateComplete: Promise<boolean>}).updateComplete;

  return indicator;
}

it('truncates a long job description to one line within the nav', async () => {
  const indicator = await renderIndicator({});
  const list = document.querySelector('craft-nav-list')!;

  const title = indicator.shadowRoot!.querySelector<HTMLElement>('.title')!;
  const progressLabel =
    indicator.shadowRoot!.querySelector<HTMLElement>('.progress-label')!;

  expect(list.scrollWidth).toBeLessThanOrEqual(list.clientWidth);
  expect(title.getBoundingClientRect().right).toBeLessThanOrEqual(
    list.getBoundingClientRect().right + 0.5
  );
  // One line, cut off with an ellipsis, with the whole description still in
  // the DOM for screen readers.
  expect(title.getClientRects()).toHaveLength(1);
  expect(title.getBoundingClientRect().height).toBeLessThan(
    parseFloat(getComputedStyle(title).lineHeight) * 1.5
  );
  expect(title.scrollWidth).toBeGreaterThan(title.clientWidth);
  expect(getComputedStyle(title).textOverflow).toBe('ellipsis');
  expect(title.textContent).toBe(description);
  // The progress label gets its own line, below the description.
  expect(progressLabel.getBoundingClientRect().top).toBeGreaterThanOrEqual(
    title.getBoundingClientRect().bottom - 0.5
  );
});

it('keeps a truncated description’s descenders and ascenders visible', async () => {
  // The nav item trims a single-line label to its cap height.
  const indicator = await renderIndicator({
    description: 'Updating search indexes',
    progressLabel: null,
  });
  const list = document.querySelector('craft-nav-list')!;
  const title = indicator.shadowRoot!.querySelector<HTMLElement>('.title')!;
  const range = document.createRange();
  range.selectNodeContents(title);
  // The font's whole height, from its ascent to its descent.
  const text = range.getBoundingClientRect();
  expect(text.height).toBeGreaterThan(0);

  // Nothing between the text and the nav clips it top or bottom.
  for (
    let el: Element | null = title;
    el && el !== list;
    el =
      el.assignedSlot ??
      el.parentElement ??
      ((el.getRootNode() as ShadowRoot).host || null)
  ) {
    if (getComputedStyle(el).overflowY === 'visible') {
      continue;
    }
    const box = el.getBoundingClientRect();
    expect(text.top, el.className).toBeGreaterThanOrEqual(box.top - 0.5);
    expect(text.bottom, el.className).toBeLessThanOrEqual(box.bottom + 0.5);
  }
});

it('lets keyboard users reach a collapsed job’s details without queue access', async () => {
  const indicator = (await renderIndicator({})) as HTMLElement & {
    iconOnly: boolean;
    updateComplete: Promise<boolean>;
  };
  indicator.iconOnly = true;
  await indicator.updateComplete;
  const item = indicator.shadowRoot!.querySelector('craft-nav-item')!;
  await (item as unknown as {updateComplete: Promise<boolean>}).updateComplete;

  const row = item.shadowRoot!.querySelector<HTMLElement>('.nav-item')!;
  expect(row.tagName).toBe('BUTTON');
  expect(row.getAttribute('aria-label')).toContain(description);

  const tooltip = item.shadowRoot!.querySelector('craft-tooltip')!;
  row.focus({focusVisible: true} as FocusOptions);
  await expect.poll(() => tooltip.hasAttribute('open')).toBe(true);
});
