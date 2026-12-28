<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Factories;

use CraftCms\Cms\Element\Models\Draft;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\User\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Override;

class DraftFactory extends Factory
{
    #[Override]
    protected $model = Draft::class;

    #[Override]
    public function definition(): array
    {
        return [
            'canonicalId' => Element::factory(),
            'creatorId' => User::factory(),
            'provisional' => fake()->boolean(),
            'name' => fake()->words(asText: true),
            'trackChanges' => fake()->boolean(),
            'dateLastMerged' => now(),
            'saved' => fake()->boolean(),
        ];
    }

    #[Override]
    public function configure(): self
    {
        return $this->afterCreating(function (Draft $draft): void {
            $element = Element::create([
                'type' => Entry::class,
                'canonicalId' => $draft->canonicalId,
            ]);

            $draft->update(['id' => $element->id]);
        });
    }
}
