<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Factories;

use CraftCms\Cms\Database\Factories\Concerns\CreatesElement;
use CraftCms\Cms\Database\Factories\Concerns\HasFieldFactory;
use CraftCms\Cms\Element\Element as BaseElement;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Search;
use CraftCms\Cms\Support\Facades\Sections;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Date;
use Override;

class EntryFactory extends Factory
{
    use CreatesElement;
    use HasFieldFactory;

    #[Override]
    protected $model = Entry::class;

    #[Override]
    public function definition(): array
    {
        return [
            'id' => Element::factory()->set('type', EntryElement::class),
            'sectionId' => Section::factory(),
            'typeId' => EntryType::factory(),
            'status' => EntryElement::STATUS_LIVE,
            'postDate' => $created = $this->faker->dateTime(Date::now()),
            'dateCreated' => $created,
            'dateUpdated' => $created,
        ];
    }

    #[Override]
    public function configure(): self
    {
        return $this->afterCreating(function (Entry $entry): void {
            $entry->element?->update([
                'dateCreated' => $entry->postDate,
                'dateUpdated' => $entry->postDate,
            ]);

            if (! $entry->section->entryTypes()->where('id', $entry->entryType->id)->exists()) {
                $entry->section->entryTypes()->attach($entry->entryType, ['sortOrder' => 1]);
                Sections::refreshSections();
            }
        });
    }

    public function pending(bool $pending = true): self
    {
        return $this->state(fn (array $attributes): array => [
            'postDate' => $pending
                ? fake()->dateTimeBetween(Date::now()->addDay(), Date::now()->addYear())
                : fake()->dateTime(Date::now()),
        ]);
    }

    public function expired(bool $expired = true): self
    {
        return $this->state(fn (array $attributes): array => [
            'expiryDate' => $expired
                ? fake()->dateTime(Date::now())
                : fake()->dateTimeBetween(Date::now()->addDay(), Date::now()->addYear()),
        ]);
    }

    public function forSection(Section $section): static
    {
        return $this->state(fn (): array => ['sectionId' => $section->id]);
    }

    public function forEntryType(EntryType $type): static
    {
        return $this->state(fn (): array => ['typeId' => $type->id]);
    }

    public function enabledForSites(int|Site ...$sites): static
    {
        return $this->afterCreating(function (Entry $entry) use ($sites): void {
            $element = EntryElement::find()->id($entry->id)->one();
            $enabledForSite = [$element->siteId => true];

            foreach ($sites as $site) {
                $enabledForSite[$site instanceof Site ? $site->id : $site] = true;
            }

            $element->setEnabledForSite($enabledForSite);
            Elements::saveElement($element);
        });
    }

    public function withFieldLayout(FieldLayout|FieldLayoutFactory $fieldLayout): static
    {
        if ($fieldLayout instanceof FieldLayoutFactory) {
            $fieldLayout = $fieldLayout->create();
        }

        return $this->afterCreating(function (Entry $entry) use ($fieldLayout): void {
            $this->attachFieldLayoutToModel($entry, $fieldLayout);
            EntryTypes::refreshEntryTypes();
            Fields::refreshFields();
        });
    }

    public function indexed(): static
    {
        return $this->afterCreating(function (Entry $entry): void {
            Search::indexElementAttributes($this->queryElement($entry->id));
        });
    }

    public function createElement(array $attributes = []): EntryElement
    {
        $factory = $this;

        if (Arr::has($attributes, 'title')) {
            $factory = $factory->title(Arr::pull($attributes, 'title'));
        }

        if (Arr::has($attributes, 'slug')) {
            $factory = $factory->slug(Arr::pull($attributes, 'slug'));
        }

        $model = $factory->create($attributes);

        return EntryElement::find()->id($model->id)->one();
    }

    #[Override]
    protected function getElementClass(): string
    {
        return EntryElement::class;
    }

    #[Override]
    protected function attachFieldLayoutToModel(mixed $model, FieldLayout $fieldLayout): void
    {
        $model->element->update([
            'fieldLayoutId' => $fieldLayout->id,
        ]);

        $model->entryType->update([
            'fieldLayoutId' => $fieldLayout->id,
        ]);
    }

    #[Override]
    protected function queryElement(int $id): BaseElement
    {
        return EntryElement::find()->id($id)->one();
    }
}
