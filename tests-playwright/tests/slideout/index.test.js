/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

const createSlideout = async (page, transition = null) => {
  await page.evaluate((transition) => {
    const $underlyingButton = window
      .jQuery(
        '<button id="slideout-underlying-button" type="button">Underlying button</button>'
      )
      .appendTo(document.body);

    window.slideoutUnderlyingClicks = 0;
    $underlyingButton.on('click', () => {
      window.slideoutUnderlyingClicks++;
    });

    window.slideoutCloseEvents = 0;
    window.testSlideout = new window.Craft.Slideout(
      '<button type="button">Slideout button</button>',
      {triggerElement: $underlyingButton}
    );
    window.testSlideout.on('close', () => {
      window.slideoutCloseEvents++;
    });

    if (transition) {
      window.testSlideout.$shade.css('transition', transition);
      window.testSlideout.$container.css('transition', transition);
    }
  }, transition);
};

const slideoutState = (page) =>
  page.evaluate(() => ({
    closeEvents: window.slideoutCloseEvents,
    containerHidden: window.testSlideout.$outerContainer.hasClass('hidden'),
    isOpen: window.testSlideout.isOpen,
    shadeDisplay: window.testSlideout.$shade.css('display'),
  }));

test.beforeEach(async ({page}) => {
  await page.goto('./dashboard');
});

test('completes the normal close lifecycle once', async ({page}) => {
  await createSlideout(page);

  await page.evaluate(() => window.testSlideout.close());

  await expect
    .poll(() => slideoutState(page))
    .toEqual({
      closeEvents: 1,
      containerHidden: true,
      isOpen: false,
      shadeDisplay: 'none',
    });

  await page.waitForTimeout(100);
  await expect(page.evaluate(() => window.slideoutCloseEvents)).resolves.toBe(
    1
  );
});

test('falls back when an effective transition emits no event', async ({
  page,
}) => {
  await createSlideout(page, 'transform 100ms linear');

  await page.evaluate(() => window.testSlideout.close());

  await expect
    .poll(() => slideoutState(page))
    .toEqual({
      closeEvents: 1,
      containerHidden: true,
      isOpen: false,
      shadeDisplay: 'none',
    });

  await page.locator('#slideout-underlying-button').click();
  await expect(
    page.evaluate(() => window.slideoutUnderlyingClicks)
  ).resolves.toBe(1);
});

test('cancels stale close completion when reopened', async ({page}) => {
  await createSlideout(page, 'transform 250ms linear');

  await page.evaluate(() => {
    window.testSlideout.close();
    window.testSlideout.open();
  });

  await page.waitForTimeout(400);

  await expect(slideoutState(page)).resolves.toEqual({
    closeEvents: 0,
    containerHidden: false,
    isOpen: true,
    shadeDisplay: 'block',
  });
  await expect(
    page.locator('[data-slideout] button', {hasText: 'Slideout button'})
  ).toBeEnabled();
});

test('completes cleanup immediately with reduced motion', async ({page}) => {
  await page.emulateMedia({reducedMotion: 'reduce'});
  await createSlideout(page);

  await page.evaluate(() => window.testSlideout.close());

  await expect(slideoutState(page)).resolves.toEqual({
    closeEvents: 1,
    containerHidden: true,
    isOpen: false,
    shadeDisplay: 'none',
  });
});

// Element editor slideouts and broadcast reloads (#21610)
const countEditRequests = (page) => {
  const requests = {count: 0};
  page.on('request', (request) => {
    if (decodeURIComponent(request.url()).includes('elements/edit')) {
      requests.count++;
    }
  });
  return requests;
};

const openUserSlideout = (page) =>
  page.evaluate(
    () =>
      new Promise((resolve) => {
        window.testSlideout = window.Craft.createElementEditor(
          'craft\\elements\\User',
          {elementId: window.Craft.userId}
        );
        window.testSlideout.once('load', () => resolve());
      })
  );

const broadcastUserSaves = (page, count) =>
  page.evaluate((count) => {
    const channel = new BroadcastChannel(`CraftCMS:${window.Craft.appId}`);
    for (let i = 0; i < count; i++) {
      channel.postMessage({event: 'saveElement', id: window.Craft.userId});
    }
    setTimeout(() => channel.close(), 1000);
  }, count);

test('ignores broadcasts once an element editor slideout closes', async ({
  page,
}) => {
  await openUserSlideout(page);
  await page.evaluate(
    () =>
      new Promise((resolve) => {
        window.testSlideout.once('close', () => setTimeout(resolve, 100));
        window.testSlideout.close();
      })
  );

  const requests = countEditRequests(page);
  await broadcastUserSaves(page, 3);
  await page.waitForTimeout(1000);
  expect(requests.count).toBe(0);

  await expect(
    page.evaluate(() => window.testSlideout.$container === null)
  ).resolves.toBe(true);
});

test('reloads an open element editor slideout once for queued broadcasts', async ({
  page,
}) => {
  await openUserSlideout(page);
  const requests = countEditRequests(page);

  // Simulate a hidden tab, which holds the reloads in the queue
  await page.evaluate(() => {
    window.craftIsVisible = window.Craft.isVisible;
    window.Craft.isVisible = () => false;
  });
  await broadcastUserSaves(page, 5);
  await page.waitForTimeout(500);
  expect(requests.count).toBe(0);

  await page.evaluate(
    () =>
      new Promise((resolve) => {
        window.testSlideout.once('load', () => resolve());
        window.Craft.isVisible = window.craftIsVisible;
        document.dispatchEvent(new Event('visibilitychange'));
      })
  );
  await page.waitForTimeout(1000);
  expect(requests.count).toBe(1);
});

test('destroys an element editor slideout closed while it loads', async ({
  page,
}) => {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));

  // Hold the slideout's update until it has closed
  await page.evaluate(() => {
    const appendBodyHtml = window.Craft.appendBodyHtml;
    window.Craft.appendBodyHtml = async (html) => {
      await new Promise((resolve) => (window.releaseUpdate = resolve));
      return appendBodyHtml.call(window.Craft, html);
    };
    window.testSlideout = window.Craft.createElementEditor(
      'craft\\elements\\User',
      {elementId: window.Craft.userId}
    );
  });
  await page.waitForFunction(() => window.releaseUpdate);

  await page.evaluate(
    () =>
      new Promise((resolve) => {
        window.testSlideout.once('close', () => setTimeout(resolve, 100));
        window.testSlideout.close();
      })
  );
  await page.evaluate(() => window.releaseUpdate());

  await expect
    .poll(() => page.evaluate(() => window.testSlideout.$container === null))
    .toBe(true);
  expect(errors).toEqual([]);
});
