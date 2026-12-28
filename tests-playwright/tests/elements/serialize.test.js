/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

test.beforeEach(async ({craftDashboard}) => {
  await craftDashboard.goTo();
});

// Form serialization, which the element editor uses to detect changes, has to
// include values that form-associated custom elements set with setFormValue().
// See https://github.com/craftcms/cms/issues/13124
test('serialize() includes form-associated custom elements', async ({page}) => {
  const serialized = await page.evaluate(() => {
    customElements.define(
      'test-control',
      class extends HTMLElement {
        static formAssociated = true;
        constructor() {
          super();
          this.internals = this.attachInternals();
        }
        connectedCallback() {
          this.internals.setFormValue(this.value);
        }
        get name() {
          return this.getAttribute('name');
        }
        get value() {
          return this.getAttribute('value');
        }
      }
    );

    const $form = $(
      '<form>' +
        '<input name="first" value="1">' +
        '<test-control name="custom" value="two"></test-control>' +
        '<input name="last" value="3">' +
        '</form>'
    ).appendTo(document.body);
    const serialized = $form.serialize();
    $form.remove();
    return serialized;
  });

  expect(serialized).toBe('first=1&custom=two&last=3');
});
