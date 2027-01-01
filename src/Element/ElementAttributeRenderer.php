<?php

declare(strict_types=1);

namespace CraftCms\Cms\Element;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Html\PreviewHtml;
use CraftCms\Cms\Cp\Html\StatusHtml;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Field\ContentBlock as ContentBlockField;
use CraftCms\Cms\Field\Contracts\EagerLoadingFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\PreviewableFieldInterface;
use CraftCms\Cms\Field\Elements\ContentBlock as ContentBlockElement;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\Field\Exceptions\InvalidFieldException;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Translation\Locale;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use DateTimeInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Stringable;
use Twig\Markup;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
readonly class ElementAttributeRenderer
{
    public function __construct(
        private Fields $fields,
    ) {}

    /**
     * Renders the HTML for a given element attribute in table and card views.
     *
     * @param  ElementInterface&Element  $element  The element instance
     * @param  string  $attribute  The attribute name
     * @return string|Stringable The rendered HTML
     */
    public function render(ElementInterface $element, string $attribute): string|Stringable
    {
        if (str_starts_with($attribute, 'contentBlock:')) {
            return $this->renderContentBlockAttribute($element, $attribute);
        }

        if (str_starts_with($attribute, 'generatedField:')) {
            return $this->renderGeneratedFieldAttribute($element, $attribute);
        }

        return match ($attribute) {
            'id' => (string) $element->getCanonicalId(),
            'uid' => $element->getCanonicalUid(),
            'ancestors' => $this->renderAncestorsAttribute($element),
            'parent' => $this->renderParentAttribute($element),
            'status' => app(StatusHtml::class)->componentStatusLabelHtml($element),
            'link' => $this->renderLinkAttribute($element),
            'uri' => $this->renderUriAttribute($element),
            'slug' => $this->renderSlugAttribute($element),
            'revisionNotes' => $this->renderRevisionNotesAttribute($element),
            'revisionCreator' => $this->renderRevisionCreatorAttribute($element),
            'drafts' => $this->renderDraftsAttribute($element),
            default => $this->renderCustomFieldOrDefault($element, $attribute),
        };
    }

    /**
     * Renders the inline input HTML for a given element attribute.
     *
     * @param  ElementInterface&Element  $element  The element instance
     * @param  string  $attribute  The attribute name
     * @return string|Stringable The rendered inline input HTML
     */
    public function renderInlineInput(ElementInterface $element, string $attribute): string|Stringable
    {
        $field = null;

        if (str_starts_with($attribute, 'contentBlock:')) {
            [$block, $nestedAttribute, $field] = $this->resolveContentBlockAttribute($element, $attribute);

            return $block ? InputNamespace::namespaceInputs(
                fn (): string|\Stringable => $this->renderInlineInput($block, $nestedAttribute),
                "$field->handle[fields]",
            ) : '';
        }

        if (preg_match('/^field:(.+)/', $attribute, $matches)) {
            $fieldUid = $matches[1];
            $field = $element->getFieldLayout()?->getFieldByUid($fieldUid);
        } elseif (preg_match('/^fieldInstance:(.+)/', $attribute, $matches)) {
            $instanceUid = $matches[1];
            $layoutElement = $element->getFieldLayout()?->getElementByUid($instanceUid);
            if ($layoutElement instanceof CustomField) {
                try {
                    $field = $layoutElement->getField();
                } catch (FieldNotFoundException) {
                }
            }

            $field ??= $this->getFieldFromAlternativeLayouts($element, $instanceUid);
        }

        if ($field !== null) {
            if ($field instanceof InlineEditableFieldInterface) {
                $layoutElement = $field->layoutElement;
                /** @var CustomField $layoutElement */
                if ($layoutElement && $layoutElement->showInForm($element) && $layoutElement->editable($element)) {
                    if ($field instanceof EagerLoadingFieldInterface && $element->hasEagerLoadedElements($field->handle)) {
                        $value = $element->getEagerLoadedElements($field->handle);
                    } else {
                        try {
                            $value = $element->getFieldValue($field->handle);
                        } catch (InvalidFieldException) {
                            return '';
                        }
                    }

                    $context = $this->inlineUiContext([
                        $field->handle => $element->errors()->get("field:$field->handle"),
                    ]);
                    $control = InputNamespace::with(null, fn (): Control => $field->uiControl(new FieldContext(
                        path: $field->handle,
                        value: $value,
                        element: $element,
                        ui: $context,
                        inline: true,
                    )));

                    return $this->renderInlineUi(Ui::make([UiField::make(control: $control)]), context: $context);
                }
            }
        }

        // The element's own HTML, which covers attributes it defines itself, such as a plugin's table attributes
        return $element->getAttributeHtml($attribute);
    }

    /**
     * The table's HTML transport carries Ui data, not generated inputs. The
     * active Twig namespace is resolved now because Vue mounts after that scope
     * has ended. Plugin HTML continues through the existing HTML hook chain.
     *
     * @param  array<string, list<string>>  $errors
     */
    public function renderInlineUi(Ui $ui, array $errors = [], ?UiContext $context = null): string
    {
        $payload = app(UiResolver::class)->resolve($ui, $context ?? $this->inlineUiContext($errors));

        return Html::tag('craft-inline-attribute-ui', '', [
            'data-payload' => Json::encode($payload),
        ]);
    }

    /** @param array<string, list<string>> $errors */
    private function inlineUiContext(array $errors): UiContext
    {
        return new UiContext(
            namespace: preg_split('/[\[\]]+/', InputNamespace::get() ?? '', flags: PREG_SPLIT_NO_EMPTY),
            errors: $errors,
        );
    }

    public function attributeHtml(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            $localeId = I18N::getFormattingLocale()->id;
            $textLocaleId = I18N::getLocale()->id;
            $formatter = once(function () use ($localeId, $textLocaleId) {
                $formatter = I18N::getLocaleById($localeId)->getFormatter();
                $formatter->textLocale = $textLocaleId;

                return $formatter;
            });

            return Html::tag('span', $formatter->asTimestamp($value, Locale::LENGTH_SHORT), [
                'title' => $formatter->asDatetime($value, Locale::LENGTH_SHORT, true),
                'lang' => $formatter->timestampLang($value, Locale::LENGTH_SHORT),
            ]);
        }

        if (is_bool($value)) {
            if (! $value) {
                return '';
            }

            return Html::tag('span', '', [
                'class' => 'checkbox-icon',
                'role' => 'img',
                'title' => t('Enabled'),
                'aria' => [
                    'label' => t('Enabled'),
                ],
            ]);
        }

        if ($value instanceof Markup) {
            return (string) $value;
        }

        if (is_object($value) && ! $value instanceof Stringable) {
            return '';
        }

        return Html::encode(strip_tags((string) $value));
    }

    public function linkAttributeHtml(?string $url): string
    {
        return Html::beginTag('a', [
            'href' => $url,
            'rel' => 'noopener',
            'target' => '_blank',
            'title' => t('Visit webpage'),
        ]).
            Html::tag('span', Icons::svg('world'), [
                'class' => ['cp-icon', 'small', 'inline-flex'],
            ]).
            Html::tag('span', t('View'), ['class' => 'sr-only']).
            Html::tag('span', t('Opens in a new window'), ['class' => 'sr-only']).
            Html::endTag('a');
    }

    public function uriAttributeHtml(?string $value, ?string $url): string
    {
        $content = Html::tag('span', $value, ['dir' => 'ltr']).
            Html::tag('span', t('Opens in a new window'), ['class' => 'sr-only']);

        return Html::a($content, $url, [
            'href' => $url,
            'rel' => 'noopener',
            'target' => '_blank',
            'class' => 'go',
            'title' => t('Visit webpage'),
        ]);
    }

    private function getSourceElement(ElementInterface $element): ElementInterface
    {
        return $element->isProvisionalDraft ? $element->getCanonical() : $element;
    }

    private function renderAncestorsAttribute(ElementInterface $element): string
    {
        $ancestors = $this->getSourceElement($element)->getAncestors();

        if (! $ancestors instanceof ElementCollection || $ancestors->isEmpty()) {
            return '';
        }

        $html = Html::beginTag('ul', ['class' => 'path']);
        foreach ($ancestors as $ancestor) {
            $html .= Html::tag('li', app(ElementHtml::class)->elementChipHtml($ancestor));
        }

        return $html.Html::endTag('ul');
    }

    private function renderParentAttribute(ElementInterface $element): string
    {
        $parent = $this->getSourceElement($element)->getParent();

        return $parent ? app(ElementHtml::class)->elementChipHtml($parent) : '';
    }

    private function renderLinkAttribute(ElementInterface $element): string
    {
        $sourceElement = $this->getSourceElement($element);

        if (
            ElementHelper::isDraftOrRevision($sourceElement) ||
            ! $sourceElement->enabled ||
            ! $sourceElement->getEnabledForSite() ||
            $sourceElement->archived
        ) {
            return '';
        }

        $url = $sourceElement->getUrl();

        return $url !== null ? $this->linkAttributeHtml($url) : '';
    }

    private function renderUriAttribute(ElementInterface $element): string
    {
        $sourceElement = $this->getSourceElement($element);

        if ($sourceElement->getIsDraft() && ElementHelper::isTempSlug($sourceElement->slug)) {
            return '';
        }

        $url = $sourceElement->getUrl();

        if ($url === null) {
            return '';
        }

        if ($sourceElement->getIsHomepage()) {
            // The label is text rather than the icon's alt text, so the link keeps its name even without the icon.
            $value = Html::tag('span', Icons::svg('home'), [
                'class' => ['cp-icon', 'small', 'inline-flex'],
            ]).
                Html::tag('span', t('Homepage'), ['class' => 'sr-only']);
        } else {
            $find = ['/'];
            $replace = ['/<wbr>'];

            $wordSeparator = Cms::config()->slugs->wordSeparator;

            if ($wordSeparator) {
                $find[] = $wordSeparator;
                $replace[] = $wordSeparator.'<wbr>';
            }

            $value = str_replace($find, $replace, $sourceElement->uri);
        }

        return $this->uriAttributeHtml($value, $url);
    }

    private function renderSlugAttribute(ElementInterface $element): string
    {
        if ($element->getIsDraft() && ElementHelper::isTempSlug($element->slug)) {
            return '';
        }

        return Html::encode($element->slug ?? '');
    }

    private function renderRevisionNotesAttribute(ElementInterface $element): string
    {
        $revision = $this->getSourceElement($element)->getCurrentRevision();

        return $revision ? Html::encode($revision->revisionNotes) : '';
    }

    private function renderRevisionCreatorAttribute(ElementInterface $element): string
    {
        $revision = $this->getSourceElement($element)->getCurrentRevision();

        if (! $revision) {
            return '';
        }

        $creator = $revision->getRevisionCreator();

        return $creator ? app(ElementHtml::class)->elementChipHtml($creator) : '';
    }

    private function renderDraftsAttribute(ElementInterface $element): string
    {
        $sourceElement = $this->getSourceElement($element);

        if (! $sourceElement->hasEagerLoadedElements('drafts')) {
            return '';
        }

        $drafts = $sourceElement->getEagerLoadedElements('drafts')->all();

        foreach ($drafts as $draft) {
            /** @var ElementInterface $draft */
            $draft->setUiLabel($draft->draftName);
        }

        return app(PreviewHtml::class)->elementPreviewHtml(
            $drafts,
            showThumb: false,
            showDraftName: false,
        );
    }

    private function renderCustomFieldOrDefault(ElementInterface $element, string $attribute): string
    {
        if (preg_match('/^(field|fieldInstance):(.+)/', $attribute, $matches)) {
            $uid = $matches[2];
            if ($matches[1] === 'field') {
                $field = $this->fields->getFieldByUid($uid);
            } else {
                $layoutElement = $element->getFieldLayout()?->getElementByUid($uid);
                if ($layoutElement instanceof CustomField) {
                    try {
                        $field = $layoutElement->getField();
                    } catch (FieldNotFoundException) {
                    }
                }
                $field ??= $this->getFieldFromAlternativeLayouts($element, $uid) ?? null;
            }

            if (isset($field) && $field instanceof PreviewableFieldInterface) {
                if ($field instanceof EagerLoadingFieldInterface && $element->hasEagerLoadedElements($field->handle)) {
                    $value = $element->getEagerLoadedElements($field->handle);
                } else {
                    try {
                        $value = $element->getFieldValue($field->handle);
                    } catch (InvalidFieldException) {
                        return '';
                    }
                }

                return $field->getPreviewHtml($value, $element);
            }

            return '';
        }

        return $this->attributeHtml($element->{$attribute});
    }

    private function renderContentBlockAttribute(ElementInterface $element, string $attribute): string|Stringable
    {
        [$block, $nestedAttribute] = $this->resolveContentBlockAttribute($element, $attribute);

        return $block?->getAttributeHtml($nestedAttribute) ?? '';
    }

    /**
     * Resolves a `contentBlock:` table attribute key to the referenced Content Block and its own
     * (relative) attribute key.
     *
     * @return array{0: ContentBlockElement|null, 1: string, 2: ContentBlockField|null}
     */
    private function resolveContentBlockAttribute(ElementInterface $element, string $attribute): array
    {
        $parts = explode('.', $attribute);
        $uid = Str::after(array_shift($parts), 'contentBlock:');

        $field = null;
        $layoutElement = $element->getFieldLayout()?->getElementByUid($uid);
        if ($layoutElement instanceof CustomField) {
            try {
                $field = $layoutElement->getField();
            } catch (FieldNotFoundException) {
            }
        }

        if (! $field instanceof ContentBlockField) {
            $field = $this->contentBlockFieldFromLayoutElementUid($element, $uid);
        }

        if (! $field instanceof ContentBlockField) {
            return [null, '', null];
        }

        $block = $element->getFieldValue($field->handle);

        return [$block, implode('.', $parts), $field];
    }

    /**
     * Returns the Content Block field referenced by a table attribute key.
     *
     * Content Block table attributes are deduplicated across the layouts of an element source (see
     * [[\CraftCms\Cms\Element\ElementSources::getTableAttributesForFieldLayouts()]]), so the layout
     * element UID in the key may belong to a different entry type's layout than this element's. This
     * resolves it to the matching instance — by field UID and effective handle — in this element's own
     * layout.
     *
     * (Separate from [[getFieldFromAlternativeLayouts()]], which matches on the raw handle override and
     * so can't resolve Content Blocks that keep their default handle.)
     */
    private function contentBlockFieldFromLayoutElementUid(ElementInterface $element, string $layoutElementUid): ?ContentBlockField
    {
        // Find the Content Block field + effective handle that the UID refers to,
        // in any of this element type's layouts
        $fieldUid = null;
        $handle = null;
        foreach ($this->fields->getLayoutsByType($element::class) as $fieldLayout) {
            $layoutElement = $fieldLayout->getElementByUid($layoutElementUid);
            if (! $layoutElement instanceof CustomField) {
                continue;
            }
            try {
                $field = $layoutElement->getField();
            } catch (FieldNotFoundException) {
                continue;
            }
            if ($field instanceof ContentBlockField) {
                $fieldUid = $field->uid;
                $handle = $field->handle;
            }
            break;
        }

        if ($fieldUid === null) {
            return null;
        }

        // Return the matching Content Block instance in this element's own layout
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (
                $field instanceof ContentBlockField &&
                $field->uid === $fieldUid &&
                $field->handle === $handle
            ) {
                return $field;
            }
        }

        return null;
    }

    private function renderGeneratedFieldAttribute(ElementInterface $element, string $attribute): string
    {
        $uid = Str::after($attribute, 'generatedField:');

        return (string) ($element->getGeneratedFieldValues()[$uid] ?? '');
    }

    public function getFieldFromAlternativeLayouts(ElementInterface $element, string $layoutElementUid): ?FieldInterface
    {
        $currentLayout = $element->getFieldLayout();

        $handle = $this->fields->getLayoutsByType($element::class)
            ->filter(fn ($fieldLayout): bool => $fieldLayout->uid !== $currentLayout?->uid)
            ->flatMap(fn ($fieldLayout) => $fieldLayout->getCustomFields())
            ->first(fn ($field): bool => $field->layoutElement->uid === $layoutElementUid)
            ?->layoutElement->handle;

        if (! $handle) {
            return null;
        }

        return Collection::make($currentLayout?->getCustomFields() ?? [])
            ->first(fn ($field): bool => $field->layoutElement->handle === $handle);
    }
}
