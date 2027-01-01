import {afterEach, describe, test, expect} from 'vite-plus/test';
import type {WindowWithCraft} from '../types/globals.js';
import {
  formatCurrency,
  formatDate,
  formatNumber,
  formattingLang,
  formattingLocale,
} from './format.js';

describe('formatNumber', () => {
  describe('default formatting (no format string)', () => {
    test.for([
      // Large numbers with thousand separators
      [1000000000, undefined, '1,000,000,000'],
      [1234567, undefined, '1,234,567'],
      [1000, undefined, '1,000'],

      // Small numbers
      [100, undefined, '100'],
      [42, undefined, '42'],
      [0, undefined, '0'],

      // Negative numbers
      [-1000, undefined, '-1,000'],
      [-42, undefined, '-42'],

      // Decimal numbers (should truncate to integer)
      [1234.56, undefined, '1,235'],
      [99.9, undefined, '100'],
      [1.5, undefined, '2'],

      // String numbers
      ['1000', undefined, '1,000'],
      ['1234567.89', undefined, '1,234,568'],

      // Invalid strings (should return as-is)
      ['cheese', undefined, 'cheese'],
      ['not a number', undefined, 'not a number'],
      ['', undefined, ''],
    ])('formatNumber(%s, %s) -> %s', ([input, format, expected]) => {
      expect(
        formatNumber(input as string | number, format as string | undefined)
      ).toBe(expected);
    });
  });

  describe('d3 format patterns', () => {
    test.for([
      // With thousand separators, no decimals
      [1234567, ',.0f', '1,234,567'],
      [1000, ',.0f', '1,000'],

      // With thousand separators and decimals
      [1234.5678, ',.2f', '1,234.57'],
      [1000000, ',.2f', '1,000,000.00'],
      [99.9, ',.1f', '99.9'],
      [1.23456, ',.4f', '1.2346'],

      // Without thousand separators
      [1234567, '.0f', '1234567'],
      [1234.56, '.2f', '1234.56'],
      [99.999, '.1f', '100.0'],

      // Various decimal precisions
      [3.14159, '.0f', '3'],
      [3.14159, '.1f', '3.1'],
      [3.14159, '.2f', '3.14'],
      [3.14159, '.3f', '3.142'],
      [3.14159, '.5f', '3.14159'],

      // Zero decimal places
      [12345.6789, ',.0f', '12,346'],
      [999.5, '.0f', '1000'],
    ])('formatNumber(%s, %s) -> %s', ([input, format, expected]) => {
      expect(
        formatNumber(input as string | number, format as string | undefined)
      ).toBe(expected);
    });
  });

  describe('edge cases', () => {
    test.for([
      // Zero
      [0, ',.2f', '0.00'],
      [0, '.0f', '0'],

      // Very large numbers
      [999999999999, undefined, '999,999,999,999'],
      [999999999999, ',.2f', '999,999,999,999.00'],

      // Very small decimals
      [0.001, '.3f', '0.001'],
      [0.0001, '.4f', '0.0001'],
      [0.12345, '.2f', '0.12'],

      // Negative numbers with formats
      [-1234.56, ',.2f', '-1,234.56'],
      [-999, '.0f', '-999'],
      [-1000, ',.0f', '-1,000'],

      // String inputs with formats
      ['1234.56', ',.2f', '1,234.56'],
      ['999', '.2f', '999.00'],
    ])('formatNumber(%s, %s) -> %s', ([input, format, expected]) => {
      expect(
        formatNumber(input as string | number, format as string | undefined)
      ).toBe(expected);
    });
  });
});

describe('formattingLocale', () => {
  afterEach(() => {
    delete (window as WindowWithCraft).Craft;
    document.documentElement.lang = '';
  });

  test('prefers the user’s formatting locale over the page language', () => {
    (window as WindowWithCraft).Craft = {
      setCookie: () => {},
      formattingLocale: 'de-DE',
    };
    document.documentElement.lang = 'fr';

    expect(formattingLocale()).toBe('de-DE');
    expect(formatCurrency(49, 'USD')).toBe(
      new Intl.NumberFormat('de-DE', {
        style: 'currency',
        currency: 'USD',
        maximumFractionDigits: 0,
      }).format(49)
    );
  });

  test('falls back to the page language', () => {
    document.documentElement.lang = 'fr';

    expect(formattingLocale()).toBe('fr');
  });
});

describe('formattingLang', () => {
  afterEach(() => {
    delete (window as WindowWithCraft).Craft;
  });

  function setLocales(language: string, formattingLocale: string) {
    (window as WindowWithCraft).Craft = {
      setCookie: () => {},
      language,
      formattingLocale,
    };
  }

  test('marks text with letters in the formatting locale’s language', () => {
    setLocales('en', 'ro-MD');

    expect(formattingLang('9 noiembrie 2026')).toBe('ro-MD');
  });

  test('leaves numeric dates and times unmarked', () => {
    setLocales('en', 'ro-MD');

    expect(formattingLang('09.11.2026, 14:05')).toBeUndefined();
  });

  test.for<[string, string, string]>([
    ['en', 'es-MX', '9/11/2026, 7:03 p.m.'],
    ['en', 'ko-KR', 'PM 7:03'],
    ['es', 'en-US', '11/9/2026, 7:03 AM'],
  ])(
    'leaves a %s interface’s %s time unmarked when its only letters are an AM or PM marker written the same in that language',
    ([language, locale, text]) => {
      setLocales(language, locale);

      expect(formattingLang(text)).toBeUndefined();
    }
  );

  test.for<[string, string, string]>([
    ['en', 'el-GR', '9/11/2026, 7:03 μ.μ.'],
    ['en', 'es-MX', '9 nov 2026, 7:03 p.m.'],
    // The marker’s letters inside a word are still a word
    ['es', 'en-AU', 'pmpm 7:03 pm'],
  ])(
    'still marks a %s interface’s %s time with words of its own',
    ([language, locale, text]) => {
      setLocales(language, locale);

      expect(formattingLang(text)).toBe(locale);
    }
  );

  test('reads language IDs written with underscores', () => {
    setLocales('en_US', 'ro_MD');

    expect(formattingLang('9 noiembrie 2026')).toBe('ro-MD');
  });

  test('leaves text unmarked, rather than failing, when a language ID can’t be read', () => {
    setLocales('en', 'not a locale');

    expect(formattingLang('9 noiembrie 2026')).toBeUndefined();
  });

  test('leaves text unmarked when only the region differs', () => {
    setLocales('en', 'en-GB');

    expect(formattingLang('9 November 2026')).toBeUndefined();
  });

  test('takes another formatting locale, without its extensions', () => {
    setLocales('en', 'en-US');

    expect(formattingLang('9 nov. 2026', 'ro-MD-u-ca-gregory')).toBe('ro-MD');
  });
});

describe('formatDate', () => {
  test('formats long dates by default', () => {
    expect(formatDate(new Date(2026, 9, 30))).toBe('October 30, 2026');
  });

  test.for(['', 'not a date', NaN])(
    'formats %s, which isn’t a date, as an empty string',
    (value) => {
      expect(formatDate(value)).toBe('');
    }
  );

  test('takes other formats', () => {
    expect(formatDate(new Date(2026, 9, 30), {dateStyle: 'medium'})).toBe(
      'Oct 30, 2026'
    );
  });
});

describe('formatCurrency', () => {
  test.for([
    [49, '$49'],
    ['49.00', '$49'],
    [49.5, '$49.50'],
    [49.001, '$49'],
    [48.999, '$49'],
    [49.005, '$49.01'],
    [null, '$0'],
  ] as const)('formatCurrency(%s) -> %s', ([value, expected]) => {
    expect(formatCurrency(value, 'USD')).toBe(expected);
  });

  test('takes a locale that overrides the user’s', () => {
    (window as WindowWithCraft).Craft = {
      setCookie: () => {},
      formattingLocale: 'de-DE',
    };

    expect(formatCurrency(49.5, 'USD', 'en-US')).toBe('$49.50');

    delete (window as WindowWithCraft).Craft;
  });
});
