<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Date;

it('marks its dates with the formatting locale’s language', function () {
    Cms::config()->timezone('UTC');
    $user = UserModel::factory()->createElement();
    $user = User::find()->id($user->id)->status(null)->one();
    $user->dateCreated = Date::parse('2026-11-09 14:05:00', 'UTC');
    $user->lastLoginDate = Date::parse('2026-11-10 09:30:00', 'UTC');

    $metadata = I18N::withLocale('en-US', 'el-GR', fn () => array_map(fn (mixed $item): mixed => value($item), $user->getMetadata()));

    expect($metadata['Created at'])->toBe("<span lang=\"el-GR\">9/11/2026, 2:05\u{202F}μ.μ.</span> UTC")
        ->and($metadata['Last login'])->toBe("<span lang=\"el-GR\">10/11/2026, 9:30\u{202F}π.μ.</span> UTC");
});
