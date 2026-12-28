/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

// https://github.com/craftcms/cms/issues/22189
test.describe.configure({mode: 'serial'});

test.beforeAll(async ({craftSetup}) => {
  await craftSetup.cleanAll();
  // One command, so loading the section doesn't reload the entry types without their field layouts
  await craftSetup.loadFixture('NemFieldLayout,NemSection');
});

const slideoutLocator = '.slideout-container:not(.hidden)';
const textFieldLocator = 'input[name$="[fields][nemText]"]';

/**
 * Clicks a button that opens a slideout, and returns the slideout once its form has loaded.
 */
async function openSlideout(page, button) {
  const slideouts = page.locator(slideoutLocator);
  const count = await slideouts.count();
  await button.click();
  await expect(slideouts).toHaveCount(count + 1);
  const slideout = slideouts.nth(count);
  await slideout.locator(textFieldLocator).first().waitFor();
  return slideout;
}

/**
 * Returns the item texts shown on group A’s Items cards in the live entry’s form.
 */
async function liveItemTexts(page, liveUrl) {
  const livePage = await page.context().newPage();
  await livePage.goto(liveUrl);
  const slideout = await openSlideout(
    livePage,
    livePage.getByRole('button', {name: 'Edit entry'}).first()
  );
  const cards = slideout.locator('[id$="fields-nemInnerMatrix-field"] .card');
  const texts = [];
  for (let i = 0; i < (await cards.count()); i++) {
    const itemSlideout = await openSlideout(
      livePage,
      cards.nth(i).getByRole('button', {name: 'Edit entry'})
    );
    texts.push(await itemSlideout.locator(textFieldLocator).inputValue());
    await itemSlideout
      .getByRole('button', {name: 'Cancel', exact: true})
      .click();
    await itemSlideout.waitFor({state: 'hidden'});
  }
  await livePage.close();
  return texts;
}

test('A nested entry changed in a saved draft stays out of the live entry', async ({
  page,
  craftEntry,
}) => {
  // 1. Create an entry with a group A that has one item, a1
  await page.goto('./entries/nemTestSection/new');
  await craftEntry.fillField(page, page, '#title', 'Nested draft entry', 50);
  let slideout = await openSlideout(
    page,
    page.locator('#content').getByRole('button', {name: 'New entry'})
  );
  await craftEntry.fillField(page, slideout, textFieldLocator, 'A');
  let itemSlideout = await openSlideout(
    page,
    slideout.getByRole('button', {name: 'New entry'})
  );
  await craftEntry.fillField(page, itemSlideout, textFieldLocator, 'a1');
  await itemSlideout.getByRole('button', {name: 'Create entry'}).click();
  await itemSlideout.waitFor({state: 'hidden'});
  await slideout.getByRole('button', {name: 'Create entry'}).click();
  await slideout.waitFor({state: 'hidden'});
  await craftEntry.saveRootEntryAndContinueEditing(page);

  const liveUrl = new URL(page.url()).pathname;
  expect(await liveItemTexts(page, liveUrl)).toEqual(['a1']);

  // 2. Create a draft
  await page.getByRole('button', {name: 'Create a draft'}).click();
  await page.waitForURL('**draftId=**');

  // 3. Open A, change its text, save the slideout, and save the draft
  slideout = await openSlideout(
    page,
    page.getByRole('button', {name: 'Edit entry'}).first()
  );
  await slideout.locator(textFieldLocator).first().clear();
  await craftEntry.fillField(page, slideout, textFieldLocator, 'A draft');
  await slideout.getByRole('button', {name: 'Save', exact: true}).click();
  await slideout.waitFor({state: 'hidden'});
  await page.getByRole('button', {name: 'Save draft'}).click();
  await craftEntry.waitForAutosaveToComplete(page);
  await page.waitForLoadState('networkidle');

  // 4. Open A again, and open a1 inside it
  slideout = await openSlideout(
    page,
    page.getByRole('button', {name: 'Edit entry'}).first()
  );
  itemSlideout = await openSlideout(
    page,
    slideout
      .locator('[id$="fields-nemInnerMatrix-field"]')
      .getByRole('button', {name: 'Edit entry'})
  );

  // 5. Change a1 and save its slideout
  await itemSlideout.locator(textFieldLocator).first().clear();
  await craftEntry.fillField(page, itemSlideout, textFieldLocator, 'a1 draft');
  await itemSlideout.getByRole('button', {name: 'Save', exact: true}).click();
  await itemSlideout.waitFor({state: 'hidden'});

  // 6. The live entry doesn’t have the change
  expect(await liveItemTexts(page, liveUrl)).toEqual(['a1']);

  // 7. Close A without saving, save the draft, and check the live entry again
  await slideout.getByRole('button', {name: /^(Cancel|Close)$/}).click();
  await slideout.waitFor({state: 'hidden'});
  await page.getByRole('button', {name: 'Save draft'}).click();
  await craftEntry.waitForAutosaveToComplete(page);
  await page.waitForLoadState('networkidle');
  expect(await liveItemTexts(page, liveUrl)).toEqual(['a1']);
});
