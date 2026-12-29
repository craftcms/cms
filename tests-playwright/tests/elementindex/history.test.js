/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');
const util = require('util');
const exec = util.promisify(require('child_process').exec);

test.beforeAll(async ({craftSetup}) => {
  await craftSetup.cleanAll();
  await craftSetup.loadFixture('Entry');

  // The “History” volume: Animals (with Cats) and Plants
  await exec(
    `${craftSetup.dockerCli} ${craftSetup.craftCli} exec "require '/var/www/repos/repo/tests-playwright/scripts/history-volume.php'"`,
    {cwd: craftSetup.cwd}
  );
});

const folder = (page, name) =>
  page.locator(`.elements [data-folder-name="${name}"] a.label-link`);

const currentStep = (page) => page.locator('a.current-step:not(.modal a)');

const historyLength = (page) => page.evaluate(() => history.length);

async function openFolder(page, name) {
  await folder(page, name).click();
  await expect(currentStep(page)).toHaveText(name);
}

async function expectRoot(page) {
  await expect(page).toHaveURL(/\/assets\/history(\?|$)/);
  await expect(currentStep(page)).toHaveAttribute('aria-label', 'History root');
  await expect(folder(page, 'Animals')).toBeVisible();
  await expect(folder(page, 'Plants')).toBeVisible();
}

async function expectAnimals(page) {
  await expect(page).toHaveURL(/\/assets\/history\/Animals(\?|$)/);
  await expect(currentStep(page)).toHaveText('Animals');
  await expect(folder(page, 'Cats')).toBeVisible();
}

async function expectCats(page) {
  await expect(page).toHaveURL(/\/assets\/history\/Animals\/Cats(\?|$)/);
  await expect(currentStep(page)).toHaveText('Cats');
}

test.describe('Asset folders', () => {
  test.beforeEach(async ({page}) => {
    await page.goto('./assets/history');
    await expect(folder(page, 'Animals')).toBeVisible();
  });

  test('Back and Forward move between folders and the volume root', async ({
    page,
  }) => {
    await openFolder(page, 'Animals');
    await openFolder(page, 'Cats');
    await expectCats(page);

    await page.goBack();
    await expectAnimals(page);

    await page.goBack();
    await expectRoot(page);

    await page.goForward();
    await expectAnimals(page);

    await page.goForward();
    await expectCats(page);
  });

  test('A fresh visit reopens the last folder', async ({page}) => {
    await openFolder(page, 'Animals');
    await page.goto('./dashboard');
    await page.goto('./assets/history');
    await expectAnimals(page);
  });

  test('Breadcrumbs add history entries', async ({page}) => {
    await openFolder(page, 'Animals');
    await openFolder(page, 'Cats');

    await page
      .locator('nav[aria-label="Volume path"] a', {hasText: 'Animals'})
      .click();
    await expectAnimals(page);

    await page.goBack();
    await expectCats(page);
  });

  test('Going back to the volume root keeps the thumbs view', async ({
    page,
  }) => {
    const thumbsBtn = page.locator('#toolbar button[data-view="thumbs"]');
    await thumbsBtn.click();
    await expect(page.locator('.elements .thumbsview')).toBeVisible();

    await openFolder(page, 'Animals');
    await page.goBack();

    await expectRoot(page);
    await expect(page.locator('.elements .thumbsview')).toBeVisible();
    await expect(page.locator('.elements table')).toHaveCount(0);
    await expect(thumbsBtn).toHaveAttribute('aria-pressed', 'true');
  });

  test('Folder selector modals don’t add history entries', async ({page}) => {
    await openFolder(page, 'Animals');
    const length = await historyLength(page);
    const url = page.url();

    await page.getByRole('button', {name: 'Folder actions'}).click();
    await page.getByRole('button', {name: 'Move folder'}).click();

    const modal = page.locator('.modal.elementselectormodal:visible');
    await modal
      .locator('[data-folder-name="Plants"] a.label-link')
      .first()
      .click();
    await expect(modal.locator('a.current-step')).toHaveText('Plants');
    await modal.getByRole('button', {name: 'Cancel'}).click();

    expect(await historyLength(page)).toBe(length);
    expect(page.url()).toBe(url);
    await expect(currentStep(page)).toHaveText('Animals');
  });
});

test.describe('Asset filters', () => {
  const filenames = (page) =>
    page
      .locator('.elements .element[data-filename]')
      .evaluateAll((els) => els.map((el) => el.dataset.filename).sort());

  const subfoldersCheckbox = (page) => page.getByLabel('Search in subfolders');

  async function openFilterHud(page) {
    await page.getByRole('button', {name: 'Filter results'}).click();
    const hud = page.locator('.element-filter-hud:visible');
    await expect(hud).toBeVisible();
    return hud;
  }

  test.beforeEach(async ({page}) => {
    await page.goto('./assets/history');
    await expect(folder(page, 'Animals')).toBeVisible();
  });

  test('Filters can include files in subfolders', async ({page}) => {
    await expect(subfoldersCheckbox(page)).toBeHidden();

    // Filename begins with “red”
    const hud = await openFilterHud(page);
    await hud.getByRole('combobox', {name: 'Add a filter'}).click();
    await page.getByRole('option', {name: 'Filename', exact: true}).click();
    await hud
      .locator('.condition-rule select[name$="[operator]"]')
      .selectOption('bw');
    await expect(
      hud.locator('.condition-rule input[name$="[type]"]')
    ).toHaveValue(/"operator":"bw"/);
    await hud.locator('.condition-rule input[name$="[value]"]').fill('red');
    await hud.getByRole('button', {name: 'Apply'}).click();

    // Without subfolders
    await expect(subfoldersCheckbox(page)).toBeVisible();
    await expect(subfoldersCheckbox(page)).not.toBeChecked();
    await expect.poll(() => filenames(page)).toEqual(['red-root.txt']);
    await expect(folder(page, 'Animals')).toBeVisible();

    // Folders without subfolders don’t get the checkbox
    await openFolder(page, 'Plants');
    await expect.poll(() => filenames(page)).toEqual(['red-plant.txt']);
    await expect(subfoldersCheckbox(page)).toBeHidden();
    await page.goBack();
    await expect(subfoldersCheckbox(page)).toBeVisible();

    // With subfolders, only the matching files are listed
    await page.getByText('Search in subfolders').click();
    await expect(subfoldersCheckbox(page)).toBeChecked();
    await expect
      .poll(() => filenames(page))
      .toEqual(['red-cat.txt', 'red-plant.txt', 'red-root.txt']);
    await expect(page.locator('.elements [data-folder-name]')).toHaveCount(0);

    // Clearing the filter hides the checkbox
    await (
      await openFilterHud(page)
    )
      .getByRole('button', {name: 'Clear'})
      .click();
    await expect(subfoldersCheckbox(page)).toBeHidden();
    await expect
      .poll(() => filenames(page))
      .toEqual(['blue-root.txt', 'red-root.txt']);
    await expect(folder(page, 'Animals')).toBeVisible();
  });
});

test.describe('Entry sources', () => {
  const source = (page, label) =>
    page.locator(`#sidebar a[data-label="${label}"]`);

  test.beforeEach(async ({page}) => {
    await page.goto('./entries');
    await expect(source(page, 'All entries')).toHaveClass(/\bsel\b/);
  });

  test('Back and Forward move between sources', async ({page}) => {
    await source(page, 'Test 1').click();
    await expect(page).toHaveURL(/\/entries\/test1\?/);

    await source(page, 'Test Sorting').click();
    await expect(page).toHaveURL(/\/entries\/testSorting\?/);

    // Searching only replaces the current entry
    const length = await historyLength(page);
    await page.locator('#toolbar .search-container input').fill('foo');
    await expect(page).toHaveURL(/search=foo/);
    expect(await historyLength(page)).toBe(length);

    await page.goBack();
    await expect(page).toHaveURL(/\/entries\/test1\?/);
    await expect(source(page, 'Test 1')).toHaveClass(/\bsel\b/);
    await expect(page).not.toHaveURL(/search=/);
    await expect(page.locator('#toolbar .search-container input')).toHaveValue(
      ''
    );

    await page.goBack();
    await expect(page).toHaveURL(/\/entries\?/);
    await expect(source(page, 'All entries')).toHaveClass(/\bsel\b/);

    await page.goForward();
    await expect(page).toHaveURL(/\/entries\/test1\?/);
    await expect(source(page, 'Test 1')).toHaveClass(/\bsel\b/);

    await page.goForward();
    await expect(page).toHaveURL(/\/entries\/testSorting\?/);
    await expect(source(page, 'Test Sorting')).toHaveClass(/\bsel\b/);

    // The search the source was left with comes back too
    await expect(page).toHaveURL(/search=foo/);
    await expect(page.locator('#toolbar .search-container input')).toHaveValue(
      'foo'
    );
  });

  test('Back restores the status the source was left with', async ({page}) => {
    const statusBtn = page.locator('#toolbar .statusmenubtn');

    await source(page, 'Test 1').click();
    await expect(page).toHaveURL(/\/entries\/test1\?/);

    await statusBtn.click();
    await page.locator('.menu:visible a[data-status="disabled"]').click();
    await expect(page).toHaveURL(/status=disabled/);

    await page.goBack();
    await expect(page).toHaveURL(/\/entries\?/);
    await expect(page).not.toHaveURL(/status=/);
    await expect(source(page, 'All entries')).toHaveClass(/\bsel\b/);
    await expect(statusBtn).toHaveText('All');
  });

  test('Newer navigation cancels a source selection still loading', async ({
    page,
  }) => {
    // Hold each source's attribute info until the test releases it
    let release;
    await page.route(/source-attribute-info/, async (route) => {
      await new Promise((resolve) => (release = resolve));
      await route.continue();
    });

    // Clicking the shown source again cancels it
    await source(page, 'Test 1').click();
    await expect.poll(() => typeof release).toBe('function');
    await source(page, 'All entries').click();
    release();
    await page.waitForTimeout(500);
    await expect(source(page, 'All entries')).toHaveClass(/\bsel\b/);
    await expect(page).toHaveURL(/\/entries\?/);

    // So does Back, which highlights the shown source again
    release = undefined;
    await source(page, 'Test Sorting').click();
    await expect.poll(() => typeof release).toBe('function');
    await page.goBack();
    await expect(source(page, 'All entries')).toHaveClass(/\bsel\b/);
    release();
    await page.waitForTimeout(500);
    await expect(source(page, 'All entries')).toHaveClass(/\bsel\b/);
    await expect(source(page, 'Test Sorting')).not.toHaveClass(/\bsel\b/);
    await expect(page).toHaveURL(/\/entries\?/);
  });

  test('Back across sources keeps the Trashed status', async ({page}) => {
    const statusBtn = page.locator('#toolbar .statusmenubtn');
    const selectTrashed = async () => {
      await statusBtn.click();
      await page.locator('.menu:visible a[data-trashed]').click();
      await expect(page).toHaveURL(/status=trashed/);
    };

    await source(page, 'Test 1').click();
    await expect(page).toHaveURL(/\/entries\/test1\?/);
    await selectTrashed();

    await source(page, 'Test Sorting').click();
    await expect(page).toHaveURL(/\/entries\/testSorting\?/);
    await selectTrashed();

    await page.goBack();
    await expect(page).toHaveURL(/\/entries\/test1\?.*status=trashed/);
    await expect(source(page, 'Test 1')).toHaveClass(/\bsel\b/);
    await expect(statusBtn).toHaveText('Trashed');
  });
});
