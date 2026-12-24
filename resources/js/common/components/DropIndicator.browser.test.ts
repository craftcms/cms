import '../../../css/cp.css';
import {createApp, h, nextTick, type App} from 'vue';
import {afterEach, expect, it} from 'vite-plus/test';
import {cdp, page} from 'vite-plus/test/browser';
import {contrast} from '../../../../packages/craftcms-ui/test/contrast';
import {pixels} from '../../../../packages/craftcms-ui/test/pixels';
import DropIndicator from './DropIndicator.vue';

let app: App | undefined;

afterEach(async () => {
  app?.unmount();
  document.body.innerHTML = '';
  await cdp().send('Emulation.setEmulatedMedia', {features: []});
});

it('draws its line where it can be seen in forced colors', async () => {
  // Small enough that the test frame isn't scaled to fit, which pixels() needs.
  await page.viewport(414, 720);
  await cdp().send('Emulation.setEmulatedMedia', {
    features: [{name: 'forced-colors', value: 'active'}],
  });
  // The line is centered on the box's edge, so the capture has room around it.
  const frame = document.createElement('div');
  frame.style.padding = '20px';
  const box = document.createElement('div');
  box.style.cssText =
    'position: relative; inline-size: 200px; block-size: 40px';
  frame.append(box);
  document.body.append(frame);
  app = createApp({
    setup: () => () => h(DropIndicator, {edge: 'bottom', contained: true}),
  });
  app.mount(box);
  await nextTick();

  const line = box.querySelector('.drop-indicator')!.getBoundingClientRect();
  expect(line.height).toBeGreaterThan(0);
  const shot = await pixels(frame);
  const middle = line.left + line.width / 2;

  expect(
    contrast(
      shot.atPoint(middle, line.top + line.height / 2),
      shot.atPoint(middle, line.top - 10)
    )
  ).toBeGreaterThanOrEqual(3);
});
