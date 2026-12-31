<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Conditions;

use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Field\Data\LinkData;
use CraftCms\Cms\Field\Link;
use CraftCms\Cms\Field\LinkTypes\BaseLinkType;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Nodes\Field;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class LinkFieldConditionRule extends TextFieldConditionRule
{
    private const string OPERATOR_TYPE = 'type';

    /**
     * @var string|null The selected link type
     */
    public ?string $linkType = null;

    /** @return list<string> */
    #[\Override]
    protected function operators(): array
    {
        return [
            ...parent::operators(),
            self::OPERATOR_TYPE,
        ];
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function getConfig(): array
    {
        return [
            ...parent::getConfig(),
            'linkType' => $this->linkType,
        ];
    }

    #[\Override]
    protected function operatorLabel(string $operator): string
    {
        return match ($operator) {
            self::OPERATOR_TYPE => t('is of type'),
            default => parent::operatorLabel($operator),
        };
    }

    /** @return list<Node> */
    #[\Override]
    protected function inputNodes(): array
    {
        if ($this->operator !== self::OPERATOR_TYPE) {
            return parent::inputNodes();
        }

        /** @var Link $field */
        $field = $this->field();
        $linkTypeOptions = array_map(
            fn (BaseLinkType $linkType): array => ['value' => $linkType::id(), 'label' => $linkType::displayName()],
            $field->getLinkTypes(),
        );

        return [
            Field::make(t('Link Type'), Choice::make('linkType')
                ->options(array_values($linkTypeOptions))
                ->withoutPlaceholder()
                ->value($this->linkType)),
        ];
    }

    #[\Override]
    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        if ($this->operator !== self::OPERATOR_TYPE) {
            parent::modifyQuery($query, $elementQuery);

            return;
        }

        /** @phpstan-ignore-next-line */
        $valueSql = array_map(fn (Link $field): string|Expression|null => $field->getValueSql('type'), $this->fieldInstances());

        $query->whereNullSafeEquals(count($valueSql) === 1 ? $valueSql[0] : new Coalesce($valueSql), $this->linkType);
    }

    /** @param LinkData|null $value */
    #[\Override]
    protected function matchFieldValue(mixed $value): bool
    {
        if (! $this->field() instanceof Link) {
            return true;
        }

        if ($this->operator === self::OPERATOR_TYPE) {
            return $value?->getType() === $this->linkType;
        }

        // Queries compare the stored link value
        return parent::matchFieldValue($value?->serialize()['value'] ?? null);
    }

    #[\Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'linkType' => ['nullable', 'string'],
        ]);
    }
}
