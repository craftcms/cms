<?php

declare(strict_types=1);

use CraftCms\Cms\User\Validation\Rules\UsernameRule;
use Illuminate\Support\Facades\Validator;

it('names the field when a username contains spaces', function (): void {
    $validator = Validator::make(['username' => 'jane doe'], ['username' => [new UsernameRule]], [], ['username' => 'Username']);

    expect($validator->errors()->first('username'))->toBe('Username cannot contain spaces.');
});
