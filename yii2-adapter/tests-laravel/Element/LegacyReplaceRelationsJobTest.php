<?php

declare(strict_types=1);

use craft\base\Batchable;
use craft\queue\jobs\ReplaceRelations;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Section\Models\Section as SectionModel;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Models\User as UserModel;
use CraftCms\Yii2Adapter\Tests\DatabaseTestCase;

uses(DatabaseTestCase::class);

class LoadableLegacyReplaceRelations extends ReplaceRelations
{
    public function sources(): Batchable
    {
        return $this->loadData();
    }
}

it('collects drafts, provisional drafts, disabled elements, and revisions as sources, and loads all but revisions', function(): void {
    $this->freezeSecond();
    $oldTarget = EntryModel::factory()->createElement();
    $newTarget = EntryModel::factory()->createElement();

    $disabled = EntryModel::factory()
        ->forSection(SectionModel::factory()->create(['enableVersioning' => true]))
        ->withField('disabledLinks', Entries::class, value: [$oldTarget->id])
        ->createElementWithFields()
        ->element;
    // A save in a later second gives the entry a revision that relates to the old target.
    $this->travel(1)->seconds();
    $disabled->enabled = false;
    expect(Elements::saveElement($disabled))->toBeTrue();
    $revision = Entry::find()->revisionOf($disabled)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();

    $canonical = EntryModel::factory()
        ->withField('relatedEntries', Entries::class)
        ->createElementWithFields()
        ->element;

    $draft = app(Drafts::class)->createDraft($canonical, UserModel::factory()->active()->create()->id);
    $draft->setFieldValue('relatedEntries', [$oldTarget->id]);
    expect(Elements::saveElement($draft))->toBeTrue();

    $provisional = app(Drafts::class)->createDraft($canonical, UserModel::factory()->active()->create()->id, provisional: true);
    $provisional->setFieldValue('relatedEntries', [$oldTarget->id]);
    expect(Elements::saveElement($provisional))->toBeTrue();

    $job = ReplaceRelations::create(Entry::class, Entry::class, [$oldTarget->id], $newTarget->id);
    $expectedIds = [$disabled->id, $draft->id, $provisional->id];

    $sources = new LoadableLegacyReplaceRelations([
        'sourceElementType' => $job->sourceElementType,
        'targetElementType' => $job->targetElementType,
        'sourceIds' => $job->sourceIds,
        'oldTargetIds' => $job->oldTargetIds,
        'newTargetId' => $job->newTargetId,
    ])->sources();
    $loadedIds = collect($sources->getSlice(0, $sources->count()))->map(fn(Entry $entry): ?int => $entry->id)->all();

    expect($job->sourceIds)->toEqualCanonicalizing([...$expectedIds, $revision->id])
        ->and($loadedIds)->toEqualCanonicalizing($expectedIds);
});
