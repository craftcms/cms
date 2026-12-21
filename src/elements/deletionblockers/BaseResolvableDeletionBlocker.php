<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\elements\deletionblockers;

use Craft;
use craft\base\Chippable;
use craft\base\ElementInterface;
use craft\base\FieldLayoutProviderInterface;
use craft\helpers\Html;
use craft\models\FieldLayout;
use yii\base\BaseObject;

/**
 * BaseResolvableDeletionBlocker defines a base implementation for resolvable deletion blockers.
 *
 * The control panel lists the blocker’s items, and offers one button that resolves it.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
abstract class BaseResolvableDeletionBlocker extends BaseObject implements ResolvableDeletionBlockerInterface
{
    /**
     * @var bool Whether the blocker’s details should be expanded when the modal opens.
     */
    public bool $expandDetails = true;

    /**
     * @var array Action buttons to show before the one that resolves the blocker, such as one that moves the elements
     * somewhere else. See [[DeletionBlockerInterface::getActions()]] for the keys each one can have.
     */
    public array $additionalActions = [];

    /**
     * @var array{label: string, count: int|null, description: string}[]
     */
    private array $items;

    /**
     * @var array<string, FieldLayout[]> Field layouts fetched from their element types, indexed by element type
     */
    private array $typeLayouts = [];

    /**
     * Returns the items that the deletion will affect.
     *
     * @return array{label: string, count: int|null, description: string}[]
     */
    abstract protected function defineItems(): array;

    /**
     * Returns the message shown once the blocker is resolved in the control panel.
     */
    abstract protected function getResolvedMessage(): string;

    public function getItems(): array
    {
        return $this->items ??= $this->defineItems();
    }

    public function isActive(): bool
    {
        return !empty($this->getItems());
    }

    public function getDetails(): ?string
    {
        return Html::ul(array_map(
            fn (array $item): string => Html::tag('strong', Html::encode($item['label'])) . ' – ' . Html::encode($item['description']),
            $this->getItems(),
        ), ['encode' => false]);
    }

    public function getActions(): array
    {
        return [
            ...$this->additionalActions,
            [
                'icon' => $this->isDestructive() ? 'trash' : 'xmark',
                'label' => $this->getResolutionLabel(),
                'destructive' => $this->isDestructive(),
                'callback' => Html::jsWithVars(fn ($message): string => "resolve($message);", [
                    $this->getResolvedMessage(),
                ]),
            ],
        ];
    }

    /**
     * Returns whether the blocker’s action is destructive, such as moving elements to the trash.
     */
    protected function isDestructive(): bool
    {
        return false;
    }

    /**
     * Returns a field layout’s name, such as the name of the entry type it belongs to.
     */
    protected function layoutLabel(FieldLayout $layout): string
    {
        $provider = $this->layoutProvider($layout);

        if ($provider instanceof Chippable) {
            return $provider->getUiLabel();
        }

        /** @var class-string<ElementInterface> $elementType */
        $elementType = $layout->type;

        return Craft::t('app', '{type} field layout', [
            'type' => $elementType::displayName(),
        ]);
    }

    /**
     * Returns what a field layout belongs to, such as an entry type, if its element type knows.
     */
    protected function layoutProvider(FieldLayout $layout): ?FieldLayoutProviderInterface
    {
        /** @var class-string<ElementInterface> $elementType */
        $elementType = $layout->type;

        // Fetch the layout from its element type, so it has a chance to supply its provider
        $this->typeLayouts[$elementType] ??= $elementType::fieldLayouts(null);

        foreach ($this->typeLayouts[$elementType] as $typeLayout) {
            if ($typeLayout->uid === $layout->uid) {
                return $typeLayout->provider;
            }
        }

        return null;
    }

    /**
     * Returns a sentence that says how many elements have a value, such as “42 entries have a value.”
     *
     * @param class-string<ElementInterface>|null $elementType
     */
    protected static function valueCountDescription(?string $elementType, ?int $count): string
    {
        if ($count === null) {
            return Craft::t('app', 'Values couldn’t be counted.');
        }

        return Craft::t('app', '{count, number} {count, plural, =1{{type} has} other{{pluralType} have}} a value.', [
            'count' => $count,
            'type' => $elementType ? $elementType::lowerDisplayName() : Craft::t('app', 'element'),
            'pluralType' => $elementType ? $elementType::pluralLowerDisplayName() : Craft::t('app', 'elements'),
        ]);
    }
}
