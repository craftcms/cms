<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Tests\Legacy;

use craft\base\Field;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Yii2Adapter\Tests\TestCase;

class FieldTranslationMethodCompatibilityTest extends TestCase
{
    public function testLegacyFieldAcceptsStringTranslationMethodAssignment(): void
    {
        $field = new class() extends Field {
        };

        $field->translationMethod = 'site';

        $this->assertSame('site', $field->translationMethod);
        $this->assertSame('site', $field->translationMethodValue);
        $this->assertSame(TranslationMethod::Site->description(), $field->getTranslationDescription(null));
    }

    public function testLegacyFieldFallsBackForInvalidTranslationMethodAssignment(): void
    {
        $field = new class() extends Field {
        };

        $field->translationMethod = 'invalid';

        $this->assertSame(TranslationMethod::None->value, $field->translationMethod);
        $this->assertSame(TranslationMethod::None->value, $field->translationMethodValue);
        $this->assertNull($field->getTranslationDescription(null));
    }
}
