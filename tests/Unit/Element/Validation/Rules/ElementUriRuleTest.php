<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Validation\Rules\ElementUriRule;
use Illuminate\Support\Facades\Validator;

it('names the field by its label when a URI contains whitespace', function (): void {
    $validator = Validator::make(['uri' => 'foo bar'], ['uri' => [new ElementUriRule]], [], ['uri' => 'URI']);

    expect($validator->errors()->first('uri'))->toBe('URI is not a valid URI');
});
