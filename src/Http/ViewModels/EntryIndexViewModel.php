<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\ViewModels;

use Closure;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\ViewModels\Attributes\UnaffectedByFilters;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Support\Facades\ElementSources;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Url;
use Override;

/**
 * The Inertia payload for the entry index screen (`content/Index`).
 *
 * @since 6.0.0
 */
class EntryIndexViewModel extends ContentIndexViewModel
{
    public function __construct(
        ElementIndexRequest $request,
        ?string $page = null,
        private readonly ?string $sectionHandle = null,
    ) {
        parent::__construct(Entry::class, $request, $page);
    }

    #[UnaffectedByFilters]
    public function sectionHandle(): string
    {
        return $this->sectionHandle ?? '';
    }

    /**
     * The entry index is a page of its own — `content/entries`, or
     * `content/{page}` for a custom index page.
     */
    #[Override]
    protected function indexUrl(): ?string
    {
        return Url::cpUrl($this->pageUri());
    }

    /**
     * Sections have index URLs of their own, which is what the rest of the CP
     * links them by — see {@see Section::getCpIndexUri()}, whose shape this
     * matches.
     *
     * @param  array<string, mixed>  $source
     */
    #[Override]
    protected function sourceUrl(array $source): ?string
    {
        $handle = str_starts_with((string) $source['key'], 'section:') ? ($source['data']['handle'] ?? null) : null;

        // Anything that isn't a section source has no URL of its own, so fall
        // back to the `?source=` query. That includes a custom source limited
        // to one section, which carries the section's handle too.
        return $handle === null
            ? parent::sourceUrl($source)
            : Url::cpUrl(sprintf('%s/%s', $this->pageUri(), $handle));
    }

    /**
     * Maps the section-handle route segment (e.g. `content/entries/blog`) to
     * its source key (`section:{uid}`).
     */
    #[Override]
    protected function defaultSourceKey(): ?string
    {
        if ($this->sectionHandle === null || $this->sectionHandle === '') {
            return null;
        }

        $section = Sections::getSectionByHandle($this->sectionHandle);

        return $section ? "section:$section->uid" : null;
    }

    /**
     * All entries lists only the sections the user can edit, so it leaves out
     * the sort options and columns of fields that only other sections' entry
     * types have. Everything else, including what listeners add, stays, under
     * the same IDs the element listing and saved defaults use.
     *
     * @param  array<string, mixed>|null  $source
     * @return (Closure(string): bool)|null
     */
    #[Override]
    protected function sourceOffersAttribute(string $sourceKey, ?array $source): ?Closure
    {
        if ($sourceKey !== '*') {
            return null;
        }

        $sectionIds = array_map(intval(...), (array) ($source['criteria']['sectionId'] ?? []));
        $listedLayoutIds = [];
        $unlistedLayoutIds = [];

        foreach (Sections::getAllSections() as $section) {
            $listed = in_array($section->id, $sectionIds, true);

            foreach ($section->getEntryTypes() as $entryType) {
                $layoutId = $entryType->getFieldLayout()->id;

                if ($layoutId === null) {
                    continue;
                }

                if ($listed) {
                    $listedLayoutIds[$layoutId] = true;
                } else {
                    $unlistedLayoutIds[$layoutId] = true;
                }
            }
        }

        // The columns of the layouts the source offers, and which column each layout element belongs to, grouped
        // the way ElementSources::getTableAttributesForFieldLayouts() groups them
        $offeredColumnKeys = [];
        $offeredGeneratedFieldUids = [];
        $elementColumnKeys = [];

        foreach (ElementSources::getFieldLayoutsForSource(Entry::class, '*') as $fieldLayout) {
            // Layouts that listeners register belong to no section, so they're offered too
            $offered = $fieldLayout->id === null || isset($listedLayoutIds[$fieldLayout->id]) || ! isset($unlistedLayoutIds[$fieldLayout->id]);

            foreach ($fieldLayout->getCustomFieldElements() as $layoutElement) {
                try {
                    $field = $layoutElement->getField();
                } catch (FieldNotFoundException) {
                    continue;
                }

                $columnKey = match (true) {
                    $field instanceof ContentBlock => "contentBlock|$field->uid|".($layoutElement->handle ?? $field->handle),
                    $layoutElement->handle === null => "field|$field->uid",
                    default => "fieldInstance|$layoutElement->uid",
                };
                $elementColumnKeys[$layoutElement->uid] = $columnKey;

                if ($offered) {
                    $offeredColumnKeys[$columnKey] = true;
                }
            }

            if ($offered) {
                foreach ($fieldLayout->getGeneratedFields() as $field) {
                    $offeredGeneratedFieldUids[$field['uid']] = true;
                }
            }
        }

        return function (string $attribute) use ($offeredColumnKeys, $offeredGeneratedFieldUids, $elementColumnKeys): bool {
            [$type, $uid] = array_pad(explode(':', $attribute, 2), 2, '');
            $uid = explode('.', $uid, 2)[0];

            $columnKey = match ($type) {
                'field' => "field|$uid",
                'fieldInstance', 'contentBlock' => $elementColumnKeys[$uid] ?? null,
                default => null,
            };

            return match (true) {
                $columnKey !== null => isset($offeredColumnKeys[$columnKey]),
                in_array($type, ['fieldInstance', 'contentBlock'], true) => false,
                $type === 'generatedField' => isset($offeredGeneratedFieldUids[$uid]),
                default => true,
            };
        };
    }

    /**
     * Whether the user can move each entry to another section, for the Move to
     * action's `selectionAttribute`.
     *
     * @return array<string, bool>
     */
    #[Override]
    protected function extraCapabilities(ElementInterface $element): array
    {
        if (! $element instanceof Entry) {
            return [];
        }

        $maxLevels = $element->getSection()?->maxLevels;

        return [
            'movable' => $element->canMove(),
            'acceptsChildren' => ! $maxLevels || (int) $element->level < $maxLevels,
        ];
    }

    /**
     * The index page's URI. `$page` is already the slugged URL segment (the
     * route is `content/{page}`); the `entries` fallback mirrors
     * {@see Section::getCpIndexUri()} for the same reason — every entry index
     * lives under a page, named or not.
     */
    private function pageUri(): string
    {
        return sprintf('content/%s', $this->page ?: 'entries');
    }
}
