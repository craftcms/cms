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

it('truncates a long job description to one line within the nav', async () => {
  document.body.innerHTML = `
    <craft-nav-list style="display: block; inline-size: 216px">
      <cp-queue-indicator></cp-queue-indicator>
    </craft-nav-list>
  `;
  const list = document.querySelector('craft-nav-list')!;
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
  };
  await indicator.updateComplete;
  const item = indicator.shadowRoot!.querySelector('craft-nav-item')!;
  await (item as unknown as {updateComplete: Promise<boolean>}).updateComplete;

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
