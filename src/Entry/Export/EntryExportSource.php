<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Export;

use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Element\Queries\EntryQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Export\Data\ExportColumnSetting;
use CraftCms\Cms\Export\ExportColumn;
use CraftCms\Cms\Export\Sources\ElementExportSource;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Nodes\Field;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\t;

/**
 * Exports entries, optionally from one section and entry type.
 *
 * @since 6.0.0
 */
class EntryExportSource extends ElementExportSource
{
    /**
     * @var string|null The UID of the section to export entries from.
     */
    public protected(set) ?string $section = null;

    /**
     * @var string|null The UID of the entry type to export entries of.
     */
    public protected(set) ?string $entryType = null;

    #[Override]
    public static function targetClass(): string
    {
        return Entry::class;
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Entries');
    }

    #[Override]
    public static function layoutOwnerName(): string
    {
        return t('entry type');
    }

    #[Override]
    public static function pluralLayoutOwnerName(): string
    {
        return t('entry types');
    }

    #[Override]
    protected static function settingNames(): array
    {
        return [...parent::settingNames(), 'section', 'entryType'];
    }

    #[Override]
    public static function getSettingsRules(): array
    {
        return [
            ...parent::getSettingsRules(),
            'section' => ['nullable', 'string'],
            'entryType' => ['nullable', 'string'],
        ];
    }

    /**
     * Sets the section by handle, ID or UID.
     */
    public function section(string|int|null $section): self
    {
        $this->section = $section === null || $section === ''
            ? null
            : (self::findModel($section, Sections::getSectionById(...), Sections::getSectionByUid(...), Sections::getSectionByHandle(...)) ?? throw new InvalidArgumentException("No section found for “{$section}”."))->uid;

        return $this;
    }

    /**
     * Sets the entry type by handle, ID or UID.
     */
    public function entryType(string|int|null $entryType): self
    {
        $this->entryType = $entryType === null || $entryType === ''
            ? null
            : (self::findModel($entryType, fn (int $id) => EntryTypes::getEntryTypeById($id), EntryTypes::getEntryTypeByUid(...), EntryTypes::getEntryTypeByHandle(...)) ?? throw new InvalidArgumentException("No entry type found for “{$entryType}”."))->uid;

        return $this;
    }

    #[Override]
    protected function scopeSettingsUi(): array
    {
        $section = $this->section !== null ? Sections::getSectionByUid($this->section) : null;
        $entryTypes = $section !== null ? $section->getEntryTypes() : EntryTypes::getAllEntryTypes();

        return [
            Field::make(t('Section'), Choice::make('section')
                ->options(Sections::getAllSections()
                    ->map(fn ($section): array => ['label' => t($section->name, category: 'site'), 'value' => $section->uid])
                    ->values()
                    ->all())
                ->placeholder(t('All sections'))
                ->reactive()),
            Field::make(t('Entry Type'), Choice::make('entryType')
                ->options(collect($entryTypes)
                    ->map(fn ($entryType): array => ['label' => t($entryType->name, category: 'site'), 'value' => $entryType->uid])
                    ->values()
                    ->all())
                ->placeholder(t('All entry types'))
                ->reactive()),
        ];
    }

    #[Override]
    public function scope(): array
    {
        return [
            'section' => $this->section !== null ? Sections::getSectionByUid($this->section)?->handle : null,
            'entryType' => $this->entryType !== null ? EntryTypes::getEntryTypeByUid($this->entryType)?->handle : null,
        ];
    }

    #[Override]
    protected function scopeQuery(ElementQueryInterface $query): ElementQueryInterface
    {
        /** @var EntryQuery<Entry> $query */
        if ($this->section !== null) {
            $query->section(Sections::getSectionByUid($this->section)?->handle);
        }

        if ($this->entryType !== null) {
            $query->type(EntryTypes::getEntryTypeByUid($this->entryType)?->handle);
        }

        return $query;
    }

    #[Override]
    protected function fieldLayouts(): array
    {
        if ($this->fieldLayouts !== null) {
            return $this->fieldLayouts;
        }

        if ($this->entryType !== null) {
            $entryTypes = [EntryTypes::getEntryTypeByUid($this->entryType)];
        } elseif ($this->section !== null) {
            $entryTypes = Sections::getSectionByUid($this->section)?->getEntryTypes() ?? [];
        } else {
            return parent::fieldLayouts();
        }

        return array_values(array_filter(array_map(fn ($entryType) => $entryType?->getFieldLayout(), [...$entryTypes])));
    }

    #[Override]
    protected function typeColumns(): array
    {
        return [
            ExportColumn::make('section', t('Section'), fn (Entry $entry): ?string => $entry->getSection()?->handle),
            ExportColumn::make('type', t('Entry Type'), fn (Entry $entry): string => $entry->getType()->handle),
            ExportColumn::make('postDate', t('Post Date'))->importAs('postDate'),
            ExportColumn::make('expiryDate', t('Expiry Date'))->importAs('expiryDate'),
            ExportColumn::make(
                'authors',
                t('Authors'),
                fn (Entry $entry, array $settings): array => ExportColumn::isCraftFormat($settings)
                    ? self::references($entry->getAuthors(), 'username')
                    : self::relatedValues($entry->getAuthors(), $settings['exportAs']),
            )
                ->importAs('authorIds', ['matchBy' => 'username'])
                ->settings([new ExportColumnSetting(
                    name: 'exportAs',
                    label: t('Export authors as'),
                    options: [
                        ['value' => 'id', 'label' => t('ID')],
                        ['value' => 'uid', 'label' => t('UID')],
                        ['value' => 'username', 'label' => t('Username')],
                        ['value' => 'email', 'label' => t('Email')],
                    ],
                    default: 'username',
                )])
                ->with([['path' => 'authors', 'criteria' => ['status' => null]]]),
            ExportColumn::make(
                'parent',
                t('Parent'),
                fn (Entry $entry, array $settings): mixed => ExportColumn::isCraftFormat($settings)
                    ? self::references(array_filter([$entry->getParent()]), 'slug')[0] ?? null
                    : self::relatedValues(array_filter([$entry->getParent()]), $settings['exportAs'])[0] ?? null,
            )
                ->importAs($this->section === null || Sections::getSectionByUid($this->section)?->type === SectionType::Structure ? 'parentId' : null)
                ->settings([new ExportColumnSetting(
                    name: 'exportAs',
                    label: t('Export parent as'),
                    options: [
                        ['value' => 'id', 'label' => t('ID')],
                        ['value' => 'uid', 'label' => t('UID')],
                        ['value' => 'title', 'label' => t('Title')],
                        ['value' => 'slug', 'label' => t('Slug')],
                    ],
                    default: 'title',
                )])
                ->with([['path' => 'parent', 'criteria' => ['status' => null]]]),
        ];
    }
}
