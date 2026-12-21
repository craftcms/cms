<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\FieldLayoutDesigner;

use CraftCms\Cms\Cp\Cp;
use CraftCms\Cms\Cp\Enums\Theme;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Html\StatusHtml;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\Field\Icon as IconField;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Image\Images;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Container\Attributes\Singleton;
use Throwable;
use Yiisoft\Html\Tag\Li;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
class CardDesigner
{
    /**
     * The luminance of the sample images cards are previewed with, Mt. Bachelor at sunset for the light theme
     * (`images/thumb-styles/bachelor-light.jpg`) and under the stars for the dark theme (`bachelor-dark.jpg`), as
     * {@see Images::sample()} measures it.
     */
    private const array PREVIEW_COVER_LUMINANCE = [
        'light' => [
            [[0.389, 0.676], [0.294, 0.592], [0.171, 0.454], [0.116, 0.378]],
            [[0.038, 0.65], [0.025, 0.435], [0.021, 0.198], [0.021, 0.4]],
            [[0.004, 0.04], [0.004, 0.028], [0.004, 0.023], [0.004, 0.024]],
        ],
        'dark' => [
            [[0.01, 0.029], [0.009, 0.027], [0.009, 0.027], [0.009, 0.026]],
            [[0.007, 0.065], [0.007, 0.111], [0.007, 0.095], [0.008, 0.07]],
            [[0.002, 0.02], [0.002, 0.012], [0.002, 0.011], [0.003, 0.014]],
        ],
    ];

    /** @param array<string, mixed> $config */
    public function html(FieldLayout $fieldLayout, array $config = []): string
    {
        $config += [
            'id' => 'cvd'.mt_rand(),
            'disabled' => false,
        ];

        $allOptions = $this->previewOptions($fieldLayout);
        $selectedOptions = [];
        $remainingOptions = [...$allOptions];

        foreach ($fieldLayout->getCardView() as $key) {
            if (isset($allOptions[$key])) {
                $selectedOptions[$key] = $allOptions[$key];
                unset($remainingOptions[$key]);
            }
        }

        // sort the remaining attributes alphabetically, by label
        usort($remainingOptions, fn (array $a, array $b): int => $a['label'] <=> $b['label']);

        // js is initiated via Craft.FieldLayoutDesigner
        $showThumb = $fieldLayout->type::hasThumbs() || $fieldLayout->hasThumbField();

        return view('c::forms.fld.card-view-designer', [
            'id' => $config['id'],
            'disabled' => $config['disabled'],
            'attributeOptions' => [...$selectedOptions, ...$remainingOptions],
            'attributeValues' => array_keys($selectedOptions),
            'previewHtml' => $this->previewHtml($fieldLayout, showThumb: $showThumb),
            'thumbManagement' => $this->thumbManagementHtml($fieldLayout, $config),
        ])->render();
    }

    /**
     * @return array{label:string,value:string}[]
     */
    public function previewOptions(FieldLayout $fieldLayout, bool $withAttributes = true): array
    {
        return $this->cardPreviewOptionsInternal($fieldLayout, '', '', $withAttributes);
    }

    /**
     * @return array{label:string,value:string,icon?:true}[]
     */
    public function thumbOptions(FieldLayout $fieldLayout): array
    {
        return $this->cardThumbOptionsInternal($fieldLayout, '', '');
    }

    /**
     * @throws Throwable
     */
    /**
     * @param  list<string>  $cardElements
     * @param  array{name?: string|null, icon?: string|null}|null  $appearance  The owner's name and icon as they're
     *                                                                          set in its form, which may not be saved yet. Defaults to the saved ones.
     */
    public function previewHtml(FieldLayout $fieldLayout, array $cardElements = [], ?bool $showThumb = null, ?array $appearance = null): string
    {
        $showThumb ??= $fieldLayout->type::hasThumbs() || $fieldLayout->hasThumbField();
        $thumbAlignment = $fieldLayout->getCardThumbAlignment();
        $iconFieldThumb = $showThumb && $this->firstThumbSourceIsIconField($fieldLayout);
        // Icon thumbnails never cover the card.
        $cover = $showThumb && ! $iconFieldThumb && $fieldLayout->getCardThumbStyle() !== 'normal';
        $sampleElement = $this->sampleElement($fieldLayout);
        $sampleUser = $sampleElement instanceof User ? $sampleElement : null;
        $labelText = $sampleUser?->getName() ?? t('The Quick Brown Fox');

        // An Icon field’s thumbnail is an icon, so it shows the Icon field type’s own icon, as an element’s cards would
        // show its value. A sample user shows their default avatar, unless a field supplies the thumbnail.
        $sampleThumbHtml = match (true) {
            $iconFieldThumb => Icons::thumbHtml(IconField::icon()),
            $showThumb && $sampleUser && ! $fieldLayout->hasThumbField() => $sampleUser->getThumbHtml(120),
            default => null,
        };

        // get heading
        $headingHtml = Html::tag('craft-truncate',
            Html::tag('a', Html::tag('span', Html::encode($labelText)), [
                'class' => ['label-link'],
                'href' => '#',
                'aria-disabled' => 'true',
            ]),
            [
                'class' => 'label',
            ]
        );

        // User cards don't show a status badge elsewhere in the CP.
        $labels = [$sampleElement && ! $sampleUser ? app(StatusHtml::class)->componentStatusLabelHtml($sampleElement) : null];
        $bodyHtml = '';

        // get body elements (fields and attributes)
        $cardElements = $fieldLayout->getCardBodyElements();

        foreach ($cardElements as $cardElement) {
            $bodyHtml .= Html::tag('div', $cardElement, [
                'class' => 'card-attribute-preview',
            ]);
        }

        if (! empty(array_filter($labels))) {
            $bodyHtml .= Html::ul()
                ->items(...array_map(fn ($label): Li => Html::li($label)->encode(false), $labels))
                ->class('flex', 'gap-xs')
                // Hidden in the browser while the owner's Show the Status field setting is off.
                ->attribute('data-cvd-status', true)
                ->render();
        }

        // Only when it has something in it, as element cards leave it out (`ElementHtml::cardContentHtml()`).
        if ($bodyHtml !== '') {
            $bodyHtml = Html::tag('div', $bodyHtml, ['class' => 'card-body']);
        }

        $theme = Theme::resolveFor(currentUserElement())->value;
        $previewSrc = Cp::publicAssetUrl("images/thumb-styles/bachelor-$theme.jpg");
        $thumbnailHtml = $showThumb ? Html::tag('img', '', ['src' => $previewSrc, 'alt' => '']) : '';

        return view('c::forms.fld.card-preview', [
            'cvd' => $this,
            'headingHtml' => $headingHtml,
            'bodyHtml' => $bodyHtml,
            'showThumb' => $showThumb,
            'thumbAlignment' => $thumbAlignment,
            'coverSrc' => $cover ? $previewSrc : null,
            'coverLuminance' => self::PREVIEW_COVER_LUMINANCE[$theme],
            'thumbnailHtml' => $thumbnailHtml,
            'sampleThumbHtml' => $sampleThumbHtml,
            'labelText' => $labelText,
            // Only entry cards have a label in their header (their entry type's), which the preview shows as it's set.
            'showHeader' => $fieldLayout->type === Entry::class,
            'headerHtml' => $fieldLayout->type === Entry::class ? $this->previewHeaderHtml($fieldLayout, $appearance) : '',
            // The sample chip shows a status indicator, rather than a label.
            'statusIndicatorHtml' => $sampleElement ? app(StatusHtml::class)->componentStatusIndicatorHtml($sampleElement) : null,
        ])->render();

    }

    /** @param array{name?: string|null, icon?: string|null}|null $appearance */
    private function previewHeaderHtml(FieldLayout $fieldLayout, ?array $appearance): string
    {
        if ($appearance === null) {
            $owner = $fieldLayout->provider;
            $appearance = $owner instanceof EntryType
                ? ['name' => $owner->getUiLabel(), 'icon' => $owner->getIcon()]
                : [];
        }

        $name = $appearance['name'] ?? null;
        $icon = $appearance['icon'] ?? null;

        if (! $name && ! $icon) {
            return '';
        }

        return app(ElementHtml::class)->cardLabelHtml($icon ?: null, $name ?: null);
    }

    private function firstThumbSourceIsIconField(FieldLayout $fieldLayout): bool
    {
        $layoutElement = $fieldLayout->getElementByKey($fieldLayout->thumbSources[0] ?? '');

        try {
            return $layoutElement instanceof CustomField && $layoutElement->getField() instanceof IconField;
        } catch (FieldNotFoundException) {
            return false;
        }
    }

    /**
     * Returns a sample element to preview cards and chips with, if the element type has statuses: a live entry,
     * or an active user with a name (and so a default avatar).
     */
    private function sampleElement(FieldLayout $fieldLayout): ?ElementInterface
    {
        if (! $fieldLayout->type::hasStatuses()) {
            return null;
        }

        $element = new ($fieldLayout->type)();

        // Published, so it shows as live rather than pending.
        if (property_exists($element, 'postDate')) {
            $element->postDate = now();
        }

        if ($element instanceof User) {
            $element->firstName = 'Olive';
            $element->lastName = 'Craften';
            $element->fullName = 'Olive Craften';
            $element->active = true;
            // Fixed, so the avatar's colors (picked from its first two bytes) stay the same: teal to violet.
            $element->uid = '181d3c1a-0000-4000-8000-000000000000';
        }

        return $element;
    }

    /** @return array<string, array<string, string|null>> */
    private function cardPreviewOptionsInternal(
        FieldLayout $fieldLayout,
        string $keyPrefix,
        string $labelPrefix,
        bool $withAttributes,
    ): array {
        $allOptions = [];

        if ($withAttributes) {
            foreach ($fieldLayout->type::cardAttributes($fieldLayout) as $key => $attribute) {
                $allOptions[$keyPrefix.$key] = [
                    'label' => $labelPrefix.$attribute['label'],
                    'placeholder' => $attribute['placeholder'] ?? null,
                ];
            }
        }

        foreach ($fieldLayout->getAllElements() as $layoutElement) {
            if ($layoutElement instanceof CustomField) {
                try {
                    $field = $layoutElement->getField();
                } catch (FieldNotFoundException) {
                    continue;
                }
                if ($field instanceof ContentBlock) {
                    $allOptions += $this->cardPreviewOptionsInternal(
                        $field->getFieldLayout(),
                        "{$keyPrefix}contentBlock:$layoutElement->uid.",
                        sprintf('%s%s → ', $labelPrefix, $layoutElement->label()),
                        false,
                    );

                    continue;
                }
            }

            if ($layoutElement instanceof BaseField && $layoutElement->previewable()) {
                $allOptions[$keyPrefix.$layoutElement->key()] = [
                    'label' => sprintf('%s%s', $labelPrefix, $layoutElement->label()),
                ];
            }
        }

        foreach ($fieldLayout->getGeneratedFields() as $field) {
            if (($field['name'] ?? '') !== '') {
                $allOptions["generatedField:{$field['uid']}"] = [
                    'label' => $field['name'],
                ];
            }
        }

        foreach ($allOptions as $key => &$option) {
            $option['value'] ??= $key;
        }

        return $allOptions;
    }

    /** @return array<string, array{label: string, value: string, icon?: true}> */
    private function cardThumbOptionsInternal(
        FieldLayout $fieldLayout,
        string $keyPrefix,
        string $labelPrefix,
    ): array {
        $allOptions = [];

        foreach ($fieldLayout->getAllElements() as $layoutElement) {
            if ($layoutElement instanceof CustomField) {
                try {
                    $field = $layoutElement->getField();
                } catch (FieldNotFoundException) {
                    continue;
                }
                if ($field instanceof ContentBlock) {
                    $allOptions += $this->cardThumbOptionsInternal(
                        $field->getFieldLayout(),
                        "{$keyPrefix}contentBlock:$layoutElement->uid.",
                        sprintf('%s%s → ', $labelPrefix, $layoutElement->label()),
                    );

                    continue;
                }
            }

            if ($layoutElement instanceof BaseField && $layoutElement->thumbable()) {
                $allOptions[$keyPrefix.$layoutElement->key()] = array_filter([
                    'label' => sprintf('%s%s', $labelPrefix, $layoutElement->label()),
                    // Icon fields' thumbnails are icons, which never cover the card.
                    'icon' => $layoutElement instanceof CustomField && $layoutElement->getField() instanceof IconField,
                ]);
            }
        }

        foreach ($allOptions as $key => &$option) {
            $option['value'] ??= $key;
        }

        return $allOptions;
    }

    /** @param array<string, mixed> $config */
    private function thumbManagementHtml(FieldLayout $fieldLayout, array $config): string
    {
        $config += [
            'disabled' => false,
        ];

        $options = array_values($this->thumbOptions($fieldLayout));
        $iconSources = array_column(array_filter($options, fn (array $option) => $option['icon'] ?? false), 'value');
        $options = array_map(fn (array $option): array => ['label' => $option['label'], 'value' => $option['value']], $options);

        // Entries can show their entry type’s icon. The card view designer only keeps the option while an icon is selected.
        $iconOption = $fieldLayout->type === Entry::class
            ? ['label' => t('Entry type icon'), 'value' => FieldLayout::ENTRY_TYPE_ICON_THUMB_SOURCE]
            : null;
        $options = array_filter([...$options, $iconOption]);
        usort($options, fn (array $a, array $b): int => $a['label'] <=> $b['label']);

        // radio button switch that lets you choose whether the thumb alignment should be start or end
        $orientation = I18N::getLocale()->getOrientation();
        $showThumb = $fieldLayout->type::hasThumbs() || $fieldLayout->hasThumbField();
        // Icon thumbnails never cover the card, so they keep their alignment.
        $cover = $fieldLayout->getCardThumbStyle() === 'cover'
            && ! array_intersect([FieldLayout::ENTRY_TYPE_ICON_THUMB_SOURCE, ...$iconSources], $fieldLayout->thumbSources);

        return view('c::forms.fld.thumb-management', [
            'options' => $options,
            'iconOption' => $iconOption,
            'iconSources' => $iconSources,
            'thumbSources' => $fieldLayout->thumbSources,
            'thumbAlignment' => $fieldLayout->getCardThumbAlignment(),
            'thumbStyle' => $fieldLayout->getCardThumbStyle(),
            'showThumbAlignment' => $showThumb && ! $cover,
            'styleOptions' => [
                ['value' => 'normal', 'label' => t('Normal')],
                ['value' => 'cover', 'label' => t('Cover')],
                ['value' => 'auto', 'label' => t('Auto')],
            ],
            'disabled' => $config['disabled'],
            'alignmentOptions' => [
                [
                    'value' => 'start',
                    // The family prefix is required for the client-side icon fetch;
                    // these live in custom-icons/, not the default solid/ folder.
                    'icon' => $orientation === 'ltr' ? 'custom-icons/slideout-left' : 'custom-icons/slideout-right',
                    'label' => $orientation === 'ltr' ? t('Left') : t('Right'),
                ],
                [
                    'value' => 'end',
                    'icon' => $orientation === 'ltr' ? 'custom-icons/slideout-right' : 'custom-icons/slideout-left',
                    'label' => $orientation === 'ltr' ? t('Right') : t('Left'),
                ],
            ],
        ])->render();
    }
}
