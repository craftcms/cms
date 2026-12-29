<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Tests\Legacy\helpers;

use craft\helpers\ElementHelper;
use CraftCms\Yii2Adapter\Tests\TestCase;

class ElementHelperRootSourceKeyTest extends TestCase
{
    public function testRootSourceKeyReturnsRootSegment(): void
    {
        $this->assertSame('foo', ElementHelper::rootSourceKey('foo'));
        $this->assertSame('foo', ElementHelper::rootSourceKey('foo/bar'));
        $this->assertSame('foo', ElementHelper::rootSourceKey('foo/bar/baz'));
    }
}
