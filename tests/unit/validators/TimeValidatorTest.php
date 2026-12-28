<?php

declare(strict_types=1);

namespace crafttests\unit\validators;

use Codeception\Attribute\DataProvider;
use craft\test\mockclasses\models\ExampleModel;
use craft\test\TestCase;
use craft\validators\TimeValidator;
use DateTime;

class TimeValidatorTest extends TestCase
{
    #[DataProvider('timeRanges')]
    public function testRangeIgnoresDate(string $min, string $max, bool $valid): void
    {
        $model = new ExampleModel();
        $model->exampleParam = new DateTime('2024-01-01 12:00 +14:00');
        $validator = new TimeValidator(['min' => $min, 'max' => $max]);
        $validator->validateAttribute($model, 'exampleParam');

        self::assertSame($valid, !$model->hasErrors('exampleParam'));
    }

    public static function timeRanges(): array
    {
        return [
            'inside daytime range' => ['09:00', '17:00', true],
            'outside overnight range' => ['22:00', '02:00', false],
        ];
    }
}
