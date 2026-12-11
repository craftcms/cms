import '@craftcms/ui/components/button/button';
import {afterEach, expect, it} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import {createApp, h, type App} from 'vue';
import TableActionButton from './TableActionButton.vue';

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
});

it('names a button by its label followed by its context', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () => [
      h(TableActionButton, {
        action: {label: 'Release', url: '/release/1', context: 'Import assets'},
      }),
      h(TableActionButton, {action: {label: 'Retry', url: '/retry/1'}}),
    ],
  });
  app.mount(container);

  await expect
    .element(
      page.getByRole('button', {name: 'Release Import assets', exact: true})
    )
    .toBeVisible();
  await expect
    .element(page.getByRole('button', {name: 'Retry', exact: true}))
    .toBeVisible();
});
