/* jshint esversion: 9, strict: false */
/* globals Garnish, module, require */
const {test, expect} = require('../../index');
const path = require('path');

const image = path.resolve('src/web/assets/cp/src/images/prg.jpg');

test.describe('Image Editor', () => {
  let assetId;

  test.beforeAll(async ({browser}) => {
    const page = await browser.newPage();

    await page.goto('./settings/assets/filesystems/new');
    await page.fill('#content input#name', 'Editor Images');
    await page.fill(
      '#content input[name$="[path]"]:visible',
      '@webroot/editor-images'
    );
    await page.click('#action-buttons button[type="submit"]');
    await page.waitForURL(/\/settings\/assets\/filesystems(\?|$)/);

    await page.goto('./settings/assets/volumes/new');
    await page.fill('#content input#name', 'Editor Images');
    await page.click('#content #fs-handle-field .selectize-input');
    await page
      .locator('.selectize-dropdown:visible .option', {
        hasText: 'Editor Images',
      })
      .click();
    await page.click('#action-buttons button[type="submit"]');
    await page.waitForURL(/\/settings\/assets(\?|$)/);

    await page.goto('./assets/editorImages');
    await page.setInputFiles('input[name="assets-upload"]', image);
    assetId = await page
      .locator('.elements .element[data-id]')
      .first()
      .getAttribute('data-id');

    await page.close();
  });

  // https://github.com/craftcms/cms/issues/22443
  test('The crop is kept when switching between the tabs', async ({page}) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    // Clicks are ignored during animations, so wait for them to finish
    const click = async (locator) => {
      await locator.click();
      await page.waitForFunction(
        () => !Garnish.Modal.visibleModal.animationInProgress
      );
    };
    const editor = page.locator('.imageeditor');
    const cropTab = editor.getByRole('tab', {name: 'Crop'});
    const rotateTab = editor.getByRole('tab', {name: 'Rotate'});

    // Whether a canvas is painted at an offset from its center
    const isPainted = (id, x, y) =>
      page.locator(id).evaluate(
        (canvas, {x, y}) => {
          const scale = canvas.width / canvas.clientWidth;
          const {data} = canvas
            .getContext('2d')
            .getImageData(
              canvas.width / 2 + x * scale,
              canvas.height / 2 + y * scale,
              1,
              1
            );
          return data[3] > 0;
        },
        {x, y}
      );

    // The image is 500×308, so a square crop leaves out its sides
    const expectSquare = async (x, y) => {
      await expect.poll(() => isPainted('#image-canvas', x, y)).toBe(false);
      expect(await isPainted('#image-canvas', 0, 0)).toBe(true);
    };

    await page.goto(`./assets/edit/${assetId}`);
    await page.locator('.preview-thumb-container').hover();
    await page.click('.edit-btn');

    // The area around the image is only shaded if there’s a cropper
    await click(cropTab);
    await expect.poll(() => isPainted('#cropping-canvas', 0, 160)).toBe(true);
    await click(editor.locator('label', {hasText: 'Square'}));
    await click(rotateTab);
    await expectSquare(160, 0);

    await click(cropTab);
    await expect.poll(() => isPainted('#cropping-canvas', 160, 0)).toBe(true);
    await click(rotateTab);
    await expectSquare(160, 0);

    await click(editor.locator('.rotate-right'));
    await expectSquare(0, 160);
    await click(editor.locator('.rotate-left'));
    await expectSquare(160, 0);

    expect(errors).toEqual([]);
  });
});
