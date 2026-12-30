<?php

declare(strict_types=1);

namespace crafttests\unit\fields;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Entry;
use craft\fields\Addresses;
use craft\fields\Color;
use craft\fields\Country;
use craft\fields\Date;
use craft\fields\Dropdown;
use craft\fields\Email;
use craft\fields\Entries;
use craft\fields\Json;
use craft\fields\Link;
use craft\fields\PlainText;
use craft\fields\RadioButtons;
use craft\fields\Table;
use craft\fields\Time;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Markup;

class FieldValueTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['sites' => ['class' => SitesFixture::class]];
    }

    public function testDropdownGroupsDoNotBecomeRadioButtons(): void
    {
        $dropdown = new Dropdown(['options' => [
            ['optgroup' => 'Warm'],
            ['label' => 'Scarlet', 'value' => 'red'],
            ['optgroup' => 'Cool'],
            ['label' => 'Teal', 'value' => 'teal', 'default' => true],
        ]]);
        $formValues = static function (string $html): array {
            $page = new Crawler("<form>$html</form>", 'https://example.com');
            return $page->filter('form')->form()->getPhpValues();
        };
        $settings = $formValues($dropdown->getSettingsHtml());
        self::assertCount(4, $settings['options']);

        $radio = new RadioButtons();
        Craft::configure($radio, $settings);

        $options = $formValues($radio->getSettingsHtml())['options'];
        self::assertSame(['Scarlet', 'Teal'], array_column($options, 'label'));
        self::assertSame(['red', 'teal'], array_column($options, 'value'));

        $field = new RadioButtons(['handle' => 'ink', 'options' => $options]);
        $input = new Crawler($field->getInputHtml($field->normalizeValue(null, null), null));
        self::assertCount(2, $input->filter('input[type=radio]'));
        self::assertSame('Teal', $input->filter('input[checked] + label')->text());
    }

    #[DataProvider('radioButtonsExistingValues')]
    public function testRadioButtonsDefaultOnExistingElements(mixed $storedValue, ?string $default, bool $customOptions, ?string $checked, bool $modified): void
    {
        $options = [
            ['label' => 'Scarlet', 'value' => 'red'],
            ['label' => 'Teal', 'value' => 'teal'],
        ];
        if ($default !== null && !in_array($default, ['red', 'teal'], true)) {
            $options[] = ['label' => $default === '' ? 'None' : 'Odd', 'value' => $default];
        }
        $field = new RadioButtons([
            'handle' => 'ink',
            'customOptions' => $customOptions,
            'options' => array_map(fn (array $option): array => $option + ['default' => $option['value'] === $default], $options),
        ]);
        $entry = $this->make(Entry::class, [
            'getIsFresh' => false,
            'isFieldModified' => false,
            'isFieldOutdated' => false,
        ]);
        $value = $field->normalizeValue($storedValue, $entry);
        $entry = $this->make(Entry::class, [
            'getFieldValue' => $value,
            'isFieldModified' => false,
            'isFieldOutdated' => false,
        ]);
        $view = Craft::$app->getView();
        $view->setIsDeltaRegistrationActive(true);
        $view->setInitialDeltaValue('ink', 'unchanged');

        try {
            $input = new Crawler($field->getInputHtml($value, null));
        } finally {
            $view->setIsDeltaRegistrationActive(false);
        }
        $checkedLabels = $input->filter('input[type=radio][checked] + label')->each(fn (Crawler $node): string => $node->text());
        self::assertSame($checked !== null ? [$checked] : [], $checkedLabels);
        self::assertSame($modified, $field->getStatus($entry) !== null);
        if ($modified) {
            // the default gets posted when the element is saved, as it differs from the stored value
            self::assertSame($storedValue, $view->getInitialDeltaValues()['ink']);
        }
    }

    public static function radioButtonsExistingValues(): array
    {
        return [
            'empty, with default' => [null, 'teal', false, 'Teal', true],
            'empty, without default' => [null, null, false, null, false],
            'removed option, with default' => ['gone', 'teal', false, 'Teal', true],
            'removed option, with blank default' => ['gone', '', false, 'None', true],
            'empty, with blank default' => [null, '', false, 'None', false],
            'empty, with JSON-like default' => [null, '[1,2]', false, 'Odd', true],
            'selected option, with default' => ['red', 'teal', false, 'Scarlet', false],
            'empty, with default and custom options' => [null, 'teal', true, 'Teal', true],
            'empty, with blank default and custom options' => [null, '', true, 'None', false],
            'empty, without default, with custom options' => [null, null, true, null, false],
            'custom value, with default' => ['Mauve', 'teal', true, 'Other:', false],
        ];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValues(string $type, array $value, array $settings = []): void
    {
        $field = new $type($settings);
        self::assertNull($field->normalizeValueFromRequest($value, null));
        self::assertNull($field->normalizeValue($value, null));
    }

    public static function invalidValues(): array
    {
        return [
            [PlainText::class, ['x']],
            [Color::class, ['red']],
            [Color::class, ['color' => ['red']]],
            [Table::class, ['red'], ['columns' => ['col1' => ['heading' => 'Name', 'handle' => 'name', 'type' => 'singleline']]]],
            [Country::class, ['x']],
            [Link::class, ['value' => ['x']]],
            [Date::class, ['datetime' => ['x']]],
            [Date::class, ['time' => ['x']]],
            [Time::class, ['time' => ['x']]],
            [Date::class, ['time' => '12:00', 'timezone' => 'Unknown/Zone'], ['showTime' => true, 'showTimeZone' => true]],
            [Date::class, ['date' => '2025-06-01', 'tz' => 'Unknown/Zone'], ['showTime' => true, 'showTimeZone' => true]],
        ];
    }

    public function testSwitchToStaticRows(): void
    {
        $field = new Table([
            'columns' => ['col1' => ['heading' => 'Name', 'handle' => 'name', 'type' => 'singleline']],
            'staticRows' => true,
            'defaults' => [['rowId' => 'first', 'col1' => '']],
        ]);
        $rows = $field->normalizeValue([['col1' => 'Ada'], ['col1' => 'Grace']], null);
        self::assertSame(['Ada'], array_column($rows, 'name'));
        self::assertSame(['first'], array_column($rows, 'rowId'));
    }

    public function testStringableDateTime(): void
    {
        $value = new Markup('2025-06-01 13:45', 'UTF-8');
        $date = (new Date())->normalizeValue(['datetime' => $value], null);
        self::assertSame(strtotime('2025-06-01 13:45 UTC'), $date?->getTimestamp());
    }

    public function testStringableTime(): void
    {
        $time = (new Time())->normalizeValue(new Markup('13:45', 'UTF-8'), null);
        self::assertSame('13:45', $time?->format('H:i'));
    }

    public function testNestedDateTimePreservesInstant(): void
    {
        $input = new \DateTimeImmutable('2025-06-01 13:45 America/Los_Angeles');
        $date = (new Date())->normalizeValue(['datetime' => $input], null);
        self::assertSame($input->getTimestamp(), $date?->getTimestamp());
    }

    public function testMalformedLinkOptions(): void
    {
        $field = new Link(['advancedFields' => ['urlSuffix', 'class']]);
        $link = $field->normalizeValue(['value' => 'https://example.com', 'urlSuffix' => ['x'], 'class' => ['x']], null);
        self::assertSame('https://example.com', $link->getUrl());
        self::assertNull($link->class);
    }

    public function testUnavailableLinkType(): void
    {
        $field = new Link(['handle' => 'contact', 'name' => 'Contact', 'types' => ['retired', 'url']]);
        $saved = ['type' => 'retired', 'value' => 'opaque', 'label' => 'Contact us'];
        $entry = new Entry();
        $link = $field->normalizeValue($saved, $entry);

        self::assertSame($saved, $field->serializeValueForDb($link, $entry));
        self::assertSame('', $link->getUrl());
        self::assertStringContainsString('value="url"', $field->getInputHtml($link, $entry));
    }

    public function testOnlyJsonNullIsEmpty(): void
    {
        $field = new Json();
        $entry = new Entry();
        self::assertTrue($field->isValueEmpty($field->normalizeValueFromRequest('null', $entry), $entry));
        self::assertFalse($field->isValueEmpty($field->normalizeValueFromRequest('false', $entry), $entry));
    }

    public function testEmailList(): void
    {
        $field = new Email();
        self::assertNull($field->serializeValue($field->normalizeValue(['x']), null));
    }

    public function testNestedRelationIds(): void
    {
        self::assertSame([], (new Entries())->normalizeValue([[1]], null)->ids());
    }

    public function testBlankCountryCode(): void
    {
        $field = new Addresses(['id' => 1, 'handle' => 'addressesField']);
        $address = $field->normalizeValueFromRequest(['new1' => ['countryCode' => '']], new Entry())->one();
        self::assertSame(Craft::$app->getConfig()->getGeneral()->defaultCountryCode, $address->countryCode);
    }
}
