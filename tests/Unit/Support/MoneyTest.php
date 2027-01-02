<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Money;
use Money\Currency;
use Money\Money as MoneyLibrary;

test('toMoney', function (mixed $value, MoneyLibrary|false $expected): void {
    expect(Money::toMoney($value))->toEqualCanonicalizing($expected);
})->with([
    [null, false],
    [MoneyLibrary::USD(100), new MoneyLibrary(100, new Currency('USD'))],
    [['value' => '1.25', 'currency' => 'USD'], MoneyLibrary::USD('125')],
    [['value' => '1.234,56', 'currency' => 'USD', 'locale' => 'nl'], MoneyLibrary::USD('123456')],
]);

test('toDecimal', function (mixed $value, mixed $expected): void {
    expect(Money::toDecimal($value))->toEqualCanonicalizing($expected);
})->with([
    [MoneyLibrary::USD('123456'), '1234.56'],
    [MoneyLibrary::JPY('123456'), '123456'],
    [MoneyLibrary::BHD('123456'), '123.456'],
    [null, false],
]);

test('toNumber', function (mixed $value, mixed $expected, ?string $locale = null): void {
    if ($locale) {
        app()->setLocale($locale);
    }

    expect(Money::toNumber($value))->toEqualCanonicalizing($expected);
})->with([
    [null, false, null],
    ['1,234.56', '1,234.56', null],
    [MoneyLibrary::USD('123456'), '1,234.56', null],
    [MoneyLibrary::USD('123456'), '1.234,56', 'nl'],
    [MoneyLibrary::USD('100000000'), '1,000,000', null],
    [MoneyLibrary::USD('-1999'), '-19.99', null],
    [MoneyLibrary::JPY('123456'), '123,456', null],
    [MoneyLibrary::BHD('123456'), '123.456', null],
    [MoneyLibrary::CLF('12345'), '1.2345', null],
    // Locales with different separators for currencies than for numbers
    [MoneyLibrary::USD('1999'), '19,99', 'fr-CH'],
    [MoneyLibrary::CHF('1999'), '19,99', 'fr-CH'],
    [MoneyLibrary::USD('123456'), '1.234,56', 'en-NL'],
    [MoneyLibrary::EUR('123456'), '1.234,56', 'en-NL'],
    // Euros have their own separators in en-DK
    [MoneyLibrary::EUR('123456'), '1.234,56', 'en-DK'],
    [MoneyLibrary::DKK('123456'), '1.234,56', 'en-DK'],
]);

test('toNumber round trip', function (string $locale, MoneyLibrary $money): void {
    expect(Money::toMoney([
        'value' => Money::toNumber($money, $locale),
        'currency' => $money->getCurrency(),
        'locale' => $locale,
    ]))->toEqual($money);
})->with([
    ['en-US', MoneyLibrary::USD('123456')],
    ['nl', MoneyLibrary::EUR('-123456')],
    ['nl', MoneyLibrary::JPY('123456')],
    ['nl', MoneyLibrary::BHD('123456')],
    ['nl', MoneyLibrary::CLF('-12345')],
    ['de-AT', MoneyLibrary::USD('123456')],
    ['fr-CH', MoneyLibrary::USD('123456')],
    ['en-NL', MoneyLibrary::USD('123456')],
    ['en-NL', MoneyLibrary::EUR('123456')],
    ['en-DK', MoneyLibrary::EUR('123456')],
]);

test('toString', function (mixed $value, mixed $expected, ?string $locale = null): void {
    if ($locale) {
        app()->setLocale($locale);
    }

    expect(Money::toString($value))->toEqualCanonicalizing($expected);
})->with([
    [null, false, null],
    ['1,234.56', '1,234.56', null],
    [MoneyLibrary::USD('123456'), '$1,234.56', null],
    [MoneyLibrary::USD('123456'), "US$\xc2\xa01.234,56", 'nl'],
]);
