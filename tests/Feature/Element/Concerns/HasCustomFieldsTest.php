<?php

declare(strict_types=1);

use Carbon\Carbon;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());

    $field = Field::factory()->create([
        'handle' => 'testField',
        'type' => PlainText::class,
    ]);

    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayout::factory()->forField($field))
        ->create();

    $this->entry = entryQuery()->id($entryModel->id)->one();
    $this->field = $field;

    $this->createDraft = fn () => app(Drafts::class)->createDraft(
        canonical: $this->entry,
        creatorId: User::findOne()->id,
    );

    $this->insertChangedField = function (ElementInterface $draft, ?Carbon $dateUpdated = null, ?int $elementId = null): void {
        $layoutElementUid = $draft->getFieldLayout()->getCustomFieldElements()[0]->uid;

        DB::table(Table::CHANGEDFIELDS)->insert([
            'elementId' => $elementId ?? $draft->id,
            'siteId' => $draft->siteId,
            'fieldId' => $this->field->id,
            'layoutElementUid' => $layoutElementUid,
            'dateUpdated' => Query::prepareDateForDb($dateUpdated ?? now()),
            'propagated' => true,
        ]);
    };

    $this->reloadDraft = fn (ElementInterface $draft) => entryQuery()
        ->id($draft->id)
        ->draftId($draft->draftId)
        ->one();
});

describe('field values', function (): void {
    test('getFieldValues returns only specified field handles', function (): void {
        $this->entry->setFieldValue('testField', 'test value');
        $values = $this->entry->getFieldValues(['testField']);

        expect($values)->toHaveKey('testField')
            ->and($values['testField'])->toBe('test value');
    });

    test('getFieldValues filters out unspecified fields', function (): void {
        $this->entry->setFieldValue('testField', 'test value');
        $values = $this->entry->getFieldValues(['nonExistentField']);

        expect($values)->not->toHaveKey('testField');
    });

    test('getSerializedFieldValues serializes field values', function (): void {
        $this->entry->setFieldValue('testField', 'test value');
        $values = $this->entry->getSerializedFieldValues();

        expect($values)->toHaveKey('testField')
            ->and($values['testField'])->toBe('test value');
    });

    test('getSerializedFieldValuesForDb returns array', function (): void {
        expect($this->entry->getSerializedFieldValuesForDb())->toBeArray();
    });
});

describe('get and set field values', function (): void {
    test('setFieldValue and getFieldValue roundtrip', function (): void {
        $this->entry->setFieldValue('testField', 'test value');

        expect($this->entry->getFieldValue('testField'))->toBe('test value');
    });

    test('setFieldValues sets multiple values', function (): void {
        $this->entry->setFieldValues([
            'testField' => 'value1',
        ]);

        expect($this->entry->getFieldValue('testField'))->toBe('value1');
    });

    test('setFieldValue marks field as dirty', function (): void {
        $this->entry->setFieldValue('testField', 'new value');

        expect($this->entry->isFieldDirty('testField'))->toBeTrue();
    });

    test('getFieldValue returns normalized value', function (): void {
        $this->entry->setFieldValue('testField', 'test value');
        $value = $this->entry->getFieldValue('testField');

        expect($value)->toBe('test value');
    });
});

describe('dirty fields', function (): void {
    test('setDirtyFields marks fields as dirty', function (): void {
        $this->entry->setDirtyFields(['testField']);

        expect($this->entry->isFieldDirty('testField'))->toBeTrue();
    });

    test('setDirtyFields with merge=false replaces dirty fields', function (): void {
        $this->entry->setDirtyFields(['testField']);
        $this->entry->setDirtyFields(['anotherField'], false);

        expect($this->entry->isFieldDirty('testField'))->toBeFalse()
            ->and($this->entry->isFieldDirty('anotherField'))->toBeTrue();
    });

    test('setDirtyFields with merge=true combines dirty fields', function (): void {
        $this->entry->setDirtyFields(['testField']);
        $this->entry->setDirtyFields(['anotherField'], true);

        expect($this->entry->isFieldDirty('testField'))->toBeTrue()
            ->and($this->entry->isFieldDirty('anotherField'))->toBeTrue();
    });

    test('getDirtyFields returns all dirty field handles', function (): void {
        $this->entry->setDirtyFields(['testField']);

        expect($this->entry->getDirtyFields())->toContain('testField');
    });

    test('validating an element leaves its fields clean', function (): void {
        $this->entry->setFieldValue('testField', 'Stored');
        Elements::saveElement($this->entry);
        $entry = entryQuery()->id($this->entry->id)->one();

        $entry->validate();

        expect($entry->getDirtyFields())->toBe([]);
    });

    test('a posted value only marks its field dirty when it changes the value', function (): void {
        $this->entry->setFieldValue('testField', 'Stored');
        Elements::saveElement($this->entry);
        $entry = entryQuery()->id($this->entry->id)->one();

        $entry->setFieldValueFromRequest('testField', 'Stored');
        expect($entry->isFieldDirty('testField'))->toBeFalse();

        $entry->setFieldValueFromRequest('testField', 'Changed');
        expect($entry->isFieldDirty('testField'))->toBeTrue();
    });

    test('setDirtyFields with empty array clears dirty fields', function (): void {
        $this->entry->setDirtyFields(['testField']);
        $this->entry->setDirtyFields([], false);

        expect($this->entry->getDirtyFields())->toBeEmpty();
    });
});

describe('generated field values', function (): void {
    test('setGeneratedFieldValues stores values', function (): void {
        $this->entry->setGeneratedFieldValues(['test' => 'value']);

        expect($this->entry->getGeneratedFieldValues())->toBe(['test' => 'value']);
    });

    test('getGeneratedFieldValues returns empty array when not set', function (): void {
        expect($this->entry->getGeneratedFieldValues())->toBe([]);
    });

    test('setGeneratedFieldValues overwrites previous values', function (): void {
        $this->entry->setGeneratedFieldValues(['first' => 'value1']);
        $this->entry->setGeneratedFieldValues(['second' => 'value2']);

        expect($this->entry->getGeneratedFieldValues())->toBe(['second' => 'value2']);
    });
});

describe('field param namespace', function (): void {
    test('getFieldParamNamespace returns null by default', function (): void {
        expect($this->entry->getFieldParamNamespace())->toBeNull();
    });

    test('setFieldParamNamespace stores namespace', function (): void {
        $this->entry->setFieldParamNamespace('fields');

        expect($this->entry->getFieldParamNamespace())->toBe('fields');
    });

    test('setFieldParamNamespace with empty string sets null', function (): void {
        $this->entry->setFieldParamNamespace('fields');
        $this->entry->setFieldParamNamespace('');

        expect($this->entry->getFieldParamNamespace())->toBeNull();
    });

    test('setFieldParamNamespace stores non-empty namespace', function (): void {
        $this->entry->setFieldParamNamespace('custom.namespace');

        expect($this->entry->getFieldParamNamespace())->toBe('custom.namespace');
    });
});

describe('outdated fields (_outdatedFields)', function (): void {
    test('returns empty array for canonical elements', function (): void {
        expect($this->entry->getOutdatedFields())->toBeEmpty();
    });

    test('isFieldOutdated returns false for canonical elements', function (): void {
        expect($this->entry->isFieldOutdated('testField'))->toBeFalse();
    });

    test('queries CHANGEDFIELDS table for drafts', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft, elementId: $draft->getCanonicalId());
        $draft = ($this->reloadDraft)($draft);

        expect($draft->getOutdatedFields())->toContain('testField');
    });

    test('uses dateLastMerged when set', function (): void {
        $draft = ($this->createDraft)();

        DB::table(Table::DRAFTS)
            ->where('id', $draft->draftId)
            ->update(['dateLastMerged' => Query::prepareDateForDb(now()->addDay())]);

        ($this->insertChangedField)($draft, now()->subDay(), $draft->getCanonicalId());
        $draft = ($this->reloadDraft)($draft);

        expect($draft->getOutdatedFields())->toBeEmpty();
    });

    test('filters by dateCreated when dateLastMerged is null', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft, now()->subDays(100), $draft->getCanonicalId());
        $draft = ($this->reloadDraft)($draft);

        expect($draft->getOutdatedFields())->toBeEmpty();
    });

    test('isFieldOutdated returns true for outdated field', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft, elementId: $draft->getCanonicalId());
        $draft = ($this->reloadDraft)($draft);

        expect($draft->isFieldOutdated('testField'))->toBeTrue();
    });

    test('caches results', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft, elementId: $draft->getCanonicalId());
        $draft = ($this->reloadDraft)($draft);

        $outdatedFields1 = $draft->getOutdatedFields();

        DB::table(Table::CHANGEDFIELDS)->where('elementId', $draft->getCanonicalId())->delete();

        $outdatedFields2 = $draft->getOutdatedFields();

        expect($outdatedFields1)->toBe($outdatedFields2)
            ->and($outdatedFields2)->toContain('testField');
    });
    test('ignores the draft’s own changes, which are modified rather than outdated', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft);
        $draft = ($this->reloadDraft)($draft);

        expect($draft->getOutdatedFields())->toBeEmpty()
            ->and($draft->getModifiedFields())->toContain('testField');
    });
});

describe('modified fields (_modifiedFields)', function (): void {
    test('returns empty array for canonical elements', function (): void {
        expect($this->entry->getModifiedFields())->toBeEmpty();
    });

    test('isFieldModified returns false for canonical elements', function (): void {
        expect($this->entry->isFieldModified('testField'))->toBeFalse();
    });

    test('queries CHANGEDFIELDS table for drafts', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft);
        $draft = ($this->reloadDraft)($draft);

        expect($draft->getModifiedFields())->toContain('testField');
    });

    test('does not filter by date', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft, now()->subYears(10));
        $draft = ($this->reloadDraft)($draft);

        expect($draft->getModifiedFields())->toContain('testField');
    });

    test('isFieldModified returns true for modified field', function (): void {
        $draft = ($this->createDraft)();
        ($this->insertChangedField)($draft);
        $draft = ($this->reloadDraft)($draft);

        expect($draft->isFieldModified('testField'))->toBeTrue();
    });
});
