/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

// Picking a suggestion should fire input and change events with the new value,
// so other scripts can react to it.
// See https://github.com/craftcms/cms/issues/14633
test.describe('Autosuggest fields', () => {
  test.beforeEach(async ({page}) => {
    await page.goto('./settings/general');
    await page.evaluate(() => {
      window.autosuggestEvents = [];
      for (const type of ['input', 'change']) {
        document.addEventListener(type, (event) => {
          window.autosuggestEvents.push(`${type}:${event.target.value}`);
        });
      }
    });
    const input = page.locator('#name');
    await input.fill('');
    await input.pressSequentially('$CRAFT_');
    await expect(
      page.locator('#name-autosuggest li.autosuggest__results-item').first()
    ).toBeVisible();
  });

  const expectEventsForPickedValue = async (page) => {
    const value = await page.locator('#name').inputValue();
    expect(value).not.toBe('$CRAFT_');
    await expect
      .poll(() => page.evaluate(() => window.autosuggestEvents.slice(-2)))
      .toEqual([`input:${value}`, `change:${value}`]);
  };

  test('Clicking a suggestion fires input and change events', async ({
    page,
  }) => {
    const suggestion = page
      .locator('#name-autosuggest li.autosuggest__results-item')
      .first();
    const name = (await suggestion.textContent()).trim().split(/\s/)[0];
    await suggestion.click();
    await expect(page.locator('#name')).toHaveValue(name);
    await expectEventsForPickedValue(page);
  });

  test('Choosing a suggestion with the keyboard fires input and change events', async ({
    page,
  }) => {
    await page.evaluate(() => (window.autosuggestEvents = []));
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expectEventsForPickedValue(page);
  });
});
