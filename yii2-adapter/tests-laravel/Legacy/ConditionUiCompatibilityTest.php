<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Tests\Legacy;

use craft\base\conditions\BaseSelectConditionRule;
use craft\elements\conditions\addresses\AdministrativeAreaConditionRule;
use craft\elements\conditions\assets\FileSizeConditionRule;
use craft\elements\conditions\DateCreatedConditionRule;
use craft\elements\conditions\entries\AuthorConditionRule;
use craft\elements\conditions\HasUrlConditionRule;
use craft\elements\conditions\IdConditionRule;
use craft\elements\conditions\RelatedToConditionRule;
use craft\elements\conditions\StatusConditionRule;
use craft\elements\conditions\TitleConditionRule;
use CraftCms\Cms\Condition\ConditionBuilder;
use CraftCms\Cms\Condition\ConditionRuleRenderer;
use CraftCms\Cms\Condition\Conditions;
use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\InputNamespace;
use Symfony\Component\DomCrawler\Crawler;

class LegacyTitleInputRule extends TitleConditionRule
{
    protected function inputHtml(): string
    {
        HtmlStack::js('window.legacyConditionInput = ' . json_encode(InputNamespace::namespaceInputName('value')) . ';');

        return '<input name="value" value="plugin">';
    }
}

it('captures legacy input overrides in a UI bridge', function(): void {
    $rule = new LegacyTitleInputRule();
    $rule->condition = new ElementCondition(Entry::class);

    expect(app(ConditionRuleRenderer::class)->render($rule))
        ->toContain('name="operator"')
        ->toContain('name="value" value="plugin"');
});

it('captures a complete legacy HTML override', function(): void {
    $rule = new class() extends TitleConditionRule {
        public function getHtml(): string
        {
            return '<input name="custom" value="full-override">';
        }
    };

    expect(app(ConditionRuleRenderer::class)->render($rule))->toContain('full-override')->not->toContain('name="operator"');
});

it('preserves inputOptions overrides', function(): void {
    $rule = new class() extends TitleConditionRule {
        protected function inputOptions(): array
        {
            return parent::inputOptions() + ['placeholder' => 'plugin-placeholder'];
        }
    };
    $rule->condition = new ElementCondition(Entry::class);

    expect($rule->getHtml())->toContain('plugin-placeholder');
    expect(app(ConditionRuleRenderer::class)->render($rule))->toContain('plugin-placeholder');
});

it('keeps names and registered scripts in the same builder namespace', function(): void {
    $rule = new LegacyTitleInputRule();
    $rule->condition = new ElementCondition(Entry::class);
    $html = InputNamespace::namespaceInputs(fn() => app(ConditionRuleRenderer::class)->render($rule), 'settings[conditionRules][1]');

    expect($html)->toContain('name="settings[conditionRules][1][value]"')
        ->not->toContain('settings[conditionRules][1][settings]');
    expect(HtmlStack::bodyHtml())->toContain('settings[conditionRules][1][value]');
});

it('supports direct legacy builders and restores canonical rule configs', function(): void {
    $condition = new \craft\elements\conditions\ElementCondition(Entry::class);
    $rule = new TitleConditionRule();
    $rule->value = 'example';
    $condition->addConditionRule($rule);

    expect($condition->getBuilderHtml())->toContain('example');
    expect($rule->getConfig()['class'])->toBe(\CraftCms\Cms\Element\Conditions\TitleConditionRule::class);
    expect(app(Conditions::class)->createConditionRule(TitleConditionRule::class)::class)->toBe(\CraftCms\Cms\Element\Conditions\TitleConditionRule::class);
});

it('bridges plugins extending the legacy base rule without invoking modern value fields', function(): void {
    $rule = new class() extends BaseSelectConditionRule {
        public function getLabel(): string
        {
            return 'Plugin rule';
        }

        protected function options(): array
        {
            throw new \LogicException('The plugin owns the input HTML.');
        }

        protected function inputHtml(): string
        {
            return '<input name="value" value="custom-base-input">';
        }
    };

    expect(app(ConditionRuleRenderer::class)->render($rule))->toContain('custom-base-input');
});

it('preserves the submitted input names for legacy rule families', function(string $class, array $config, array $names): void {
    $rule = new $class($config);
    $rule->condition = new ElementCondition(Entry::class);

    $crawler = new Crawler(app(ConditionRuleRenderer::class)->render($rule));

    expect($crawler->filter('[name]')->extract(['name']))->toContain(...$names);
})->with([
    'text' => [TitleConditionRule::class, ['value' => 'example'], ['operator', 'value']],
    'number range' => [IdConditionRule::class, ['operator' => 'between', 'value' => '10', 'maxValue' => '20'], ['value', 'maxValue']],
    'lightswitch' => [HasUrlConditionRule::class, [], ['value']],
    'membership' => [StatusConditionRule::class, [], ['values[]']],
    'date range' => [DateCreatedConditionRule::class, ['rangeType' => 'range'], ['startDate[date]', 'endDate[date]']],
    'author' => [AuthorConditionRule::class, [], ['elementIds']],
    'related element' => [RelatedToConditionRule::class, [], ['elementType', 'elementIds']],
    'file size' => [FileSizeConditionRule::class, [], ['value', 'unit']],
    'administrative area' => [AdministrativeAreaConditionRule::class, ['countryCode' => 'US'], ['countryCode', 'values[]']],
]);

it('scopes legacy plugin inputs and refreshes through the condition UI', function(): void {
    $rule = new LegacyTitleInputRule();
    $rule->condition = new ElementCondition(Entry::class);
    $payload = app(ConditionBuilder::class)->resolveRule($rule);
    $control = $payload->ui->nodes[0]->control;

    expect($control->props['fragment']['html'])->toContain("name=\"_conditionRules[{$rule->uid}][value]\"")
        ->and($control->props['expandValues'])->toBeTrue()
        ->and($control->reactive)->toBeTrue()
        ->and($control->deltaGroup)->toBe(['_conditionRules', $rule->uid]);
    expect(HtmlStack::bodyHtml())->toBe('');
    expect($control->props['fragment']['bodyHtml'])->toContain("_conditionRules[{$rule->uid}][value]");
});
