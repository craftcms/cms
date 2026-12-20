<?php

namespace crafttests\unit\fields\linktypes;

use Codeception\Attribute\DataProvider;
use craft\fields\linktypes\Email;
use craft\test\TestCase;

class EmailTest extends TestCase
{
    #[DataProvider('validateValueDataProvider')]
    public function testValidateValue(string $value, bool $expected): void
    {
        self::assertSame($expected, (new Email())->validateValue($value));
    }

    public static function validateValueDataProvider(): array
    {
        return [
            ['mailto:someone@example.com', true],
            ['mailto:someone@example.com?subject=Hello', true],
            ['mailto:someone', false],
            ['someone@example.com', false],
        ];
    }
}
