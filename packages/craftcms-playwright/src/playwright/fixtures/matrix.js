class Matrix {
  constructor() {
    this.blockActionBtnLocator = ' > .actions > .menubtn.action-btn';
    this.cardActionBtnLocator = '.card-actions > .action-btn';
  }

  async getBlockActionMenuId(element) {
    return element
      .locator(this.blockActionBtnLocator)
      .getAttribute('aria-controls');
  }

  async getCardActionMenuId(element) {
    return element
      .locator(this.cardActionBtnLocator)
      .getAttribute('aria-controls');
  }

  async openBlockActionMenu(element) {
    await element.locator(this.blockActionBtnLocator).click();
  }

  async openCardActionMenu(element) {
    await element.locator(this.cardActionBtnLocator).click();
  }

  async openNestedElementIndexActionMenu(page, matrixContainerLocator) {
    await page
      .locator(matrixContainerLocator + '-actions-container')
      .getByTitle('Actions')
      .click();
  }

  getElementActionElement(element, actionsMenuId, actionName) {
    return element
      .locator('#' + actionsMenuId)
      .getByRole('button', {name: actionName, exact: true});
  }

  getElementIndexActionElement(element, matrixContainerLocator, actionName) {
    // Some actions, such as Delete, have random trigger IDs, so match only the field's namespace.
    return element
      .getByRole('option', {name: actionName})
      .locator(`[id^="${matrixContainerLocator.slice(1)}-"]`);
  }

  getNewNestedEntryBtn(page) {
    return page.locator('#content').getByRole('button', {name: 'New entry'});
  }

  getEditNestedEntryBtn(page, id) {
    return page.locator('#' + id).getByRole('button', {name: 'Edit entry'});
  }
}

module.exports = {Matrix};
