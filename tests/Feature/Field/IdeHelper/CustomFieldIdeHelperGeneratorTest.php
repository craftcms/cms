<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Asset\Models\Volume;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\EntryTypes;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\IdeHelper\CustomFieldIdeHelperGenerator;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayout as FieldLayoutData;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    actingAs(User::findOne());

    $this->ideHelperPath = storage_path('framework/testing/ide-helper');
    Cms::config()->ideHelperEnabled = true;
    Cms::config()->ideHelperPath = $this->ideHelperPath;
    File::ensureDirectoryExists($this->ideHelperPath);
    File::cleanDirectory($this->ideHelperPath);
});

afterEach(function (): void {
    if (File::isDirectory($this->ideHelperPath)) {
        File::deleteDirectory($this->ideHelperPath);
    }
});

describe('CustomFieldIdeHelperGenerator', function (): void {
    it('writes the IDE helper file with element field properties', function (): void {
        $field = Field::factory()->create([
            'handle' => 'blogContent',
            'type' => PlainText::class,
        ]);

        $entryModel = Entry::factory()
            ->withFieldLayout(FieldLayout::factory()->forField($field))
            ->create();

        $generator = app(CustomFieldIdeHelperGenerator::class);
        $generator->generate();

        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        expect(File::exists($helperFile))->toBeTrue();

        $content = File::get($helperFile);
        expect($content)
            ->toContain('@property')
            ->toContain('$blogContent');
    });

    it('regenerates IDE helper when a field is saved via project config', function (): void {
        $field = Field::factory()->create([
            'handle' => 'testRegenField',
            'type' => PlainText::class,
        ]);

        $entryModel = Entry::factory()
            ->withFieldLayout(FieldLayout::factory()->forField($field))
            ->create();

        $fieldsService = app(Fields::class);

        // Verify the helper file doesn't exist yet
        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        expect(File::exists($helperFile))->toBeFalse();

        // Save the field through the real code path, which triggers project config events
        $fieldType = $fieldsService->getFieldById($field->id);
        $fieldType->name = $fieldType->name.' Updated';

        $fieldsService->saveField($fieldType);

        // Regenerated once the request ends, after every change it makes
        expect(File::exists($helperFile))->toBeFalse();

        event(new RequestHandled(request(), response('')));

        expect(File::exists($helperFile))->toBeTrue();

        $content = File::get($helperFile);
        expect($content)->toContain('testRegenField');
    });

    it('includes every content model change made during the same request', function (): void {
        $fieldsService = app(Fields::class);
        $field = $fieldsService->createField(['type' => PlainText::class, 'name' => 'Probe field', 'handle' => 'probeField']);
        expect($fieldsService->saveField($field))->toBeTrue();

        foreach (['firstProbe', 'secondProbe'] as $handle) {
            $entryType = new EntryType(['name' => $handle, 'handle' => $handle]);
            $entryType->setFieldLayout(
                new FieldLayoutData(['type' => EntryElement::class])
                    ->tab('Content', fn (FieldLayoutTab $tab) => $tab->field('probeField'))
            );

            expect(app(EntryTypes::class)->saveEntryType($entryType))->toBeTrue();
        }

        event(new RequestHandled(request(), response('')));

        expect(File::get($this->ideHelperPath.'/custom-fields.php'))
            ->toContain('class FirstProbe extends Entry')
            ->toContain('class SecondProbe extends Entry');
    });

    it('regenerates IDE helper when an Artisan command that changed the content model finishes', function (): void {
        $field = Field::factory()->create([
            'handle' => 'commandRegenField',
            'type' => PlainText::class,
        ]);

        Entry::factory()
            ->withFieldLayout(FieldLayout::factory()->forField($field))
            ->create();

        $fieldsService = app(Fields::class);
        $fieldType = $fieldsService->getFieldById($field->id);
        $fieldType->name = $fieldType->name.' Updated';
        $fieldsService->saveField($fieldType);

        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        expect(File::exists($helperFile))->toBeFalse();

        event(new CommandFinished('craft:up', new ArrayInput([]), new NullOutput, 0));

        expect(File::get($helperFile))->toContain('commandRegenField');
    });

    it('normalizes layout handles to StudlyCase', function (): void {
        $generator = app(CustomFieldIdeHelperGenerator::class);

        expect($generator->normalizeHandle('blog-posts'))->toBe('BlogPosts')
            ->and($generator->normalizeHandle('my_category'))->toBe('MyCategory')
            ->and($generator->normalizeHandle('simpleHandle'))->toBe('SimpleHandle');
    });

    it('generates entry type classes', function (): void {
        $field = Field::factory()->create([
            'handle' => 'articleBody',
            'type' => PlainText::class,
        ]);

        $entryModel = Entry::factory()
            ->withFieldLayout(FieldLayout::factory()->forField($field))
            ->create();

        $generator = app(CustomFieldIdeHelperGenerator::class);
        $generator->generate();

        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        $content = File::get($helperFile);

        $entryTypeHandle = Str::studly($entryModel->entryType->handle);

        expect($content)
            ->toContain("class {$entryTypeHandle} extends Entry")
            ->toContain('$articleBody');
    });

    it('generates use imports inside namespace blocks for matrix fields', function (): void {
        $imageEntryType = EntryTypeModel::factory()
            ->withFieldLayout()
            ->create([
                'name' => 'Image',
                'handle' => 'image',
            ]);

        $headingEntryType = EntryTypeModel::factory()->create([
            'name' => 'Heading',
            'handle' => 'heading',
        ]);

        $matrixField = Field::factory()->create([
            'handle' => 'contentBlocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$imageEntryType->id, $headingEntryType->id]],
        ]);

        $entryModel = Entry::factory()
            ->withFieldLayout(FieldLayout::factory()->forField($matrixField))
            ->create();

        $generator = app(CustomFieldIdeHelperGenerator::class);
        $generator->generate();

        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        $content = File::get($helperFile);

        // use imports should be inside namespace blocks, not at the top level
        expect($content)
            ->toContain("namespace CraftCms\\Cms\\Entry\\Elements {\n    use CraftCms\\Cms\\Element\\ElementCollection;")
            ->toContain('use CraftCms\\Cms\\Element\\Queries\\EntryQuery;')
            ->toContain('EntryQuery<Heading|Image>|ElementCollection<int, Heading|Image>')
            ->toContain('$contentBlocks');
    });

    it('generates volume-specific asset classes', function (): void {
        $field = Field::factory()->create([
            'handle' => 'altText',
            'type' => PlainText::class,
        ]);

        $fieldLayout = FieldLayout::factory()->forField($field)->create([
            'type' => Asset::class,
        ]);

        Volume::factory()->create([
            'handle' => 'images',
            'fieldLayoutId' => $fieldLayout->id,
        ]);

        app(Fields::class)->invalidateCaches();
        app(Fields::class)->refreshFields();

        $generator = app(CustomFieldIdeHelperGenerator::class);
        $generator->generate();

        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        $content = File::get($helperFile);

        expect($content)
            ->toContain('class Images_Asset')
            ->toContain('$altText');
    });

    it('generates multiple volume-specific asset classes', function (): void {
        $field1 = Field::factory()->create([
            'handle' => 'altText',
            'type' => PlainText::class,
        ]);

        $field2 = Field::factory()->create([
            'handle' => 'caption',
            'type' => PlainText::class,
        ]);

        $fieldLayout1 = FieldLayout::factory()->forField($field1)->create([
            'type' => Asset::class,
        ]);

        $fieldLayout2 = FieldLayout::factory()->forField($field2)->create([
            'type' => Asset::class,
        ]);

        Volume::factory()->create([
            'handle' => 'images',
            'fieldLayoutId' => $fieldLayout1->id,
        ]);

        Volume::factory()->create([
            'handle' => 'documents',
            'fieldLayoutId' => $fieldLayout2->id,
        ]);

        app(Fields::class)->invalidateCaches();
        app(Fields::class)->refreshFields();

        $generator = app(CustomFieldIdeHelperGenerator::class);
        $generator->generate();

        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        $content = File::get($helperFile);

        expect($content)
            ->toContain('class Images_Asset')
            ->toContain('$altText')
            ->toContain('class Documents_Asset')
            ->toContain('$caption');
    });

    it('creates a .gitignore in the output directory', function (): void {
        $generator = app(CustomFieldIdeHelperGenerator::class);
        $generator->generate();

        $gitignore = $this->ideHelperPath.'/.gitignore';
        expect(File::exists($gitignore))->toBeTrue()
            ->and(File::get($gitignore))->toBe('*');
    });

    it('does not overwrite an existing .gitignore', function (): void {
        File::put($this->ideHelperPath.'/.gitignore', "custom\n");

        $generator = app(CustomFieldIdeHelperGenerator::class);
        $generator->generate();

        expect(File::get($this->ideHelperPath.'/.gitignore'))->toBe("custom\n");
    });

    it('can be generated via artisan command', function (): void {
        $field = Field::factory()->create([
            'handle' => 'commandTestField',
            'type' => PlainText::class,
        ]);

        $fieldLayout = FieldLayout::factory()->forField($field)->create();
        $entryModel = Entry::factory()->create();
        $entryModel->element->update(['fieldLayoutId' => $fieldLayout->id]);
        $entryModel->entryType->update(['fieldLayoutId' => $fieldLayout->id]);

        app(Fields::class)->invalidateCaches();
        app(Fields::class)->refreshFields();

        $this->artisan('craft:ide-helper:custom-fields')
            ->assertSuccessful();

        $helperFile = $this->ideHelperPath.'/custom-fields.php';
        expect(File::exists($helperFile))->toBeTrue();

        $content = File::get($helperFile);
        expect($content)->toContain('$commandTestField');
    });
});
