<?php

declare(strict_types=1);

use craft\validators\TimeValidator;
use yii\base\DynamicModel;

test('TimeValidator compares only the time of day', function (string $value, string $min, string $max, bool $valid): void {
    $model = new DynamicModel(['time' => new DateTime($value)]);
    new TimeValidator(['min' => $min, 'max' => $max])->validateAttribute($model, 'time');

    expect($model->hasErrors())->toBe(!$valid);
})->with([
    'past date, inside the range' => ['2000-01-01 10:00', '09:00', '17:00', true],
    'future date, inside the range' => ['2099-01-01 10:00', '09:00', '17:00', true],
    'past date, too late' => ['2000-01-01 18:00', '09:00', '17:00', false],
    'overnight range, inside' => ['2000-01-01 23:00', '22:00', '02:00', true],
    'overnight range, outside' => ['2099-01-01 12:00', '22:00', '02:00', false],
]);
