import {createApp, type App, type Slots} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {http as inertiaHttp} from '@inertiajs/core';
import {http} from '@craftcms/ui/utilities/api/http';
import {announcement} from '@/common/announcer';
import Install from './Install.vue';
import '../../../css/cp.css';

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  Head: {render: () => null},
  Deferred: {
    props: ['data'],
    render(this: {$slots: Slots}) {
      return this.$slots.default?.();
    },
  },
  usePage: () => ({
    props: {baseUrlTextExpanderTriggers: [], languageOptions: []},
  }),
}));

vi.mock('@/common/components/Modal.vue', () => ({
  default: {
    inheritAttrs: false,
    render(this: {$slots: Slots}) {
      return this.$slots.default?.();
    },
  },
}));

let app: App;

const dbDefaults = {
  sqlite: {database: 'database.sqlite'},
  mysql: {host: '127.0.0.1', port: '3306', database: '', username: 'root'},
  mariadb: {database: ''},
  pgsql: {database: ''},
};

function mountInstall(props: Record<string, unknown> = {}): void {
  const host = document.createElement('div');
  document.body.append(host);
  app = createApp(Install, {
    showDbScreen: true,
    dbConfig: {driver: 'sqlite'},
    dbDefaults,
    licenseHtml: '<p>License terms</p>',
    localeOptions: [{id: 'en-US', name: 'English', selected: true}],
    defaultSystemName: 'Original site',
    defaultSiteUrl: 'https://example.test',
    defaultSiteLanguage: 'en-US',
    ...props,
  });
  app.mount(host);
}

/** Fails the validation requests whose URL ends with a key of `errorsByStep`. */
function respondToValidation(
  errorsByStep: Record<string, Record<string, string[]>> = {}
): void {
  vi.spyOn(inertiaHttp.getClient(), 'request').mockImplementation(
    async ({url}) => {
      const step = Object.keys(errorsByStep).find((key) => url.endsWith(key));

      return step
        ? {
            status: 422,
            data: JSON.stringify({
              message: 'Invalid',
              errors: errorsByStep[step],
            }),
            headers: {},
          }
        : {status: 200, data: '{}', headers: {}};
    }
  );
}

async function completeAccountStep(): Promise<void> {
  await page.getByRole('button', {name: 'Install Craft CMS'}).click();
  await page.getByRole('button', {name: 'Got it'}).click();
  await page
    .getByRole('textbox', {name: 'Username Required', exact: true})
    .fill('owner');
  await page
    .getByRole('textbox', {name: 'Email Required', exact: true})
    .fill('owner@example.test');
  await page.getByLabelText('Password').fill('long-enough-password');
  await page.getByRole('button', {name: 'Next', exact: true}).click();
}

afterEach(() => {
  app?.unmount();
  announcement.value = null;
  document.body.innerHTML = '';
  vi.restoreAllMocks();
});

it.each([false, true])(
  'submits database settings only when database setup is shown (%s)',
  async (showDbScreen) => {
    respondToValidation();
    const installRequest = vi
      .spyOn(http, 'request')
      .mockImplementation(() => new Promise(() => {}));

    mountInstall({showDbScreen});
    await completeAccountStep();

    if (showDbScreen) {
      await page
        .getByRole('textbox', {name: 'Database File Path'})
        .fill('custom.sqlite');
      await page
        .getByRole('textbox', {name: 'Prefix', exact: true})
        .fill('cms_');
      await page.getByRole('button', {name: 'Next', exact: true}).click();
    }

    await expect
      .element(page.getByRole('heading', {name: 'Set up your site'}))
      .toHaveFocus();
    await page.getByRole('textbox', {name: 'System Name'}).fill('New site');
    if (showDbScreen) {
      await page.getByRole('button', {name: 'Finish up'}).click();
    } else {
      await userEvent.keyboard('{Enter}');
    }

    await expect.poll(() => installRequest.mock.calls.length).toBe(1);
    await expect
      .element(page.getByRole('heading', {name: 'Installing Craft CMS…'}))
      .toHaveFocus();
    const payload = JSON.parse(
      JSON.stringify(installRequest.mock.calls[0]![0].data)
    );
    expect(payload.account).toEqual({
      username: 'owner',
      email: 'owner@example.test',
      password: 'long-enough-password',
    });
    expect(payload.site).toEqual({
      name: 'New site',
      baseUrl: 'https://example.test',
      language: 'en-US',
      timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
    });
    if (showDbScreen) {
      expect(payload.db).toEqual({
        driver: 'sqlite',
        database: 'custom.sqlite',
        prefix: 'cms_',
      });
    } else {
      expect(payload).not.toHaveProperty('db');
    }
  }
);

it('marks the current step', async () => {
  respondToValidation();
  mountInstall();
  await completeAccountStep();

  await expect
    .element(page.getByRole('heading', {name: 'Connect to your database'}))
    .toHaveFocus();
  await expect
    .element(page.getByRole('listitem').filter({hasText: 'Database'}))
    .toHaveAttribute('aria-current', 'step');
  await expect
    .element(page.getByRole('listitem').filter({hasText: 'Account'}))
    .not.toHaveAttribute('aria-current');
});

it.each([
  ['server', 'Host'],
  ['user', 'Username'],
])(
  'focuses the %s connection error’s field and describes it with the error',
  async (key, label) => {
    const message = `PDO exception: ${key} failed`;
    respondToValidation({'validate-db': {[key]: [message]}});
    mountInstall({dbConfig: {driver: 'mysql'}});
    await completeAccountStep();
    await page.getByRole('button', {name: 'Next', exact: true}).click();

    const field = page.getByRole('textbox', {name: label, exact: true});
    await expect.element(field).toHaveFocus();
    await expect.element(field).toHaveAttribute('aria-invalid', 'true');
    await expect.element(field).toHaveAccessibleDescription(message);
  }
);

it('announces a database error that no field owns', async () => {
  const message = 'PDO exception: something else went wrong';
  respondToValidation({'validate-db': {'*': [message]}});
  mountInstall({dbConfig: {driver: 'mysql'}});
  await completeAccountStep();
  await page.getByRole('button', {name: 'Next', exact: true}).click();

  await expect.poll(() => announcement.value).toBe(message);
});

it('marks the required site fields and focuses the first invalid one', async () => {
  const message = 'The language is invalid.';
  respondToValidation({'validate-site': {language: [message]}});
  mountInstall({showDbScreen: false});
  await completeAccountStep();

  const name = page.getByRole('textbox', {name: 'System Name'});
  const language = page.getByRole('combobox', {name: 'Language'});
  await expect.element(name).toHaveAccessibleName('System Name Required');
  await expect.element(name).toHaveAttribute('aria-required', 'true');
  await expect.element(language).toHaveAccessibleName('Language Required');
  await expect.element(language).toHaveAttribute('aria-required', 'true');

  await page.getByRole('button', {name: 'Finish up'}).click();

  await expect.element(language).toHaveFocus();
  await expect.element(language).toHaveAttribute('aria-invalid', 'true');
  await expect.element(language).toHaveAccessibleDescription(message);
  await expect.element(name).not.toHaveAttribute('aria-invalid');
});
