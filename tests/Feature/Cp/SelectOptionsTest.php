<?php

declare(strict_types=1);

use CraftCms\Aliases\Aliases;
use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Elements\ContentBlock as ContentBlockElement;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;

describe('getEnvSuggestions', function (): void {
    it('returns environment variable suggestions without aliases', function (): void {
        $suggestions = SelectOptions::getEnvSuggestions();

        expect($suggestions)->toHaveCount(1)
            ->and($suggestions[0])->toHaveKey('label')
            ->and($suggestions[0])->toHaveKey('options')
            ->and($suggestions[0]['options'])->toBeArray();
    });

    it('returns suggestions with aliases when includeAliases is true', function (): void {
        $suggestions = SelectOptions::getEnvSuggestions(includeAliases: true);

        expect($suggestions)->toHaveCount(2)
            ->and($suggestions[0])->toHaveKey('label')
            ->and($suggestions[1])->toHaveKey('label')
            ->and($suggestions[0]['options'])->toBeArray()
            ->and($suggestions[1]['options'])->toBeArray();
    });

    it('filters suggestions based on filter callback', function (): void {
        $_SERVER['TEST_SHORT_ENV'] = 'no';
        $_SERVER['TEST_LONG_ENV'] = 'longer';

        $filter = fn ($value) => is_string($value) && strlen($value) > 5;
        $suggestions = SelectOptions::getEnvSuggestions(filter: $filter);
        $values = array_column($suggestions[0]['options'], 'value');

        expect($values)->toContain('$TEST_LONG_ENV')
            ->not->toContain('$TEST_SHORT_ENV');

        foreach ($suggestions[0]['options'] as $suggestion) {
            expect($suggestion)->toHaveKey('label')
                ->and($suggestion)->toHaveKey('data.hint');
        }

        unset($_SERVER['TEST_SHORT_ENV'], $_SERVER['TEST_LONG_ENV']);
    });

    it('excludes HTTP_ prefixed environment variables', function (): void {
        $_SERVER['TEST_NON_HTTP_VAR'] = 'test';
        $_SERVER['HTTP_TEST_VAR'] = 'test';

        $suggestions = SelectOptions::getEnvSuggestions();
        $values = array_column($suggestions[0]['options'], 'value');

        expect($values)->toContain('$TEST_NON_HTTP_VAR')
            ->not->toContain('$HTTP_TEST_VAR');

        unset($_SERVER['TEST_NON_HTTP_VAR'], $_SERVER['HTTP_TEST_VAR']);
    });

    it('formats env var names with $ prefix', function (): void {
        $_SERVER['TEST_FORMAT_ENV_VAR'] = 'test';

        $suggestions = SelectOptions::getEnvSuggestions();
        $values = array_column($suggestions[0]['options'], 'value');

        expect($values)->toContain('$TEST_FORMAT_ENV_VAR');

        foreach ($suggestions[0]['options'] as $suggestion) {
            expect($suggestion['label'])->toStartWith('$');
        }

        unset($_SERVER['TEST_FORMAT_ENV_VAR']);
    });
});

describe('getEnvTextExpanderTriggers', function (): void {
    it('returns position-aware environment and alias triggers', function (): void {
        $_SERVER['TEST_TEXT_EXPANDER'] = 'https://example.com';
        Aliases::set('@testTextExpander', '/path/to/example');

        try {
            $triggers = SelectOptions::getEnvTextExpanderTriggers(includeAliases: true);
            [$directTrigger, $embeddedTrigger, $aliasTrigger] = $triggers;
            $direct = collect($directTrigger['options'])->firstWhere('value', '$TEST_TEXT_EXPANDER');
            $embedded = collect($embeddedTrigger['options'])->firstWhere('value', '${TEST_TEXT_EXPANDER}');
            $alias = collect($aliasTrigger['options'])->firstWhere('value', '@testTextExpander');

            expect($directTrigger['trigger'])->toBe('$')
                ->and($directTrigger['boundary'])->toBe('start')
                ->and($embeddedTrigger['trigger'])->toBe('$')
                ->and($embeddedTrigger['boundary'])->toBe('anywhere')
                ->and($aliasTrigger['trigger'])->toBe('@')
                ->and($aliasTrigger['boundary'])->toBe('start')
                ->and($direct['data']['hint'])->toBe('https://example.com')
                ->and($embedded['label'])->toBe('$TEST_TEXT_EXPANDER')
                ->and($embedded['data']['hint'])->toBe('https://example.com')
                ->and($alias['data']['hint'])->toBe('/path/to/example');
        } finally {
            unset($_SERVER['TEST_TEXT_EXPANDER']);
            Aliases::remove('@testTextExpander');
        }
    });

    it('omits empty triggers', function (): void {
        expect(SelectOptions::getEnvTextExpanderTriggers(true, fn () => false))->toBeEmpty();
    });
});

describe('getObjectTemplateTextExpanderTriggers', function (): void {
    it('uses the base element suggestions by default', function (): void {
        [$trigger] = SelectOptions::getObjectTemplateTextExpanderTriggers();
        $values = array_column($trigger['options'], 'value');

        expect($values)->toContain('{site.handle}')
            ->not->toContain('{owner.id}');
    });

    it('returns built-in, custom field, and nested content block properties', function (): void {
        $nestedField = new PlainText([
            'name' => 'Meta Description',
            'handle' => 'metaDescription',
            'uid' => 'meta-description-field',
        ]);
        $contentBlockLayout = FieldLayout::make(ContentBlockElement::class)
            ->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab) => $tab->add(new CustomField($nestedField)));
        $contentBlock = new ContentBlock([
            'name' => 'SEO',
            'handle' => 'seo',
            'uid' => 'seo-field',
            'fieldLayout' => $contentBlockLayout,
        ]);
        $summary = new PlainText([
            'name' => 'Summary',
            'handle' => 'summary',
            'uid' => 'summary-field',
        ]);
        $layout = FieldLayout::make(Entry::class)
            ->tab(FieldLayout::defaultTabName(), fn (FieldLayoutTab $tab) => $tab
                ->add(new CustomField($summary))
                ->add(new CustomField($contentBlock)));

        [$trigger] = SelectOptions::getObjectTemplateTextExpanderTriggers(Entry::class, [$layout]);
        $options = collect($trigger['options'])->keyBy('value');

        expect($trigger['trigger'])->toBe('{')
            ->and($trigger['boundary'])->toBe('anywhere')
            ->and($options)->toHaveKeys([
                '{site.handle}',
                '{owner.id}',
                '{author.username}',
                '{summary}',
                '{seo.metaDescription}',
            ])
            ->and($options['{seo.metaDescription}']['data']['hint'])->toBe('{seo.metaDescription}')
            ->and($options['{seo.metaDescription}']['keywords'])->toBe(['seo.metaDescription']);
    });
});

describe('getEnvOptions', function (): void {
    it('returns environment variable options', function (): void {
        $_SERVER['TEST_ENV_OPTIONS'] = 'env_option_value';

        $options = SelectOptions::getEnvOptions();
        $option = collect($options[0]['options'])->firstWhere('value', '$TEST_ENV_OPTIONS');

        expect($option)->not->toBeNull()
            ->and($option['label'])->toBe('$TEST_ENV_OPTIONS')
            ->and($option['value'])->toBe('$TEST_ENV_OPTIONS')
            ->and($option['data']['hint'])->toBe('env_option_value');

        unset($_SERVER['TEST_ENV_OPTIONS']);
    });

    it('returns empty array when allowedValues is empty', function (): void {
        expect(SelectOptions::getEnvOptions([]))->toBeEmpty();
    });

    it('filters options by allowedValues', function (): void {
        $_SERVER['TEST_ENV_VAR'] = 'allowed_value';

        $options = SelectOptions::getEnvOptions(['allowed_value', 'other_value']);
        $values = array_column($options[0]['options'], 'value');

        expect($values)->toContain('$TEST_ENV_VAR');

        unset($_SERVER['TEST_ENV_VAR']);
    });

    it('excludes HTTP_ prefixed variables', function (): void {
        $_SERVER['TEST_NON_HTTP'] = 'test';
        $_SERVER['HTTP_TEST'] = 'test';

        $options = SelectOptions::getEnvOptions();
        $values = array_column($options[0]['options'], 'value');

        expect($values)->toContain('$TEST_NON_HTTP')
            ->not->toContain('$HTTP_TEST');

        unset($_SERVER['TEST_NON_HTTP'], $_SERVER['HTTP_TEST']);
    });

    it('includes hint for non-empty values', function (): void {
        $_SERVER['TEST_ENV_WITH_VALUE'] = 'some_value';

        $options = SelectOptions::getEnvOptions();
        $option = collect($options[0]['options'])->firstWhere('value', '$TEST_ENV_WITH_VALUE');

        expect($option)->not->toBeNull()
            ->and($option)->toHaveKey('data')
            ->and($option['data'])->toHaveKey('hint')
            ->and($option['data']['hint'])->toBe('some_value');

        unset($_SERVER['TEST_ENV_WITH_VALUE']);
    });

    it('sorts options alphabetically', function (): void {
        $options = SelectOptions::getEnvOptions();
        $values = array_column($options[0]['options'], 'value');
        $sorted = $values;
        sort($sorted);

        expect($values)->toBe($sorted);
    });
});

describe('getBooleanEnvOptions', function (): void {
    it('returns boolean environment variable options', function (): void {
        $_SERVER['TEST_BOOL_TRUE'] = 'true';
        $_SERVER['TEST_BOOL_FALSE'] = 'false';

        $groups = SelectOptions::getBooleanEnvOptions();
        $foundTrue = false;
        $foundFalse = false;

        foreach ($groups as $options) {
            foreach ($options['options'] as $option) {
                expect($option)->toHaveKey('label')
                    ->and($option)->toHaveKey('value')
                    ->and($option)->toHaveKey('data')
                    ->and($option['data'])->toHaveKey('boolean');

                if ($option['value'] === '$TEST_BOOL_TRUE') {
                    expect($option['data']['boolean'])->toBe('1');
                    $foundTrue = true;
                }

                if ($option['value'] === '$TEST_BOOL_FALSE') {
                    expect($option['data']['boolean'])->toBe('0');
                    $foundFalse = true;
                }
            }
        }

        expect($foundTrue)->toBeTrue()
            ->and($foundFalse)->toBeTrue();

        unset($_SERVER['TEST_BOOL_TRUE'], $_SERVER['TEST_BOOL_FALSE']);
    });

    it('excludes non-boolean values', function (): void {
        $_SERVER['TEST_BOOL_INCLUDED'] = 'true';
        $_SERVER['TEST_NON_BOOL'] = 'not_a_boolean';

        $groups = SelectOptions::getBooleanEnvOptions();
        $values = array_column($groups[0]['options']->all(), 'value');

        expect($values)->toContain('$TEST_BOOL_INCLUDED')
            ->not->toContain('$TEST_NON_BOOL');

        unset($_SERVER['TEST_BOOL_INCLUDED'], $_SERVER['TEST_NON_BOOL']);
    });

    it('excludes empty values', function (): void {
        $_SERVER['TEST_BOOL_INCLUDED'] = 'true';
        $_SERVER['TEST_EMPTY'] = '';

        $groups = SelectOptions::getBooleanEnvOptions();
        $values = array_column($groups[0]['options']->all(), 'value');

        expect($values)->toContain('$TEST_BOOL_INCLUDED')
            ->not->toContain('$TEST_EMPTY');

        unset($_SERVER['TEST_BOOL_INCLUDED'], $_SERVER['TEST_EMPTY']);
    });

    it('handles numeric boolean values', function (): void {
        $_SERVER['TEST_NUM_TRUE'] = '1';
        $_SERVER['TEST_NUM_FALSE'] = '0';

        $groups = SelectOptions::getBooleanEnvOptions();

        $found = 0;
        foreach ($groups as $options) {
            foreach ($options['options'] as $option) {
                if (isset($option['value']) && in_array($option['value'], ['$TEST_NUM_TRUE', '$TEST_NUM_FALSE'])) {
                    expect($option['data']['boolean'])->toBeIn(['0', '1']);
                    $found++;
                }
            }
        }

        expect($found)->toBeGreaterThanOrEqual(2);

        unset($_SERVER['TEST_NUM_TRUE'], $_SERVER['TEST_NUM_FALSE']);
    });
});

describe('getLanguageOptions', function (): void {
    it('returns language options', function (): void {
        $options = SelectOptions::getLanguageOptions();

        expect($options)->not->toBeEmpty();

        foreach ($options as $option) {
            expect($option)->toHaveKey('label')
                ->and($option)->toHaveKey('value')
                ->and($option)->toHaveKey('data');
        }
    });

    it('includes locale IDs when showLocaleIds is true', function (): void {
        $options = SelectOptions::getLanguageOptions(showLocaleIds: true);
        $hasHint = array_any($options, fn (array $option) => isset($option['data']['hint']));

        expect($hasHint)->toBeTrue();
    });

    it('includes localized names when showLocalizedNames is true', function (): void {
        $options = SelectOptions::getLanguageOptions(showLocalizedNames: true);
        $hasHintLang = array_any($options, fn (array $option) => isset($option['data']['hint']));

        expect($hasHintLang)->toBeTrue();
    });

    it('hints each language’s name in that language, whatever the current language, unless it matches the label', function (): void {
        app()->setLocale('de');

        $options = collect(SelectOptions::getLanguageOptions(showLocalizedNames: true))->keyBy('value');

        expect($options['en']['label'])->toBe('Englisch')
            ->and($options['en']['data']['hint'])->toBe('English')
            ->and($options['de']['label'])->toBe('Deutsch')
            ->and($options['de']['data'])->not->toHaveKey('hint')
            ->and($options['fr']['label'])->toBe('Französisch')
            ->and($options['fr']['data']['hint'])->toBe('français');
    });

    it('limits to app locales when appLocales is true', function (): void {
        $allOptions = SelectOptions::getLanguageOptions(appLocales: false);
        $appOptions = SelectOptions::getLanguageOptions(appLocales: true);

        expect(count($appOptions))->toBeLessThanOrEqual(count($allOptions));
    });
});

describe('getDiskOptions', function (): void {
    it('returns disk options', function (): void {
        $options = SelectOptions::getDiskOptions();

        expect($options)->toBeArray();

        foreach ($options as $option) {
            expect($option)->toHaveKey('label')
                ->and($option)->toHaveKey('value');
        }
    });

    it('sorts options by label', function (): void {
        $options = SelectOptions::getDiskOptions();
        $labels = array_column($options, 'label');
        $sorted = $labels;
        sort($sorted);

        expect($labels)->toBe($sorted);
    });

    it('includes manually configured Laravel disks', function (): void {
        config()->set('filesystems.disks.manual-select-options-disk', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/select-options/manual-select-options-disk'),
        ]);

        $values = array_column(SelectOptions::getDiskOptions(), 'value');

        expect($values)->toContain('manual-select-options-disk');
    });

    it('excludes internal disks', function (): void {
        config()->set('filesystems.disks.craft-tmp', [
            'driver' => 'local',
            'root' => storage_path('framework/testing/select-options/craft-tmp'),
        ]);

        $values = array_column(SelectOptions::getDiskOptions(), 'value');

        expect($values)->not->toContain('craft-tmp');
    });
});

describe('getTimeZoneOptions', function (): void {
    it('returns timezone options', function (): void {
        $options = SelectOptions::getTimeZoneOptions();

        expect($options)->not->toBeEmpty();

        foreach ($options as $option) {
            expect($option)->toHaveKey('label')
                ->and($option)->toHaveKey('value')
                ->and($option['label'])->toStartWith('(GMT');
        }
    });

    it('includes UTC timezone', function (): void {
        $options = SelectOptions::getTimeZoneOptions();
        $values = array_column($options, 'value');

        expect($values)->toContain('UTC');
    });

    it('includes hints for non-UTC timezones', function (): void {
        $options = SelectOptions::getTimeZoneOptions();

        foreach ($options as $option) {
            if ($option['value'] !== 'UTC' && str_contains((string) $option['value'], '/')) {
                expect($option)->toHaveKey('data')
                    ->and($option['data'])->toHaveKey('hint');
            }
        }
    });

    it('formats timezone hints correctly', function (): void {
        $options = SelectOptions::getTimeZoneOptions();

        foreach ($options as $option) {
            if (isset($option['data']['hint'])) {
                expect($option['data']['hint'])->not->toContain('_');
            }
        }
    });

    it('accepts custom offset date', function (): void {
        $customDate = new DateTime('2024-07-01');
        $options = SelectOptions::getTimeZoneOptions($customDate);

        expect($options)->not->toBeEmpty();
    });
});

describe('formatEnvOptions', function (): void {
    it('adds optgroup header', function (): void {
        $options = [
            ['label' => '$VAR1', 'value' => '$VAR1'],
            ['label' => '$VAR2', 'value' => '$VAR2'],
        ];

        $formatted = SelectOptions::formatEnvOptions($options);

        expect($formatted[0])->toHaveKey('options')
            ->and($formatted[0]['label'])->toBe('Environment Variables');
    });

    it('sorts options by value', function (): void {
        $options = [
            ['label' => '$ZZZ', 'value' => '$ZZZ'],
            ['label' => '$AAA', 'value' => '$AAA'],
            ['label' => '$MMM', 'value' => '$MMM'],
        ];

        $formatted = SelectOptions::formatEnvOptions($options);
        $values = array_column($formatted[0]['options'], 'value');
        $sorted = $values;
        sort($sorted);

        expect($values)->toBe($sorted);
    });

    it('preserves option data', function (): void {
        $options = [
            [
                'label' => '$VAR1',
                'value' => '$VAR1',
                'data' => ['hint' => 'test hint'],
            ],
        ];

        $formatted = SelectOptions::formatEnvOptions($options);

        expect($formatted[0]['options'][0]['data']['hint'])->toBe('test hint');
    });
});
