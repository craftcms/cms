<?php

declare(strict_types=1);

namespace CraftCms\Cms\Section\Validation\Rules;

use Closure;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Validation\Rules\ElementUriRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Shared\Exceptions\OperationAbortedException;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tpetry\QueryExpressions\Function\String\Lower;
use Twig\Error\Error as TwigError;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class SingleSectionUriRule implements DataAwareRule, ValidationRule
{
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
        if ($section->id && str_contains((string) $value, '{')) {
            $entry = Entry::find()
                ->sectionId($section->id)
                ->siteId(array_keys($section->getSiteSettings()))
                ->unique()
                ->preferSites([$site->id, Sites::getPrimarySite()->id])
                ->status(null)
                ->first();
            if ($entry && $entry->siteId !== $site->id) {
                $entry = clone $entry;
                $entry->siteId = $site->id;
            }
        }
        if (! $entry) {
            $entry = new class($section) extends Entry
            {
                public function __construct(private readonly Section $pendingSection)
                {
                    parent::__construct();
                }

                public function getSection(): Section
                {
                    return $this->pendingSection;
                }

                public function getAvailableEntryTypes(bool $triggerEvent = true): array
                {
                    return $this->pendingSection->getEntryTypes();
                }
            };
            $entry->siteId = $this->data['siteId'];
            $entry->sectionId = $section->id;
            $entry->title = $section->name;
            $entry->postDate = now();
            $entry->slug = ElementHelper::generateSlug((string) $entry->title, language: $entry->getSite()->language);
        }

        try {
            $uri = ElementHelper::resolveUriFormat((string) $value, $entry);
        } catch (TwigError|OperationAbortedException) {
            $fail(t('{attribute} is not a valid URI', ['attribute' => ':attribute']));

            return;
        }

        (new ElementUriRule)->validate('uri', $uri, $fail);

        // Make sure no other elements are using this URI already
        $query = DB::table(Table::ELEMENTS_SITES, 'elements_sites')
            ->join(Table::ELEMENTS.' as elements', 'elements.id', '=', 'elements_sites.elementId')
            ->where('elements_sites.siteId', $this->data['siteId'])
            ->whereNull(['elements.draftId', 'elements.revisionId', 'elements.dateDeleted'])
            ->when(
                DB::isMysql(),
                fn (Builder $query) => $query->where('elements_sites.uri', $uri),
                fn (Builder $query) => $query->where(new Lower('elements_sites.uri'), mb_strtolower($uri)),
            )
            ->when(
                $section->id,
                fn (Builder $query) => $query->join(Table::ENTRIES.' as entries', 'entries.id', '=', 'elements.id')
                    ->whereNot('entries.sectionId', $section->id),
            );

        if (! $query->exists()) {
            return;
        }

        if ($uri === '__home__') {
            $message = '{site} already has a homepage.';
        } else {
            $message = '{site} already has an element with the URI “{value}”.';
        }

        $fail(t($message, [
            'site' => t($site->getName(), category: 'site'),
            'value' => $uri,
        ]));
    }

    /** @param array<string, mixed> $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }
}
