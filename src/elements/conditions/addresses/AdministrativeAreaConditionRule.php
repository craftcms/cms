<?php

namespace craft\elements\conditions\addresses;

use CommerceGuys\Addressing\Subdivision\SubdivisionRepository as BaseSubdivisionRepository;
use Craft;
use craft\base\conditions\BaseMultiSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\Address;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\AddressQuery;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\helpers\UrlHelper;

/**
 * Address Administrative Area condition rule.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class AdministrativeAreaConditionRule extends BaseMultiSelectConditionRule implements ElementConditionRuleInterface
{
    public string $countryCode = 'US';

    public function init(): void
    {
        parent::init();

        // Craft used to store GB counties by their names rather than ISO codes
        if ($this->countryCode === 'GB' && !empty($this->getValues())) {
            $codesByName = array_flip((new BaseSubdivisionRepository())->getList(['GB'], 'en')) + [
                'Bristol, City of' => 'BST',
                'Edinburgh, City of' => 'EDH',
                'London, City of' => 'LND',
                'Durham, County' => 'DUR',
                'Vale of Glamorgan, The' => 'VGL',
            ];
            $this->setValues(array_map(fn (string $value) => $codesByName[$value] ?? $value, $this->getValues()));
        }
    }

    public function getConfig(): array
    {
        return array_merge(parent::getConfig(), [
            'countryCode' => $this->countryCode,
        ]);
    }

    protected function defineRules(): array
    {
        return array_merge(parent::defineRules(), [
            [['countryCode'], 'safe'],
        ]);
    }

    public function getLabel(): string
    {
        return Craft::t('app', 'Administrative Area');
    }

    public function getExclusiveQueryParams(): array
    {
        return [];
    }

    protected function options(): array
    {
        $administrativeAreas = $this->countryCode === ''
            ? []
            : Craft::$app->getAddresses()->getSubdivisionRepository()->getList([$this->countryCode], Craft::$app->language);
        // Allow custom states that are currently in the administrative areas list to remain in the list.
        foreach ($this->getValues() as $val) {
            if (!array_key_exists($val, $administrativeAreas)) {
                $administrativeAreas[$val] = $val;
            }
        }

        return $administrativeAreas;
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        /** @var AddressQuery $query */
        $query->administrativeArea($this->paramValue());
    }

    public function matchElement(ElementInterface $element): bool
    {
        /** @var Address $element */
        return $this->matchValue($element->administrativeArea);
    }

    protected function inputHtml(): string
    {
        $countrySelect = Cp::selectFieldHtml([
            'id' => 'country-code',
            'name' => 'countryCode',
            'options' => Craft::$app->getAddresses()->getCountryList(),
            'value' => $this->countryCode,
            'inputAttributes' => [
                'hx' => [
                    'post' => UrlHelper::actionUrl('conditions/render'),
                ],
            ],
        ]);

        $multiSelectId = 'multiselect';

        $adminSelectize =
            Html::hiddenLabel(Html::encode($this->getLabel()), $multiSelectId) .
            Cp::selectizeHtml([
                'id' => $multiSelectId,
                'class' => 'selectize fullwidth',
                'name' => 'values',
                'values' => $this->getValues(),
                'options' => $this->options(),
                'multi' => true,
                'selectizeOptions' => [
                    'create' => true, // Must allow creation since administrative area field on addresses could be free text input
                ],
            ]);

        return $countrySelect . $adminSelectize;
    }
}
