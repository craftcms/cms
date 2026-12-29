<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Factories;

use CraftCms\Cms\User\Models\UserGroup;
use CraftCms\Cms\User\UserGroups;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Date;
use Override;

class UserGroupFactory extends Factory
{
    #[Override]
    protected $model = UserGroup::class;

    #[Override]
    public function definition(): array
    {
        return [
            'uid' => fake()->uuid(),
            'name' => fake()->words(asText: true),
            'handle' => fake()->slug(),
            'description' => fake()->paragraph(),
            'dateCreated' => $date = fake()->dateTime(Date::now()),
            'dateUpdated' => $date,
        ];
    }

    #[Override]
    public function configure(): self
    {
        return $this->afterCreating(function (UserGroup $group): void {
            app(UserGroups::class)->refreshGroups();
        });
    }
}
