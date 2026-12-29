/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

let sectionName = 'My New Channel';
let sectionHandle = 'myNewChannel';

test.describe('Sections - Page', () => {
  // Make sure we start each test on the sections page
  test.beforeEach(async ({page}) => {
    await page.goto('./settings/sections');
  });

  // Check if the sections page shows empty sections message
  test('Check empty sections page', async ({page, baseURL}) => {
    const zilch = page.locator('#content .zilch:visible p');
    await expect(zilch).toHaveText('No sections exist yet.');
  });

  // Check if new section page loads
  test('New section page', async ({page, baseURL}) => {
    const newButtonSelector = '#header #action-buttons a.submit';
    const newSectionButton = page.locator(newButtonSelector);
    await expect(newSectionButton).toHaveText('New section');
    await page.click(newButtonSelector);
    await expect(page).toHaveURL(
      new URL('./settings/sections/new', baseURL).href
    );

    const fields = [
      page.locator('#content input#name'),
      page.locator('#content input#handle'),
      page.locator('#content button#enableVersioning'),
      page.locator('#content select#type'),
    ];

    for (let i = 0; i < fields.length; i++) {
      await expect(fields[i]).toBeEditable();
    }
  });

  // Check that repeated submits don't send duplicate requests
  // details: https://github.com/craftcms/cms/issues/1972
  test('Ignore repeated submits', async ({page}) => {
    await page.goto('./settings/sections/new');
    await page.fill('#content input#name', sectionName);

    // Hold the POST response, so each submit happens while the first one is loading
    let posts = 0;
    await page.route('**/settings/sections/new', async (route) => {
      if (route.request().method() === 'POST') {
        posts++;
        await new Promise((resolve) => setTimeout(resolve, 1000));
      }
      // The request is aborted if another submit replaced it
      await route.continue().catch(() => {});
    });

    const responsePromise = page.waitForResponse(
      (response) => response.request().method() === 'POST'
    );
    await page.keyboard.press('ControlOrMeta+s');
    await page.keyboard.press('ControlOrMeta+s');
    await page.click('#main-form button[type=submit]', {noWaitAfter: true});
    await responsePromise;
    await page.waitForLoadState();

    expect(posts).toBe(1);
  });

  // Forms can opt out of the repeated submit lock, such as ones that download a file
  test('Allow repeated submits with data-allow-resubmit', async ({page}) => {
    await page.goto('./settings/sections/new');
    await page.fill('#content input#name', sectionName);
    await page.locator('#main-form').evaluate((form) => {
      form.setAttribute('data-allow-resubmit', '');
    });

    // Hold each POST, then drop it, so the section isn't saved
    let posts = 0;
    await page.route('**/settings/sections/new', async (route) => {
      if (route.request().method() !== 'POST') {
        await route.continue();
        return;
      }
      posts++;
      await new Promise((resolve) => setTimeout(resolve, 1000));
      await route.abort().catch(() => {});
    });

    // Wait for the first POST, so the second navigation doesn't cancel it
    await page.keyboard.press('ControlOrMeta+s');
    await expect.poll(() => posts).toBe(1);
    await page.keyboard.press('ControlOrMeta+s');
    await expect.poll(() => posts).toBe(2);
  });

  // Submit buttons' formmethod and formtarget override the form's
  test('Respect submit buttons’ method and target overrides', async ({
    page,
  }) => {
    await page.goto('./settings/sections/new');

    // Hold each test POST until the end, then drop it, so it never replaces the page
    const posts = {};
    let release;
    const held = new Promise((resolve) => (release = resolve));
    await page.context().route('**/repeated-submit-test/*', async (route) => {
      const name = new URL(route.request().url()).pathname.split('/').pop();
      if (route.request().method() === 'POST') {
        posts[name] = (posts[name] ?? 0) + 1;
      }
      if (name !== 'new-tab') {
        await held;
      }
      await route.abort().catch(() => {});
    });

    await page.evaluate(() => {
      document.body.insertAdjacentHTML(
        'beforeend',
        `<form method="post" action="/repeated-submit-test/new-tab">
          <button id="new-tab-btn" formtarget="_blank">New tab</button>
        </form>
        <form method="get" action="/repeated-submit-test/post-override" target="_TOP">
          <button id="post-override-btn" formmethod="post">Post</button>
        </form>`
      );
    });

    // Record whether each submit was cancelled, after Craft's listener runs.
    // The page can't be evaluated while its navigation is held, so it reports.
    const submitsPrevented = [];
    await page.exposeFunction('recordSubmit', (prevented) =>
      submitsPrevented.push(prevented)
    );
    await page.evaluate(() => {
      window.addEventListener('submit', (ev) => {
        window.recordSubmit(ev.defaultPrevented);
      });
    });

    // A POST that opens in a new tab doesn't lock the page
    const popupPromise = page.waitForEvent('popup');
    await page.click('#new-tab-btn');
    await (await popupPromise).close();

    // A GET form submitted as a POST to the current tab does. Leave a gap, so
    // the second navigation couldn't cancel the first.
    await page.evaluate(() => {
      const btn = document.getElementById('post-override-btn');
      btn.click();
      setTimeout(() => btn.click(), 300);
    });

    await expect.poll(() => submitsPrevented).toEqual([false, false, true]);
    expect(posts).toEqual({'new-tab': 1, 'post-override': 1});
    release();
  });

  // Staying on the page at the unsaved changes prompt can't leave it locked
  test('Release the lock when staying on the page', async ({page}) => {
    await page.goto('./settings/sections/new');
    // Changes the primary form, so leaving the page asks first
    await page.fill('#content input#name', sectionName);

    let posts = 0;
    await page.route('**/settings/sections/new', async (route) => {
      if (route.request().method() !== 'POST') {
        await route.continue();
        return;
      }
      posts++;
      await route.abort();
    });

    await page.evaluate(() => {
      document.body.insertAdjacentHTML(
        'beforeend',
        `<form method="post" action="/repeated-submit-test/other">
          <button id="other-btn">Other</button>
        </form>`
      );
    });

    const dialogPromise = page.waitForEvent('dialog');
    await page.click('#other-btn', {noWaitAfter: true});
    const dialog = await dialogPromise;
    expect(dialog.type()).toBe('beforeunload');
    await dialog.dismiss();

    await page.keyboard.press('ControlOrMeta+s');
    await expect.poll(() => posts).toBe(1);
  });

  // Delta forms submit a generated form, which needs the opt-out too
  test('Allow repeated submits for delta forms with data-allow-resubmit', async ({
    page,
  }) => {
    await page.goto('./settings/sections/new');

    // The generated form posts to the current URL
    let posts = 0;
    await page.route('**/settings/sections/new', async (route) => {
      if (route.request().method() !== 'POST') {
        await route.continue();
        return;
      }
      posts++;
      await new Promise((resolve) => setTimeout(resolve, 1000));
      await route.abort().catch(() => {});
    });

    await page.evaluate(() => {
      document.body.insertAdjacentHTML(
        'beforeend',
        `<form id="delta-form" method="post" data-confirm-unload data-delta data-allow-resubmit>
          <input type="hidden" name="foo" value="bar">
        </form>`
      );
      Craft.cp.initSpecialForms();
      const form = document.getElementById('delta-form');
      form.requestSubmit();
      setTimeout(() => form.requestSubmit(), 100);
    });

    await expect.poll(() => posts).toBe(2);
  });
});

test.describe('Sections - New', () => {
  // Check if we can add a new channel section and create entry type for it on the fly
  test('Create new channel', async ({page, baseURL}) => {
    await page.goto('./settings/sections/new');

    await page.fill('#content input#name', sectionName);
    await expect(page.locator('#content input#handle')).toHaveValue(
      sectionHandle
    );
    await expect(page.locator('#content select#type')).toHaveValue('channel');
    await expect(page.locator('#content #entry-types .components')).toBeEmpty();

    await page.click('#content #entry-types .create-btn');

    await expect(page.locator('.cp-screen.slideout')).toBeVisible();

    let slideoutId = await page
      .locator('.cp-screen.slideout')
      .getAttribute('id');
    let slideout = page.locator('#' + slideoutId);

    await slideout.getByLabel('Name').fill('Channel Entry Type');
    await expect(slideout.getByLabel('Handle')).toHaveValue('channelEntryType');

    await page.click('#' + slideoutId + ' .so-footer .btn.submit');

    await expect(
      page.locator('#content #entry-types .components')
    ).toContainText('Channel Entry Type');

    await page.click('#action-buttons button.menubtn');
    await page.click(
      '#form-action-menu a:has-text("Save and continue editing")'
    );

    const urlRegExp = new RegExp(/settings\/sections\/\d+?$/, 'i');
    await expect(page).toHaveURL(urlRegExp);
    await expect(page.locator('h1')).toHaveText(sectionName);
  });

  // Check if we can see the newly created section on the sections page
  test('Check sections page with content', async ({page, baseURL}) => {
    await page.goto('./settings/sections');

    let sectionsTable = page.locator(
      '#content #sections-vue-admin-table .vuetable'
    );
    await expect(sectionsTable).toBeVisible();
    await expect(sectionsTable).toContainText(sectionName);
    await expect(sectionsTable).toContainText(sectionHandle);
  });
});
