/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

test.beforeAll(async ({craftSetup}) => {
  await craftSetup.cleanAll();
  await craftSetup.loadFixture('NemEntry');
});

test.beforeEach(async ({page}) => {
  await page.goto('./entries/nemTestSection');
});

const slideoutLocator = '.slideout-container:not(.hidden)';
const textFieldLocator = 'input[name$="[fields][nemText]"]';
const cardLocator = '.cards .card';

/**
 * Saves the outer nested entry’s slideout twice, so the outer entry’s derivative gets its own copy of the inner
 * entry, then changes the inner entry and saves both slideouts.
 * (https://github.com/craftcms/cms/issues/22190)
 */
async function changeInnerEntryAfterTwoOuterSaves(page, craftEntry, url) {
  const slideouts = page.locator(slideoutLocator);
  const outerCard = page.locator('#fields-nemMatrix-field ' + cardLocator);

  // edit the slideout’s text field, and wait for its provisional draft to be saved
  const editText = async (slideout, text) => {
    const draftSaved = page.waitForResponse(
      (response) =>
        response.url().includes('save-draft') &&
        response.request().postData().includes(text)
    );
    await slideout.locator(textFieldLocator).clear();
    await craftEntry.fillField(page, slideout, textFieldLocator, text);
    await draftSaved;
  };

  for (const text of ['outer-1', 'outer-2']) {
    await page.goto(url);
    await outerCard.getByRole('button', {name: 'Edit entry'}).click();
    await editText(slideouts.first(), text);
    await slideouts
      .first()
      .getByRole('button', {name: 'Save', exact: true})
      .click();
    await expect(slideouts).toHaveCount(0);
  }

  await page.goto(url);
  await outerCard.getByRole('button', {name: 'Edit entry'}).click();
  await slideouts
    .first()
    .locator(cardLocator)
    .getByRole('button', {name: 'Edit entry'})
    .click();
  await expect(slideouts).toHaveCount(2);
  await editText(slideouts.nth(1), 'inner-changed');
  await slideouts
    .nth(1)
    .getByRole('button', {name: 'Save', exact: true})
    .click();
  await expect(slideouts).toHaveCount(1);
  await slideouts
    .first()
    .getByRole('button', {name: 'Save', exact: true})
    .click();
  await expect(slideouts).toHaveCount(0);
}

async function expectLiveValues(page, url) {
  const slideouts = page.locator(slideoutLocator);

  await page.goto(url);
  await page
    .locator('#fields-nemMatrix-field ' + cardLocator)
    .getByRole('button', {name: 'Edit entry'})
    .click();
  await expect(slideouts.first().locator(textFieldLocator)).toHaveValue(
    'outer-2'
  );
  await slideouts
    .first()
    .locator(cardLocator)
    .getByRole('button', {name: 'Edit entry'})
    .click();
  await expect(slideouts.nth(1).locator(textFieldLocator)).toHaveValue(
    'inner-changed'
  );
}

test('Change inside a nested entry is saved after its owner’s slideout was saved twice', async ({
  page,
  craftEntry,
}) => {
  await craftEntry.editEntryInElementIndexTableByTitle(
    page,
    'NEM entry saved directly'
  );
  const entryUrl = page.url();

  await changeInnerEntryAfterTwoOuterSaves(page, craftEntry, entryUrl);

  // save the root entry
  await page
    .locator('#action-buttons')
    .getByRole('button', {name: 'Save', exact: true})
    .click();
  await page.waitForURL('**/entries/nemTestSection?**');

  await expectLiveValues(page, entryUrl);
});

test('Change inside a nested entry is applied from a draft after its owner’s slideout was saved twice', async ({
  page,
  craftEntry,
}) => {
  await craftEntry.editEntryInElementIndexTableByTitle(
    page,
    'NEM entry saved from a draft'
  );
  const entryUrl = page.url();

  // create a draft of the root entry
  await page.getByRole('button', {name: 'Create a draft'}).click();
  await page.waitForURL(/draftId=/);
  const draftUrl = page.url();

  await changeInnerEntryAfterTwoOuterSaves(page, craftEntry, draftUrl);

  // apply the draft
  await page.goto(draftUrl);
  await page
    .locator('#action-buttons')
    .getByRole('button', {name: 'Apply draft', exact: true})
    .click();
  await page.waitForURL((url) => !url.searchParams.has('draftId'));

  await expectLiveValues(page, entryUrl);
});
