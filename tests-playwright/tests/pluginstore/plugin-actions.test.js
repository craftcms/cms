/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');
test.describe.configure({mode: 'serial'});

test.describe('Plugin Actions', () => {
  // Composer installs and removes the plugin from Packagist
  test.describe.configure({timeout: 4 * 60 * 1000});

  test.afterAll(async ({craftSetup}) => {
    await craftSetup.cleanAll();
  });

  test('Install the plugin', async ({page, baseURL}) => {
    await page.goto('./plugin-store/seomatic');

    // Wait plugin request to be done
    await page.waitForResponse(
      (response) =>
        response
          .url()
          .includes('//api.craftcms.com/v1/plugin-store/plugin/seomatic'),
      {timeout: 30 * 1000}
    );

    // Developer name
    const title = page.locator('.plugin-details-header h1');
    await expect(title).toContainText('SEOmatic');

    // Try the plugin
    await page.click('.plugin-editions-edition button:has-text("Try")');

    // The updater's intermediate statuses can pass too quickly to assert, so wait for it to finish
    await expect(page.locator('#status')).toContainText('All done!', {
      timeout: 3 * 60 * 1000,
    });
    // Let the updater's redirect happen before navigating
    await page.locator('#status').waitFor({state: 'detached'});
    await page.goto('./settings/plugins');
    await expect(page.locator('tr[data-handle="seomatic"]')).toBeVisible();
  });

  test('Uninstall and remove the plugin', async ({page, baseURL}) => {
    await page.goto('./settings/plugins');

    // Uninstall the plugin
    const menuBtnSelector = 'tr[data-handle="seomatic"] button.menubtn';
    const menuBtn = page.locator(menuBtnSelector);
    await menuBtn.waitFor();

    await page.click(menuBtnSelector);

    let menuId = await menuBtn.getAttribute('aria-controls');
    menuId = menuId.replace('.', '\\.');

    page.on('dialog', (dialog) => dialog.accept());

    const uninstallBtnSelector = '#' + menuId + ' button:has-text("Uninstall")';
    const uninstallBtn = page.locator(uninstallBtnSelector);
    await uninstallBtn.waitFor();
    await page.click(uninstallBtnSelector);

    // Remove the plugin
    const menuBtn2 = page.locator(menuBtnSelector);
    await menuBtn2.waitFor();
    await page.click(menuBtnSelector);

    let menuId2 = await menuBtn2.getAttribute('aria-controls');
    menuId2 = menuId2.replace('.', '\\.');

    const removeBtnSelector = '#' + menuId2 + ' button:has-text("Remove")';
    const removeBtn = page.locator(removeBtnSelector);
    await removeBtn.waitFor();
    await page.click(removeBtnSelector);

    // The updater redirects to the plugin list once the plugin is removed
    await expect(page.locator('#status')).toBeVisible();
    await page.waitForURL('**/settings/plugins**', {timeout: 3 * 60 * 1000});
    await expect(page.locator('tr[data-handle="seomatic"]')).toHaveCount(0);
  });
});
