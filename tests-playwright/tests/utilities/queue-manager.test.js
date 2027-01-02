/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

const job = {
  id: '123',
  description: 'Test job',
  status: 1,
  progress: 0,
  progressLabel: null,
  delay: 0,
};

// Matches action URLs with or without rewrites (`actions/...` or `?p=actions%2F...`)
const action = (name) => (url) => decodeURIComponent(url.href).includes(name);

test.beforeEach(async ({page}) => {
  await page.route(action('queue/get-job-info'), (route) =>
    route.fulfill({json: {total: 1, jobs: [job]}})
  );
  await page.route(action('queue/get-job-details'), (route) =>
    route.fulfill({json: {...job, class: 'craft\\queue\\jobs\\Test'}})
  );
  await page.goto('./utilities/queue-manager');
});

test.describe('Queue Manager', () => {
  test('Job links point to the job’s page', async ({page}) => {
    const link = page.locator('#queue-manager-utility tbody th a');
    await expect(link).toHaveText(job.description);
    await expect(link).toHaveAttribute(
      'href',
      /\/utilities\/queue-manager\/123$/
    );
    await link.focus();
    await expect(link).toBeFocused();
  });

  test('Clicking a job link shows the job without reloading', async ({
    page,
  }) => {
    await page.evaluate(() => (window.notReloaded = true));
    await page.click('#queue-manager-utility tbody th a');
    await expect(page.locator('#queue-manager-utility h2')).toHaveText(
      job.description
    );
    await expect(page).toHaveURL(/\/utilities\/queue-manager\/123$/);
    expect(await page.evaluate(() => window.notReloaded)).toBe(true);
  });

  test('Modifier-clicking a job link opens it in a new tab', async ({
    context,
    page,
  }) => {
    const [newPage] = await Promise.all([
      context.waitForEvent('page'),
      page.click('#queue-manager-utility tbody th a', {
        modifiers: ['ControlOrMeta'],
      }),
    ]);
    await expect(newPage).toHaveURL(/\/utilities\/queue-manager\/123$/);
    await expect(page.locator('#queue-manager-utility h2')).toHaveCount(0);
  });

  test('Job Release buttons can be used with the keyboard', async ({page}) => {
    let releasedId = null;
    await page.route(action('queue/release'), (route) => {
      releasedId = route.request().postDataJSON().id;
      return route.fulfill({json: {success: true}});
    });
    page.on('dialog', (dialog) => dialog.accept());

    const button = page
      .locator('#queue-manager-utility tbody')
      .getByRole('button', {name: 'Release'});
    await button.focus();
    await expect(button).toBeFocused();
    await page.keyboard.press('Enter');
    await expect.poll(() => releasedId).toBe(job.id);
  });
});
