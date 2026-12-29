<?php

declare(strict_types=1);

namespace CraftCms\Yii2Adapter\Tests\Legacy\helpers;

use craft\helpers\ElementHelper;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementHelper as LaravelElementHelper;
use CraftCms\Cms\Site\Data\Site;
use CraftCms\Yii2Adapter\Tests\TestCase;
use Mockery;

class LegacyTranslationElement extends Element
{
    public string $foo = 'bar';

    public Site $site;

    #[\Override]
    public static function displayName(): string
    {
        return 'Legacy Translation Element';
    }

    #[\Override]
    public function getSite(): Site
    {
        return $this->site;
    }
}

class ElementHelperCompatibilityTest extends TestCase
{
    public function testSlugHelpersDelegateToLaravelImplementation(): void
    {
        $this->assertSame(LaravelElementHelper::normalizeSlug('Audi S8 4E (2006-2010)'), ElementHelper::normalizeSlug('Audi S8 4E (2006-2010)'));
        $this->assertSame(LaravelElementHelper::normalizeSlug('Istanbul', 'tr'), ElementHelper::normalizeSlug('Istanbul', 'tr'));
        $this->assertSame(LaravelElementHelper::generateSlug('A-B-C'), ElementHelper::generateSlug('A-B-C'));
        $this->assertTrue(ElementHelper::isTempSlug(ElementHelper::tempSlug()));
    }

    public function testUriFormatSlugDetectionDelegates(): void
    {
        $this->assertTrue(ElementHelper::doesUriFormatHaveSlugTag('{slug}'));
        $this->assertFalse(ElementHelper::doesUriFormatHaveSlugTag('{SLUG}'));
    }

    public function testCleanseQueryCriteriaRemovesUnsafeKeys(): void
    {
        $criteria = ElementHelper::cleanseQueryCriteria([
            'siteId' => 1,
            'where' => ['foo' => 'bar'],
            'orderBy' => 'title',
            'params' => ['x' => 'y'],
        ]);

        $this->assertSame(['siteId' => 1], $criteria);
    }

    public function testSwapInProvisionalDraftsMutatesReferencedArrayForLegacyCallers(): void
    {
        $canonical = (object) ['id' => 1];
        $draft = (object) ['id' => 2];

        $drafts = Mockery::mock(Drafts::class);
        $drafts->shouldReceive('withProvisionalDrafts')
            ->once()
            ->with([$canonical])
            ->andReturn([$draft]);

        app()->instance(Drafts::class, $drafts);

        $elements = [$canonical];

        ElementHelper::swapInProvisionalDrafts($elements);

        $this->assertSame($draft, $elements[0]);
    }

    public function testTranslationHelpersPreserveLegacyFallbackBehaviorForUnknownMethods(): void
    {
        $site = new Site();
        $site->id = 2;
        $site->groupId = 1;
        $site->handle = 'test-site';
        $site->language = 'en-US';

        $element = new LegacyTranslationElement();
        $element->siteId = 2;
        $element->site = $site;

        $this->assertNull(ElementHelper::translationDescription('invalid'));
        $this->assertSame('2', ElementHelper::translationKey($element, 'invalid'));
        $this->assertSame('bar', ElementHelper::translationKey($element, 'invalid', '{foo}'));
    }
}
