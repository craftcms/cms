import {LitElement, html} from 'lit';
import {afterEach, describe, expect, it} from 'vite-plus/test';
import {HasSlotController} from './slot';
import {mutate} from '../../test/mutations';

class SlotHost extends LitElement {
  readonly hasSlot = new HasSlotController(
    this,
    HasSlotController.DEFAULT_SLOT,
    'footer'
  );

  renderCount = 0;

  override render() {
    this.renderCount++;
    return html`<slot></slot><slot name="footer"></slot>`;
  }
}

customElements.define('test-slot-host', SlotHost);

async function createHost(innerHTML = ''): Promise<SlotHost> {
  const host = document.createElement('test-slot-host') as SlotHost;
  host.innerHTML = innerHTML;
  document.body.append(host);
  await host.updateComplete;
  return host;
}

afterEach(() => {
  document.body.innerHTML = '';
});

describe('HasSlotController', () => {
  it('detects a named slot', async () => {
    const host = await createHost('<div slot="footer">Footer</div>');
    expect(host.hasSlot.test('footer')).toBe(true);
  });

  it('reports an empty named slot', async () => {
    const host = await createHost('<div slot="other">Other</div>');
    expect(host.hasSlot.test('footer')).toBe(false);
  });

  it('only counts direct children', async () => {
    const host = await createHost(
      '<div><span slot="footer">Nested</span></div>'
    );
    expect(host.hasSlot.test('footer')).toBe(false);
  });

  it('detects default slot text and elements', async () => {
    expect((await createHost('Text')).hasSlot.test('[default]')).toBe(true);
    expect((await createHost('<p>Text</p>')).hasSlot.test('[default]')).toBe(
      true
    );
  });

  it('ignores whitespace and named slot content for the default slot', async () => {
    const host = await createHost('  <div slot="footer">Footer</div>  ');
    expect(host.hasSlot.test(HasSlotController.DEFAULT_SLOT)).toBe(false);
  });

  it('re-renders when a tracked slot gains or loses content', async () => {
    const host = await createHost();
    const rendersBefore = host.renderCount;

    const footer = document.createElement('div');
    footer.slot = 'footer';
    await mutate(host, () => host.append(footer));
    expect(host.hasSlot.test('footer')).toBe(true);
    expect(host.renderCount).toBe(rendersBefore + 1);

    await mutate(host, () => footer.remove());
    expect(host.hasSlot.test('footer')).toBe(false);
    expect(host.renderCount).toBe(rendersBefore + 2);
  });

  it('re-renders when a child is re-slotted in place', async () => {
    const host = await createHost('<div slot="other">Footer</div>');
    const rendersBefore = host.renderCount;

    await mutate(host, () => {
      host.querySelector('div')!.slot = 'footer';
    });

    expect(host.renderCount).toBe(rendersBefore + 1);
  });

  it('does not re-render when presence is unchanged', async () => {
    const host = await createHost('<div slot="footer">Footer</div>');
    const rendersBefore = host.renderCount;

    await mutate(host, () => {
      host.querySelector('div')!.textContent = 'Updated';
      host.append(
        Object.assign(document.createElement('div'), {slot: 'other'})
      );
    });

    expect(host.renderCount).toBe(rendersBefore);
  });

  it('stops observing once disconnected', async () => {
    const host = await createHost();
    host.remove();
    const rendersBefore = host.renderCount;

    await mutate(host, () => {
      host.append(
        Object.assign(document.createElement('div'), {slot: 'footer'})
      );
    });

    expect(host.renderCount).toBe(rendersBefore);
  });
});
