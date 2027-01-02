<?php

declare(strict_types=1);

use CraftCms\Cms\Cache\CacheDependencyCollector;
use CraftCms\Cms\Cache\CacheInvalidator;
use CraftCms\Cms\Cache\Events\CacheTagsInvalidated;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\ExpirableElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementCaches;
use CraftCms\Cms\Element\Events\ElementCachesInvalidated;
use CraftCms\Cms\Element\Queries\ElementQuery;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Http\Listeners\PrepareCraftForNextOperation;
use CraftCms\Cms\Http\ResponseCacheability;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\ElementCaches as ElementCachesFacade;
use CraftCms\Cms\View\CacheCollectors\DependencyCollector;
use CraftCms\DependencyAwareCache\Events\TagsInvalidated;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

class TestElementCachesElement extends Element
{
    protected array $customCacheTags = [];

    #[Override]
    public static function displayName(): string
    {
        return 'Test Element';
    }

    #[Override]
    public static function find(): ElementQuery
    {
        return new ElementQuery(static::class);
    }

    public function setCustomCacheTags(array $tags): void
    {
        $this->customCacheTags = $tags;
    }

    #[Override]
    protected function cacheTags(): array
    {
        return $this->customCacheTags;
    }
}

class TestNestedElementCachesElement extends TestElementCachesElement implements NestedElementInterface
{
    public ?ElementInterface $owner = null;

    public function getOwner(): ?ElementInterface
    {
        return $this->owner;
    }

    public function getPrimaryOwnerId(): ?int
    {
        return null;
    }

    public function setPrimaryOwnerId(?int $id): void {}

    public function getPrimaryOwner(): ?ElementInterface
    {
        return null;
    }

    public function setPrimaryOwner(?ElementInterface $owner): void {}

    public function getOwnerId(): ?int
    {
        return $this->owner?->id;
    }

    public function setOwnerId(?int $id): void {}

    public function setOwner(?ElementInterface $owner): void
    {
        $this->owner = $owner;
    }

    public function getOwners(array $criteria = []): array
    {
        return $this->owner ? [$this->owner] : [];
    }

    public function getField(): ?ElementContainerFieldInterface
    {
        return null;
    }

    public function getSortOrder(): ?int
    {
        return null;
    }

    public function setSortOrder(?int $sortOrder): void {}

    public function setSaveOwnership(bool $saveOwnership): void {}
}

class TestExpirableElementCachesElement extends TestElementCachesElement implements ExpirableElementInterface
{
    public ?DateTime $expiryDate = null;

    public function getExpiryDate(): ?DateTime
    {
        return $this->expiryDate;
    }
}

class TestRootOwnerExceptionElementCachesElement extends TestElementCachesElement
{
    #[Override]
    public function getRootOwner(): static
    {
        throw new RuntimeException('Root owner unavailable');
    }
}

beforeEach(function (): void {
    $this->elementCaches = app(ElementCaches::class);
});

it('is a singleton and is available via the facade', function (): void {
    expect(app(ElementCaches::class))->toBe(app(ElementCaches::class));

    expect($this->elementCaches)->toBe(ElementCachesFacade::getFacadeRoot());
});

it('still fires the deprecated ElementCachesInvalidated for element invalidations, but not for custom tags', function (): void {
    Event::fake([ElementCachesInvalidated::class]);

    app(CacheInvalidator::class)->invalidateTags('nav');
    Event::assertNotDispatched(ElementCachesInvalidated::class);

    $element = elementCachesTestElement(123);
    $this->elementCaches->invalidateForElement($element);
    Event::assertDispatched(fn (ElementCachesInvalidated $event) => $event->element === $element && in_array('element::123', $event->tags, true));
});

it('keeps the deprecated collection methods working and logs their deprecation', function (): void {
    $this->freezeSecond();
    $this->elementCaches->startCollectingCacheInfo();
    $this->elementCaches->collectCacheTags(['foo']);
    $this->elementCaches->collectCacheInfoForElement(elementCachesTestElement(123));
    $this->elementCaches->setCacheExpiryDate(now()->addMinutes(5));
    $isCollecting = $this->elementCaches->isCollectingCacheInfo();
    [$dependency, $duration] = $this->elementCaches->stopCollectingCacheInfo();

    expect($isCollecting)->toBeTrue()
        ->and($dependency?->tags)->toContain('foo', 'element::123')
        ->and($duration)->toBe(300)
        ->and(collect(Deprecator::getRequestLogs())->pluck('key')->all())->toContain(
            'ElementCaches::startCollectingCacheInfo()',
            'ElementCaches::collectCacheTags()',
            'ElementCaches::stopCollectingCacheInfo()',
        )->not->toContain(DependencyCollector::class);
});

it('keeps the response’s collection out of the deprecated collection methods, as in beta.3', function (): void {
    app(ResponseCacheability::class)->start();
    app(CacheDependencyCollector::class)->addTags('page');

    try {
        expect($this->elementCaches->isCollectingCacheInfo())->toBeFalse()
            ->and(app(DependencyCollector::class)->isCollecting())->toBeFalse()
            ->and(fn () => $this->elementCaches->stopCollectingCacheInfo())
            ->toThrow(RuntimeException::class, 'Element cache invalidation tags are not currently being collected.');

        $this->elementCaches->startCollectingCacheInfo();
        $isCollecting = $this->elementCaches->isCollectingCacheInfo();
        [$dependency] = $this->elementCaches->stopCollectingCacheInfo();

        expect($isCollecting)->toBeTrue()
            ->and($dependency)->toBeNull()
            ->and(app(ResponseCacheability::class)->getTags())->toBe(['page']);
    } finally {
        app(ResponseCacheability::class)->stop();
    }
});

it('collects an element into a nested collection when the outer one already has it', function (): void {
    $element = elementCachesTestElement(123);

    startCacheCollection();
    app(CacheDependencyCollector::class)->addElement($element);
    startCacheCollection();
    app(CacheDependencyCollector::class)->addElement($element);
    [$inner] = stopCacheCollection();
    stopCacheCollection();

    expect($inner?->tags)->toContain('element::123');
});

it('returns null cache info when nothing was collected', function (): void {
    startCacheCollection();

    expect(stopCacheCollection())->toBe([null, null]);
});

it('keeps the earlier expiry when the same element is collected twice', function (): void {
    $this->travelTo(now()->startOfMinute());
    startCacheCollection();

    $element = new TestExpirableElementCachesElement;
    $element->id = 123;
    $element->expiryDate = now()->addMinutes(10);
    app(CacheDependencyCollector::class)->addElement($element);

    $element->expiryDate = now()->addMinutes(5);
    app(CacheDependencyCollector::class)->addElement($element);

    [$dependency, $duration] = stopCacheCollection();

    expect($dependency?->tags)->toBe([
        'element',
        'element::'.TestExpirableElementCachesElement::class,
        'element::123',
    ]);

    expect($duration)->toBe(300);
});

it('expires caches at the start of the minute an element expires', function (string $expiryDate, ?int $expected): void {
    $this->travelTo(new DateTime('2026-01-01 09:30:30'));
    startCacheCollection();

    $element = new TestExpirableElementCachesElement;
    $element->id = 123;
    $element->expiryDate = new DateTime($expiryDate);

    app(CacheDependencyCollector::class)->addElement($element);

    expect(stopCacheCollection()[1])->toBe($expected);
})->with([
    'a later minute' => ['2026-01-01 09:35:45', 270],
    'later this minute' => ['2026-01-01 09:30:45', 0],
    'already expired' => ['2026-01-01 09:30:15', null],
]);

it('throws when stopping cache collection without starting it', function (): void {
    $this->elementCaches->stopCollectingCacheInfo();
})->throws(RuntimeException::class, 'Element cache invalidation tags are not currently being collected.');

it('dispatches an event when invalidating all caches', function (): void {
    Event::fake([CacheTagsInvalidated::class]);

    $tags = $this->elementCaches->invalidateAll();

    expect($tags)->toBe(['element']);

    Event::assertDispatched(fn (CacheTagsInvalidated $event): bool => $event->tags === ['element']
        && $event->element === null);
});

it('dispatches an event when invalidating an element type', function (): void {
    Event::fake([CacheTagsInvalidated::class]);

    $tags = $this->elementCaches->invalidateForElementType(Entry::class);

    expect($tags)->toBe(['element::'.Entry::class]);

    Event::assertDispatched(fn (CacheTagsInvalidated $event): bool => $event->tags === ['element::'.Entry::class]
        && $event->element === null);
});

it('invalidates cached queries for an element type', function (): void {
    EntryModel::factory()->create();

    expect(entryQuery()->cache()->count())->toBe(1);

    EntryModel::factory()->create();

    expect(entryQuery()->cache()->count())->toBe(1);

    $this->elementCaches->invalidateForElementType(Entry::class);

    expect(entryQuery()->cache()->count())->toBe(2);
});

it('normalizes custom cache tags for an element', function (): void {
    Event::fake([CacheTagsInvalidated::class]);

    $element = new TestElementCachesElement;
    $element->id = 123;
    $element->setCustomCacheTags(['custom', 'element::already-prefixed']);

    $tags = $this->elementCaches->invalidateForElement($element);

    expect($tags)->toBe([
        'element::'.TestElementCachesElement::class.'::*',
        'element::123',
        'element::'.TestElementCachesElement::class.'::custom',
        'element::already-prefixed',
    ]);

    Event::assertDispatched(fn (CacheTagsInvalidated $event): bool => $event->tags === $tags
        && $event->element === $element);
});

it('includes owner tags for nested elements', function (): void {
    $owner = new TestElementCachesElement;
    $owner->id = 456;

    $element = new TestNestedElementCachesElement;
    $element->id = 123;
    $element->setOwner($owner);
    $element->setCustomCacheTags(['custom']);

    $tags = $this->elementCaches->invalidateForElement($element);

    expect($tags)->toBe([
        'element::'.TestNestedElementCachesElement::class.'::*',
        'element::123',
        'element::456',
        'element::'.TestNestedElementCachesElement::class.'::custom',
    ]);
});

it('handles nested elements without an owner', function (): void {
    $element = new TestNestedElementCachesElement;
    $element->id = 123;
    $element->setCustomCacheTags(['custom']);

    $tags = $this->elementCaches->invalidateForElement($element);

    expect($tags)->toBe([
        'element::'.TestNestedElementCachesElement::class.'::*',
        'element::123',
        'element::'.TestNestedElementCachesElement::class.'::custom',
    ]);
});

it('falls back to the owner when resolving the root owner fails', function (): void {
    $owner = new TestRootOwnerExceptionElementCachesElement;
    $owner->id = 456;
    $owner->draftId = 1;

    $element = new TestNestedElementCachesElement;
    $element->id = 123;
    $element->setOwner($owner);
    $element->setCustomCacheTags(['custom']);

    $tags = $this->elementCaches->invalidateForElement($element);

    expect($tags)->toBe([
        'element::'.TestNestedElementCachesElement::class.'::*',
        'element::123',
        'element::456',
        'element::'.TestNestedElementCachesElement::class.'::drafts',
    ]);
});

it('uses draft and revision invalidation tags instead of custom tags', function (callable $configureOwner, string $expectedTag): void {
    $owner = new TestElementCachesElement;
    $owner->id = 456;
    $configureOwner($owner);

    $element = new TestNestedElementCachesElement;
    $element->id = 123;
    $element->setOwner($owner);
    $element->setCustomCacheTags(['custom']);

    $tags = $this->elementCaches->invalidateForElement($element);

    expect($tags)->toBe([
        'element::'.TestNestedElementCachesElement::class.'::*',
        'element::123',
        'element::456',
        $expectedTag,
    ]);
})->with([
    'draft root' => [
        function (TestElementCachesElement $owner): void {
            $owner->draftId = 1;
        },
        'element::'.TestNestedElementCachesElement::class.'::drafts',
    ],
    'revision root' => [
        function (TestElementCachesElement $owner): void {
            $owner->revisionId = 1;
        },
        'element::'.TestNestedElementCachesElement::class.'::revisions',
    ],
]);

function elementCachesTestElement(int $id): TestElementCachesElement
{
    $element = new TestElementCachesElement;
    $element->id = $id;

    return $element;
}

/**
 * @return ArrayObject<int, list<string>>
 */
function recordElementCachesTagInvalidations(): ArrayObject
{
    $invalidations = new ArrayObject;
    Event::listen(TagsInvalidated::class, fn (TagsInvalidated $event) => $invalidations->append((array) $event->tags));

    return $invalidations;
}

it('invalidates tags right away outside a transaction, and once the transaction commits inside one', function (): void {
    $invalidations = recordElementCachesTagInvalidations();

    $this->elementCaches->invalidateForElement(elementCachesTestElement(123));

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toContain('element::123')
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeFalse();

    DB::transaction(function () use ($invalidations): void {
        $this->elementCaches->invalidateForElement(elementCachesTestElement(456));

        expect($invalidations)->toHaveCount(1)
            ->and(app(CacheInvalidator::class)->hasPending(['element::456']))->toBeTrue();
    });

    expect($invalidations)->toHaveCount(2)
        ->and($invalidations[1])->toContain('element::456')
        ->and(app(CacheInvalidator::class)->hasPending(['element::456']))->toBeFalse();
});

it('invalidates deferred tags once the outermost transaction commits, even when a nested one rolls back', function (): void {
    $invalidations = recordElementCachesTagInvalidations();

    DB::transaction(function () use ($invalidations): void {
        app(CacheInvalidator::class)->deferInvalidations(function (): void {
            app(CacheInvalidator::class)->deferInvalidations(fn () => $this->elementCaches->invalidateForElement(elementCachesTestElement(1)));
            $this->elementCaches->invalidateForElement(elementCachesTestElement(2));
        });

        try {
            DB::transaction(function (): never {
                app(CacheInvalidator::class)->deferInvalidations(fn () => $this->elementCaches->invalidateForElement(elementCachesTestElement(3)));

                throw new RuntimeException('Rolled back');
            });
        } catch (RuntimeException) {
        }

        expect($invalidations)->toHaveCount(0);
    });

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toEqualCanonicalizing([
            'element::'.TestElementCachesElement::class.'::*',
            'element::1',
            'element::2',
            'element::3',
        ]);
});

it('keeps tags from a rolled-back transaction pending until the next flush', function (): void {
    $invalidations = recordElementCachesTagInvalidations();

    try {
        DB::transaction(function (): never {
            $this->elementCaches->invalidateForElement(elementCachesTestElement(123));

            throw new RuntimeException('Rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($invalidations)->toHaveCount(0)
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeTrue();

    $this->elementCaches->invalidateForElement(elementCachesTestElement(456));

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toContain('element::123', 'element::456')
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeFalse();
});

it('invalidates pending tags when the request terminates if an earlier after-commit callback throws', function (): void {
    $invalidations = recordElementCachesTagInvalidations();

    DB::beginTransaction();
    DB::afterCommit(fn () => throw new RuntimeException('Callback failed'));
    $this->elementCaches->invalidateForElement(elementCachesTestElement(123));

    expect(fn () => DB::commit())->toThrow(RuntimeException::class, 'Callback failed')
        ->and($invalidations)->toHaveCount(0)
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeTrue();

    app()->terminate();

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toContain('element::123')
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeFalse();
});

it('invalidates leftover tags when a queued job finishes, but not a sync one', function (): void {
    $invalidations = recordElementCachesTagInvalidations();

    DB::beginTransaction();
    DB::afterCommit(fn () => throw new RuntimeException('Callback failed'));
    $this->elementCaches->invalidateForElement(elementCachesTestElement(123));

    expect(fn () => DB::commit())->toThrow(RuntimeException::class, 'Callback failed');

    event(new JobProcessed('sync', new SyncJob(app(), '{}', 'sync', 'default')));

    expect($invalidations)->toHaveCount(0)
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeTrue();

    event(new JobProcessed('database', Mockery::mock(Job::class, ['getQueue' => 'default', 'payload' => []])));

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toContain('element::123')
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeFalse();
});

it('reports a failed invalidation and keeps its tags pending for the next flush', function (): void {
    Exceptions::fake();
    $invalidations = recordElementCachesTagInvalidations();
    $store = new ArrayObject(['fails' => true]);
    Event::listen(TagsInvalidated::class, function () use ($store): void {
        if ($store['fails']) {
            throw new RuntimeException('Cache store failed');
        }
    });

    $this->elementCaches->invalidateForElement(elementCachesTestElement(123));

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Cache store failed');
    expect(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeTrue();

    $store['fails'] = false;
    $invalidations->exchangeArray([]);
    $this->elementCaches->invalidateForElement(elementCachesTestElement(456));

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toContain('element::123', 'element::456')
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeFalse();
});

it('drops a failed invalidation’s tags instead of retrying them when there are more than 1,000', function (): void {
    Exceptions::fake();
    Event::listen(TagsInvalidated::class, fn () => throw new RuntimeException('Cache store failed'));

    app(CacheInvalidator::class)->deferInvalidations(function (): void {
        foreach (range(1, 1000) as $id) {
            $this->elementCaches->invalidateForElement(elementCachesTestElement($id));
        }
    });

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Cache store failed');
    expect(app(CacheInvalidator::class)->hasPending(['element::1']))->toBeFalse();
});

it('invalidates leftover tags before a long-running process handles its next operation', function (): void {
    $invalidations = recordElementCachesTagInvalidations();

    try {
        DB::transaction(function (): never {
            $this->elementCaches->invalidateForElement(elementCachesTestElement(123));

            throw new RuntimeException('Rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($invalidations)->toHaveCount(0);

    app(PrepareCraftForNextOperation::class)->prepare(app());

    expect($invalidations)->toHaveCount(1)
        ->and($invalidations[0])->toContain('element::123')
        ->and(app(CacheInvalidator::class)->hasPending(['element::123']))->toBeFalse();
});
