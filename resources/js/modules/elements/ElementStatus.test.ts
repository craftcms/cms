import {createApp, h, nextTick} from 'vue';
import {afterEach, describe, expect, it} from 'vite-plus/test';
import '@craftcms/ui/components/indicator/indicator';
import ElementStatus from './ElementStatus.vue';

let teardown: (() => void) | undefined;

type ElementStatusProps = InstanceType<typeof ElementStatus>['$props'];

type Indicator = HTMLElement & {fill: string; appearance?: string};

async function indicatorFor(props: ElementStatusProps): Promise<Indicator> {
  const container = document.createElement('div');
  document.body.append(container);

  const app = createApp({render: () => h(ElementStatus, props)});
  app.mount(container);

  teardown = () => {
    app.unmount();
    container.remove();
  };

  await nextTick();

  return container.querySelector('craft-indicator') as Indicator;
}

afterEach(() => {
  teardown?.();
  teardown = undefined;
});

describe('ElementStatus', () => {
  it.each([
    ['live', 'live'],
    ['enabled', 'enabled'],
    ['active', 'enabled'],
    ['expired', 'expired'],
    ['suspended', 'expired'],
    ['pending', 'pending'],
    ['disabled', 'disabled'],
    ['inactive', 'disabled'],
  ])('fills a %s dot with the %s status colors', async (value, fill) => {
    expect((await indicatorFor({value})).fill).toBe(fill);
  });

  it('fills a warning dot with the warning variant', async () => {
    expect((await indicatorFor({value: 'warning'})).fill).toBe('warning');
  });

  it.each(['success', 'danger', 'info'])(
    'fills a %s dot with that variant',
    async (value) => {
      expect((await indicatorFor({value})).fill).toBe(value);
    }
  );

  it('fills a palette color status with that color', async () => {
    expect((await indicatorFor({value: 'orange'})).fill).toBe('orange');
  });

  it('prefers an explicit color over the value', async () => {
    const indicator = await indicatorFor({
      value: 'processing',
      color: {value: 'violet'},
    });

    expect(indicator.fill).toBe('violet');
  });

  it('leaves an unrecognized status on the default fill', async () => {
    expect((await indicatorFor({value: 'archived'})).fill).toBe(
      'var(--c-color-border-normal)'
    );
  });

  it('fills the “all” option with a gradient', async () => {
    expect((await indicatorFor({value: '', label: 'All'})).fill).toContain(
      'linear-gradient'
    );
  });
});
