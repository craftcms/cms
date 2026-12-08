import {beforeEach, describe, expect, it} from 'vite-plus/test';

import './status.js';
import type CraftStatus from './status.js';

async function createStatus(
  attrs: Record<string, string> = {}
): Promise<CraftStatus> {
  const element = document.createElement('craft-status') as CraftStatus;
  for (const [name, value] of Object.entries(attrs)) {
    element.setAttribute(name, value);
  }
  document.body.append(element);
  await element.updateComplete;
  return element;
}

function dot(element: CraftStatus): HTMLElement {
  return element.shadowRoot!.querySelector('.indicator')!;
}

beforeEach(() => {
  document.body.innerHTML = '';
});

describe('craft-status', () => {
  it('draws each status in its status colors and shape', async () => {
    for (const [status, shape] of [
      ['live', 'circle'],
      ['enabled', 'circle'],
      ['pending', 'triangle'],
      ['expired', 'square'],
      ['disabled', 'circle'],
    ]) {
      const element = await createStatus({status: status!});

      expect(dot(element).getAttribute('style')).toContain(
        `var(--c-status-${status}-fill)`
      );
      expect(dot(element).classList.contains(`indicator--${shape}`)).toBe(true);
    }
  });

  /**
   * A dot with nothing to say is decoration beside the label it sits next to.
   * An unnamed `role="img"` would be announced as an image and tell a screen
   * reader user nothing.
   */
  it('is not an image when it has no status and no label', async () => {
    const element = await createStatus();

    expect(dot(element).getAttribute('role')).toBeNull();
    expect(dot(element).getAttribute('aria-label')).toBeNull();
  });

  it('announces the status when one is set', async () => {
    const element = await createStatus({status: 'live'});

    expect(dot(element).getAttribute('role')).toBe('img');
    expect(dot(element).getAttribute('aria-label')).toBe('Status: live');
  });

  it('prefers an explicit label over the status name', async () => {
    const element = await createStatus({status: 'live', label: 'Published'});

    expect(dot(element).getAttribute('aria-label')).toBe('Published');
  });
});
