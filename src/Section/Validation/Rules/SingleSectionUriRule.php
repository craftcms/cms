<?php

declare(strict_types=1);

namespace CraftCms\Cms\Section\Validation\Rules;

use Closure;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Validation\ElementRules;
use CraftCms\Cms\Element\Validation\Rules\ElementUriRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Twig\Error\Error as TwigError;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class SingleSectionUriRule implements DataAwareRule, ValidationRule
{
    /** @internal Validate the Single’s title and slug even when the site has no URI. */
    public bool $implicit = true;

    /**
     * All of the data under validation.
     *
     * @var array<string, mixed>
     */
    private array $data = [];

    public function __construct(
        private readonly ?Section $section = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $section = $this->section ?? Sections::getSectionById($this->data['sectionId']);
        $site = Sites::getSiteById($this->data['siteId'] ?? 0);
        if (! $site || ! $section->getEntryTypes()) {
            return;
        }

        $entry = null;
        if ($section->id) {
            $query = Entry::find()
                ->sectionId($section->id)
                ->siteId(array_keys($section->getSiteSettings()))
                ->withStructure(false)
                ->unique()
                ->preferSites([Sites::getPrimarySite()->id])
                ->status(null);
            $entry = $query->clone()->typeId(array_column($section->getEntryTypes(), 'id'))->first()
                ?? $query->clone()->trashed(null)->first()
                ?? $query->trashed(null)->where('entries.deletedWithEntryType', true)->first();
        }
        $settings = $section->getSiteSettings();
        if ($entry) {
            $entry = clone $entry;
            $sourceId = $entry->siteId;
        } else {
            $entry = new Entry;
            $entry->title = $section->name;
            $entry->postDate = now();
            $source = Sites::getAllSites()->first(fn ($candidate): bool => isset($settings[$candidate->id])) ?? $site;
            $sourceId = $source->id;
            $entry->slug = ElementHelper::generateSlug((string) $entry->title, language: $source->language);
        }
        if ($sourceId !== $site->id) {
            try {
                $this->prepareEntry($entry, $section, $sourceId, $settings[$sourceId]->hasUrls ? $settings[$sourceId]->uriFormat : null);
            } catch (OperationAbortedException|TwigError) {
                // The source site's validator reports its own URI errors.
                return;
            }
            $entry->uri = null;
        }

        try {
            if ($entry->id && $sourceId !== $site->id) {
                $localized = Entry::find()->id($entry->id)->siteId($site->id)->status(null)->trashed(null)->first();
                if ($localized) {
                    $localized = clone $localized;
                    $localized->prepareForSectionValidation($section, (string) $value);
                    if ($localized->getTitleTranslationKey() === $entry->getTitleTranslationKey()) {
                        $localized->title = $entry->title;
                    }
                    if ($localized->getSlugTranslationKey() === $entry->getSlugTranslationKey()) {
                        $localized->slug = $entry->slug;
                    }
                    $entry = $localized;
                }
            }
            $this->prepareEntry(
                $entry,
                $section,
                $site->id,
                ($this->data['hasUrls'] ?? true) ? (string) $value : null,
                propagating: $sourceId !== $site->id,
            );
            if ($entry->errors()->isNotEmpty()) {
                $fail($entry->errors()->first());

                return;
            }
            $uri = (string) $entry->uri;
            if ($entry->tempId) {
                // Reserve ten digits for the integer ID that replaces the temporary token.
                $uri = str_replace($entry->tempId, '2147483647', $uri);
            }
            if (mb_strlen($uri) > 255) {
                $fail(t('{attribute} is not a valid URI', ['attribute' => ':attribute']));

                return;
            }
            (new ElementUriRule)->validate('uri', $uri, $fail);
        } catch (OperationAbortedException) {
            $message = match (true) {
                $value === '__home__' => '{site} already has a homepage.',
                ElementHelper::doesUriFormatHaveSlugTag((string) $value) => 'Could not generate a unique URI based on the URI format.',
                default => '{site} already has an element with the URI “{value}”.',
            };
            $fail(t($message, [
                'site' => t($site->getName(), category: 'site'),
                'value' => $value,
            ]));
        } catch (TwigError) {
            $fail(t('{attribute} is not a valid URI', ['attribute' => ':attribute']));
        }
    }

    /**
     * @throws OperationAbortedException
     * @throws TwigError
     */
    private function prepareEntry(Entry $entry, Section $section, int $siteId, ?string $format, bool $propagating = false): void
    {
        $entry->siteId = $siteId;
        $entry->prepareForSectionValidation($section, (string) $format);
        if ($format === null) {
            $entry->uri = null;
        } elseif ($propagating) {
            Elements::setElementUri($entry);
        }
        $entry->updateTitle();
        $entry->ruleset->useScenario(ElementRules::SCENARIO_ESSENTIALS);
        $entry->validate(['title', 'slug']);
        if ($format !== null && ! $propagating) {
            $slug = $entry->slug;
            Elements::setElementUri($entry);
            if ($entry->slug !== $slug) {
                $title = $entry->title;
                $entry->updateTitle();
                $entry->validate(['title', 'slug']);
                if ($entry->title !== $title) {
                    Elements::setElementUri($entry);
                }
            }
        }
    }

    /** @param array<string, mixed> $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }
}
