<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Support\Facades\Sites;

class TestStatusElement extends Element
{
    public bool $customIsDraft = false;

    #[Override]
    public bool $isProvisionalDraft = false;

    #[Override]
    public bool $archived = false;

    #[Override]
    public bool $enabled = true;

    #[Override]
    public static function displayName(): string
    {
        return 'Test Element';
    }

    #[Override]
    public function getIsDraft(): bool
    {
        return $this->customIsDraft;
    }
}

beforeEach(function (): void {
    $this->primarySiteId = Sites::getPrimarySite()->id;
});

describe('getEnabledForSite', function (): void {
    test('returns true by default', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;

        expect($element->getEnabledForSite())->toBeTrue();
    });

    test('returns value for current site when set as boolean', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->setEnabledForSite(false);

        expect($element->getEnabledForSite())->toBeFalse();
    });

    test('returns value for specific site from array', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->setEnabledForSite([
            $this->primarySiteId => false,
            999 => true,
        ]);

        expect($element->getEnabledForSite($this->primarySiteId))->toBeFalse();
        expect($element->getEnabledForSite(999))->toBeTrue();
    });

    test('returns null for unknown site when using array', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->setEnabledForSite([
            $this->primarySiteId => true,
        ]);

        expect($element->getEnabledForSite(12345))->toBeNull();
    });

    test('returns null for different site when set as boolean', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->setEnabledForSite(true);

        expect($element->getEnabledForSite(12345))->toBeNull();
    });

    test('defaults to current siteId when no siteId parameter passed', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->setEnabledForSite([
            $this->primarySiteId => false,
        ]);

        expect($element->getEnabledForSite())->toBeFalse();
    });
});

describe('setEnabledForSite', function (): void {
    test('accepts boolean value', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;

        $element->setEnabledForSite(false);
        expect($element->getEnabledForSite())->toBeFalse();

        $element->setEnabledForSite(true);
        expect($element->getEnabledForSite())->toBeTrue();
    });

    test('accepts array of site IDs', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;

        $element->setEnabledForSite([
            $this->primarySiteId => true,
            999 => false,
        ]);

        expect($element->getEnabledForSite($this->primarySiteId))->toBeTrue();
        expect($element->getEnabledForSite(999))->toBeFalse();
    });
});

describe('getStatus', function (): void {
    test('returns STATUS_ENABLED when enabled and enabled for site', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->enabled = true;
        $element->setEnabledForSite(true);

        expect($element->getStatus())->toBe(Element::STATUS_ENABLED);
    });

    test('returns STATUS_DISABLED when not enabled', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->enabled = false;

        expect($element->getStatus())->toBe(Element::STATUS_DISABLED);
    });

    test('returns STATUS_DISABLED when not enabled for site', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->enabled = true;
        $element->setEnabledForSite(false);

        expect($element->getStatus())->toBe(Element::STATUS_DISABLED);
    });

    test('returns STATUS_ARCHIVED when archived', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->archived = true;

        expect($element->getStatus())->toBe(Element::STATUS_ARCHIVED);
    });

    test('returns STATUS_DRAFT for non-provisional drafts', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->customIsDraft = true;
        $element->isProvisionalDraft = false;

        expect($element->getStatus())->toBe(Element::STATUS_DRAFT);
    });

    test('does not return STATUS_DRAFT for provisional drafts', function (): void {
        $element = new TestStatusElement;
        $element->siteId = $this->primarySiteId;
        $element->customIsDraft = true;
        $element->isProvisionalDraft = true;
        $element->enabled = true;

        expect($element->getStatus())->toBe(Element::STATUS_ENABLED);
    });
});
