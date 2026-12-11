<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui\Controls;

use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Contracts\ReadableValueControl;
use CraftCms\Cms\Ui\Contracts\WritableValueControl;
use CraftCms\Cms\Ui\ControlPayload;
use CraftCms\Cms\Ui\Controls\Concerns\HasLinkFieldSettings;
use CraftCms\Cms\Ui\UiHtmlRenderer;

/**
 * A Link Control. Its canonical value is an object with required `type` and
 * `value` strings, an optional `label`, and the optional advanced attributes
 * (`urlSuffix`, `target`, `title`, `class`, `id`, `rel`, `ariaLabel`,
 * `download`, and `filename`). Each edit applies as it's made. A control too
 * narrow for its link type and destination side by side shows the link as a
 * chip, edited in a popover. A link of a type the control doesn't offer is
 * kept as it is: it shows as a chip that can only be removed.
 *
 * @since 6.0.0
 */
class Link extends Control implements ReadableValueControl, WritableValueControl
{
    use HasLinkFieldSettings;

    private bool $compact = false;

    public static function renderHtml(ControlPayload $control, mixed $value, array $attributes, UiHtmlRenderer $renderer): string
    {
        $value = is_array($value) ? $value : [];

        return Html::tag('craft-link-field', '', [
            'types' => Json::encode($control->props['types'] ?? []),
            'model-value' => Json::encode($value),
            'name' => $attributes['name'],
            'show-label-field' => $control->props['showLabelField'] ?? false,
            'advanced-fields' => Json::encode($control->props['advancedFields'] ?? []),
            'disabled' => $attributes['name'] === null,
            'live' => true,
            'compact' => $control->props['compact'] ?? false,
        ]);
    }

    /**
     * Keeps the control one line tall, as in table cells: its label and
     * advanced attributes open in a popover.
     */
    public function compact(bool $compact = true): static
    {
        $this->compact = $compact;

        return $this;
    }

    /**
     * @param  list<string>  $typeIds
     *
     * @deprecated in 6.0.0-beta.3. Links whose type isn’t available are always locked now.
     */
    public function registeredTypes(array $typeIds): static
    {
        Deprecator::log('Link::registeredTypes()', '`Link::registeredTypes()` is deprecated and no longer has any effect.');

        return $this;
    }

    public function component(): string
    {
        return 'craft:link';
    }

    /** @return array<string, mixed> */
    #[\Override]
    public function emptyValue(): mixed
    {
        return [];
    }

    #[\Override]
    public function props(mixed $value = null): array
    {
        return $this->linkFieldSettingsProps() + [
            'compact' => $this->compact,
        ];
    }
}
