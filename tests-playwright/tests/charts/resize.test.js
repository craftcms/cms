/* jshint esversion: 9, strict: false */
/* globals require, Craft, $ */
const {test, expect} = require('../../index');

test.beforeEach(async ({page}) => {
  await page.goto('./utilities/system-report');
});

// https://github.com/craftcms/cms/issues/4457
test('Every chart on a page redraws when the window resizes', async ({
  page,
}) => {
  await page.setViewportSize({width: 1600, height: 900});

  await page.evaluate(() => {
    const $content = $('#content').empty();
    for (const id of ['chart-a', 'chart-b']) {
      const $container = $(
        `<div id="${id}" style="width: 100%; height: 200px;"></div>`
      ).appendTo($content);
      new Craft.charts.Area($container).draw(
        new Craft.charts.DataTable({
          columns: [
            {label: 'Date', type: 'date'},
            {label: 'Total', type: 'number'},
          ],
          rows: [
            ['2017-01-01', 11],
            ['2017-01-02', 7],
            ['2017-01-03', 5],
          ],
        })
      );
    }
  });

  const chartWidths = () =>
    page.evaluate(() =>
      ['chart-a', 'chart-b'].map((id) => {
        const container = document.getElementById(id);
        return {
          container: container.clientWidth,
          svg: Math.round(container.querySelector('svg').getAttribute('width')),
        };
      })
    );

  const [before] = await chartWidths();
  await page.setViewportSize({width: 1000, height: 900});

  await expect
    .poll(async () =>
      (await chartWidths()).map(({container, svg}) => ({
        shrunk: container < before.container,
        fitsContainer: svg === container,
      }))
    )
    .toEqual([
      {shrunk: true, fitsContainer: true},
      {shrunk: true, fitsContainer: true},
    ]);
});
