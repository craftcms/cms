/* jshint esversion: 9, strict: false */
/* globals module, require */
const {test, expect} = require('../../index');

test.beforeEach(async ({craftDashboard}) => {
  await craftDashboard.goTo();
});

// Craft.formatMessage() has to read plural and select options that contain
// commas, such as nested arguments, the way PHP's ICU formatter does.
// See https://github.com/craftcms/cms/issues/21100
test.describe('Craft.formatMessage()', () => {
  const cases = [
    {
      name: 'select nested in a plural option',
      pattern:
        'Möchten Sie {numElements, plural, =1{{type, select, Eintrag{diesen Eintrag} Asset{dieses Asset} other{dieses Element ({type})}}} other{diese {type}}} wirklich löschen?',
      args: {numElements: 1, type: 'Eintrag'},
      expected: 'Möchten Sie diesen Eintrag wirklich löschen?',
    },
    {
      name: 'select nested in a plural option, falling back to other',
      pattern:
        'Möchten Sie {numElements, plural, =1{{type, select, Eintrag{diesen Eintrag} Asset{dieses Asset} other{dieses Element ({type})}}} other{diese {type}}} wirklich löschen?',
      args: {numElements: 1, type: 'Kategorie'},
      expected: 'Möchten Sie dieses Element (Kategorie) wirklich löschen?',
    },
    {
      name: 'select nested in a plural option, other count',
      pattern:
        'Möchten Sie {numElements, plural, =1{{type, select, Eintrag{diesen Eintrag} Asset{dieses Asset} other{dieses Element ({type})}}} other{diese {type}}} wirklich löschen?',
      args: {numElements: 3, type: 'Einträge'},
      expected: 'Möchten Sie diese Einträge wirklich löschen?',
    },
    {
      name: 'commas in plural option text',
      pattern:
        '{count, plural, =1{One task can’t run, so set it up or disable it:} other{# tasks can’t run, so set them up or disable them:}}',
      args: {count: 4},
      expected: '4 tasks can’t run, so set them up or disable them:',
    },
    {
      name: 'number nested in a plural option',
      pattern: '{num, plural, =1{Last day} other{Last {num, number} days}}',
      args: {num: 7},
      expected: 'Last 7 days',
    },
    {
      name: 'number before a plural',
      pattern: '{num, number} {num, plural, =1{result} other{results}}',
      args: {num: 1},
      expected: '1 result',
    },
  ];

  for (const {name, pattern, args, expected} of cases) {
    test(name, async ({page}) => {
      const result = await page.evaluate(
        ({pattern, args}) => Craft.formatMessage(pattern, args),
        {pattern, args}
      );
      expect(result).toBe(expected);
    });
  }
});

// Plural keywords follow the language's plural rules, as in PHP's ICU formatter
test.describe('Craft.formatMessage() plural categories', () => {
  const ru =
    '{n, plural, one{# файл} few{# файла} many{# файлов} other{# файла}}';
  const ar =
    '{n, plural, zero{لا أيام} one{يوم} two{يومان} few{# أيام} many{# يومًا} other{# يوم}}';
  const offset =
    '{n, plural, offset:1 =1{only you} one{you and # other} other{you and # others}}';
  const oneOther = '{n, plural, one{one} other{other}}';

  const cases = [
    ['ru', ru, 1, '1 файл'],
    ['ru', ru, 2, '2 файла'],
    ['ru', ru, 5, '5 файлов'],
    ['ru', ru, 22, '22 файла'],
    ['ar', ar, 0, 'لا أيام'],
    ['ar', ar, 2, 'يومان'],
    ['ar', ar, 11, '11 يومًا'],
    ['en-US', offset, 1, 'only you'],
    ['en-US', offset, 2, 'you and 1 other'],
    ['en-US', offset, 3, 'you and 2 others'],
    // A missing category falls back to `other`
    ['ru', oneOther, 2, 'other'],
    // A language with an invalid region uses its base language
    ['ru_XX!', ru, 5, '5 файлов'],
    // An invalid language only treats 1 as singular
    ['!!', oneOther, 1, 'one'],
    ['!!', oneOther, 0, 'other'],
  ];

  for (const [language, pattern, n, expected] of cases) {
    test(`${language}, ${n}: ${expected}`, async ({page}) => {
      const result = await page.evaluate(
        ({language, pattern, n}) => {
          const original = Craft.language;
          Craft.language = language;
          try {
            return Craft.formatMessage(pattern, {n});
          } finally {
            Craft.language = original;
          }
        },
        {language, pattern, n}
      );
      expect(result).toBe(expected);
    });
  }

  test('changing the language changes the plural rules', async ({page}) => {
    const result = await page.evaluate(
      ({pattern}) => {
        const original = Craft.language;
        try {
          return ['ru', 'en-US'].map((language) => {
            Craft.language = language;
            return Craft.formatMessage(pattern, {n: 5});
          });
        } finally {
          Craft.language = original;
        }
      },
      {pattern: '{n, plural, one{one} many{many} other{other}}'}
    );
    expect(result).toEqual(['many', 'other']);
  });
});
