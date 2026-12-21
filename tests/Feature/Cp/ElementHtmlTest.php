<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Analysis\Data\ImageAnalysis;
use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Events\ElementCardPartsResolving;
use CraftCms\Cms\Cp\Events\ElementChipHtmlResolving;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Revisions;
use CraftCms\Cms\Entry\Elements\Entry as EntryElement;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Entry\Models\EntryType as EntryTypeModel;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\ContentBlock;
use CraftCms\Cms\Field\Entries as EntriesField;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Image\Data\ImageColors;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Tests\TestClasses\Asset\ControlPanelAssetTransformDriver;
use CraftCms\Cms\Tests\TestClasses\Field\ModeThumbnailField;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travel;

beforeEach(function () {
    actingAs(User::findOne());
    $this->elementHtml = app(ElementHtml::class);
});

describe('elementChipHtml', function () {
    it('fits thumbnails in both chip sizes', function (string $size, ?string $appearance, int $pixels) {
        $entry = Entry::factory()->withField('thumbnail', ModeThumbnailField::class, value: 'fit')
            ->createElementWithFields()->element;
        $layout = $entry->getFieldLayout();
        $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];

        expect($this->elementHtml->elementChipHtml($entry, ['size' => $size, 'appearance' => $appearance]))
            ->toContainTag('craft-thumbnail', ['mode' => 'fit', 'sizes' => "calc({$pixels}rem/16)"]);
    })->with([
        'small' => ['small', null, 26],
        'small plain' => ['small', 'plain', 30],
        'large' => ['large', null, 120],
    ]);

    it('leaves out the thumbnail when the element has none', function () {
        $entry = Entry::factory()->createElement();

        $html = $this->elementHtml->elementChipHtml($entry);

        expect($html)->not->toContainTag('craft-chip', ['show-thumb' => true])
            ->and($html)->not->toContain('slot="thumbnail"')
            ->and($html)->toContain('"showThumb":true');
    });

    it('prompts a user’s copy-URL menu item with the URL it copies', function (Closure $user, string $label, string $prompt) {
        $html = $this->elementHtml->elementChipHtml($user(), ['showActionMenu' => true]);

        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $item = new DOMXPath($dom)->query(sprintf('//craft-action-item[normalize-space(.)="%s"]', $label))->item(0);

        expect($item)->not->toBeNull()
            ->and(Json::decode($item->getAttribute('action'))['detail']['behavior']['prompt'])->toBe($prompt);
    })->with([
        'activation' => [fn () => UserModel::factory()->pending()->createElement(['password' => null]), 'Copy activation URL…', 'Copy the activation URL'],
        'password reset' => [fn () => UserModel::factory()->createElement(), 'Copy password reset URL…', 'Copy the password reset URL'],
    ]);

    it('renders field and index variants with expected controls', function () {
        $user = User::findOne(1);

        expect($user)->toBeInstanceOf(User::class);

        $indexHtml = $this->elementHtml->elementChipHtml($user);
        $fieldHtml = $this->elementHtml->elementChipHtml($user, [
            'context' => 'field',
            'inputName' => 'myFieldName[]',
        ]);

        expect($fieldHtml)->toContain('removable')
            ->and($fieldHtml)->toContain('name="myFieldName[]"')
            ->and($indexHtml)->toContain('<craft-indicator')
            ->and($this->elementHtml->elementChipHtml($user, ['showStatus' => false]))->not->toContain('<craft-indicator')
            ->and($indexHtml)->toContain('thumb')
            ->and($this->elementHtml->elementChipHtml($user, ['showThumb' => false]))->not->toContain('thumb');

        $labelPattern = '/<craft-truncate id="[^"]+" class="label">/';
        expect((bool) preg_match($labelPattern, $indexHtml))->toBeTrue()
            ->and((bool) preg_match($labelPattern, (string) $this->elementHtml->elementChipHtml($user, ['showLabel' => false])))->toBeFalse();
    });

    it('adds error marker in field context and trashed data when trashed', function () {
        $user = User::findOne(1);

        expect($user)->toBeInstanceOf(User::class);

        $indexHtml = $this->elementHtml->elementChipHtml($user);
        expect($indexHtml)->not->toContain('error')
            ->and($indexHtml)->not->toContain('data-trashed');

        $user->errors()->add('foo', 'bad error');
        $fieldHtmlWithErrors = $this->elementHtml->elementChipHtml($user, ['context' => 'field']);
        $user->errors()->forget('foo');

        $user->trashed = true;
        $trashedHtml = $this->elementHtml->elementChipHtml($user);
        $user->trashed = false;

        expect($fieldHtmlWithErrors)->toContain('error')
            ->and($trashedHtml)->toContain('data-trashed');
    });

    it('dispatches and allows overriding ElementChipHtmlResolving', function () {
        $user = User::findOne(1);
        expect($user)->toBeInstanceOf(User::class);

        Event::listen(function (ElementChipHtmlResolving $event) {
            $event->html = '<div>overridden-chip</div>';
        });

        $html = $this->elementHtml->elementChipHtml($user);

        expect($html)->toBe('<div>overridden-chip</div>');
    });

    it('links custom element labels when the element authorizes viewing', function () {
        $element = new ElementHtmlTestElement;
        $element->id = 123;
        $element->title = 'Payment #123';

        $html = $this->elementHtml->elementChipHtml($element, [
            'hyperlink' => true,
        ]);

        expect($html)->toContain('<a class="label-link" href="')
            ->and($html)->toContain('/custom-elements/123');
    });

    it('truncates a draft’s title on its own, so its draft label can wrap below it', function () {
        $canonical = Entry::factory()->createElement(['title' => 'Original']);
        $draft = app(Drafts::class)->createDraft(canonical: $canonical, creatorId: 1, name: 'Spring programme');

        expect($this->elementHtml->elementChipHtml($draft))
            ->toMatch('/<span id="[^"]+" class="label"><span class="label-link"><craft-truncate>Original<\/craft-truncate><span class="context-label">Spring programme<\/span><\/span><\/span>/')
            ->and($this->elementHtml->elementChipHtml($canonical))
            ->toMatch('/<craft-truncate id="[^"]+" class="label"><span class="label-link">Original<\/span><\/craft-truncate>/');
    });

    it('lets a selectable chip render its own labelled checkbox', function () {
        $user = User::findOne();

        $html = $this->elementHtml->elementChipHtml($user, ['selectable' => true]);

        expect($html)
            ->toContainTag('craft-chip', [
                'selectable' => true,
                'select-label' => "Select {$user->getUiLabel()}",
            ])
            ->not->toContain('class="checkbox"');
    });
});

describe('presentation', function () {
    it('gives list views chip data without card markup', function () {
        $entry = Entry::factory()->createElement();

        $presentation = $this->elementHtml->presentation($entry);

        expect($presentation)
            ->toHaveKeys(['id', 'label', 'url', 'cpEditUrl', 'status'])
            ->and($presentation['id'])->toBe($entry->id)
            ->and($presentation)->not->toHaveKey('cardHeaderHtml');
    });

    it('adds card parts for card views', function () {
        $entry = Entry::factory()->createElement();

        expect($this->elementHtml->presentation($entry, 'cards'))
            ->toHaveKeys(['id', 'label', 'cardAttributes', 'cardHeaderHtml', 'cardContentHtml']);
    });
});

describe('elementCardHtml', function () {
    it('uses fit consistently for inline and separate thumbnails and presence', function (string $supportedMode) {
        $entry = Entry::factory()->withField('thumbnail', ModeThumbnailField::class, value: $supportedMode)
            ->createElementWithFields()->element;
        $layout = $entry->getFieldLayout();
        $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
        $attributes = $this->elementHtml->elementCardAttributes($entry);
        $inline = $this->elementHtml->elementCardHtml($entry);
        $separate = $this->elementHtml->elementCardThumbHtml($entry);

        expect($this->elementHtml->elementCardContentHtml($entry, ['withThumb' => false]))
            ->not->toContainTag('craft-thumbnail');

        if ($supportedMode === 'fit') {
            expect($attributes['class'])->toContain('thumb-end');
            expect($inline)->toContainTag('craft-thumbnail', ['mode' => 'fit', 'sizes' => 'calc(120rem/16)']);
            expect($separate)->toContainTag('craft-thumbnail', ['mode' => 'fit', 'sizes' => 'calc(120rem/16)']);
        } else {
            expect($attributes['class'])->not->toContain('thumb-end');
            expect($inline)->not->toContainTag('craft-thumbnail');
            expect($separate)->toBe('');
        }
    })->with(['fit provider' => 'fit', 'crop-only provider' => 'crop']);

    it('hides the action menu of a card whose only action is Edit, which its edit button covers', function (Closure $element, bool $hidden) {
        $html = $this->elementHtml->elementCardHtml($element(), ['showActionMenu' => true]);

        expect($html)->toContainTag('craft-action-menu', ['hidden' => $hidden]);
    })->with([
        'the current user, with only Edit' => [fn () => User::findOne(1), true],
        'an entry, with View and Copy too' => [fn () => Entry::factory()->createElement(), false],
    ]);

    it('puts the card’s title bar in its header', function () {
        $html = $this->elementHtml->elementCardHtml(Entry::factory()->createElement(), ['showActionMenu' => true]);

        expect($html)->toContainTag('div', ['slot' => 'header-content']);
    });

    it('renders hidden input in field context', function () {
        $user = User::findOne(1);
        expect($user)->toBeInstanceOf(User::class);

        $html = $this->elementHtml->elementCardHtml($user, [
            'context' => 'field',
            'inputName' => 'myFieldName[]',
        ]);

        expect($html)->toContain('class="card')
            ->and($html)->toContain('name="myFieldName[]"');
    });

    it('covers an asset’s card only with an opaque image that can fill it', function (string $filename, int $width, int $height, bool $covered, string $color = '#3a6ea5') {
        new ControlPanelAssetTransformDriver()->register();
        useAssetTransformer('test');
        $asset = Asset::factory()->createElement(['filename' => $filename, 'width' => $width, 'height' => $height]);
        $luminance = [[[0.1, 0.6], null], [[0.02, 0.3], [0.05, 0.4]]];
        $asset->analysis = new ImageAnalysis(colors: new ImageColors(grid: [[$color]], luminance: $luminance));

        $attributes = $this->elementHtml->elementCardAttributes($asset);

        expect($attributes['cover-src'] ?? null)->toBe($covered ? '/transforms/800x600.webp' : null)
            ->and($attributes['luminance'] ?? null)->toBe($covered ? $luminance : null);
    })->with([
        'smallest' => ['photo.jpg', 480, 360, true],
        'too narrow' => ['photo.jpg', 479, 360, false],
        'too short' => ['photo.jpg', 480, 359, false],
        'widest' => ['photo.jpg', 1200, 600, true],
        'too wide' => ['photo.jpg', 1201, 600, false],
        'tallest' => ['photo.jpg', 600, 800, true],
        'too tall' => ['photo.jpg', 599, 800, false],
        'opaque png' => ['logo.png', 800, 600, true],
        'transparent' => ['logo.png', 800, 600, false, '#3a6ea580'],
    ]);

    it('covers an element’s card with the image its thumbnail field shows, with the cover or auto thumb style', function (int $width, string $style, bool $covered) {
        new ControlPanelAssetTransformDriver()->register();
        useAssetTransformer('test');
        $luminance = [[[0.1, 0.6]], [[0.02, 0.3]]];
        $asset = Asset::factory()->createElement([
            'width' => $width,
            'height' => 600,
            'analysis' => ['colors' => ['grid' => [['#3a6ea5']], 'luminance' => $luminance]],
        ]);
        $entry = Entry::factory()->withField('images', Assets::class, value: [$asset->id])
            ->createElementWithFields()->element;
        $layout = $entry->getFieldLayout();
        $layout->thumbSources = ['layoutElement:'.$layout->getCustomFieldElements()[0]->uid];
        $layout->setCardThumbStyle($style);

        $attributes = $this->elementHtml->elementCardAttributes($entry);

        expect($attributes['cover-src'] ?? null)->toBe($covered ? '/transforms/800x600.webp' : null)
            ->and($attributes['luminance'] ?? null)->toBe($covered ? $luminance : null);
    })->with([
        'fills the card' => [800, 'cover', true],
        'too small for auto, with cover' => [400, 'cover', true],
        'fills the card, with auto' => [800, 'auto', true],
        'too small, with auto' => [400, 'auto', false],
        'normal thumb style' => [800, 'normal', false],
    ]);

    it('covers an element’s card with the image from its first thumb source that has a thumbnail', function (bool $firstHasThumb, bool $covered) {
        new ControlPanelAssetTransformDriver()->register();
        useAssetTransformer('test');
        $asset = Asset::factory()->createElement([
            'width' => 800,
            'height' => 600,
            'analysis' => ['colors' => ['grid' => [['#3a6ea5']], 'luminance' => [[[0.1, 0.6]]]]],
        ]);
        $entry = Entry::factory()
            ->withField('thumbnail', ModeThumbnailField::class, value: $firstHasThumb ? 'fit' : null)
            ->withField('images', Assets::class, value: [$asset->id])
            ->createElementWithFields()->element;
        $layout = $entry->getFieldLayout();
        $layout->thumbSources = array_map(fn (CustomField $field) => "layoutElement:{$field->uid}", $layout->getCustomFieldElements());
        $layout->setCardThumbStyle('cover');

        expect($this->elementHtml->elementCardAttributes($entry)['cover-src'] ?? null)
            ->toBe($covered ? '/transforms/800x600.webp' : null);
    })->with([
        'first source has no thumbnail' => [false, true],
        'first source has a non-asset thumbnail' => [true, false],
    ]);

    it('covers an element’s card with the image from a thumb source within a Content Block', function () {
        new ControlPanelAssetTransformDriver()->register();
        useAssetTransformer('test');
        $asset = Asset::factory()->createElement([
            'width' => 800,
            'height' => 600,
            'analysis' => ['colors' => ['grid' => [['#3a6ea5']], 'luminance' => [[[0.1, 0.6]]]]],
        ]);
        $innerField = Field::factory()->create(['handle' => 'innerImages', 'type' => Assets::class]);
        Fields::refreshFields();
        $innerUid = Str::uuid()->toString();
        $entry = Entry::factory()->withField('block', ContentBlock::class, [
            'fieldLayouts' => [
                Str::uuid()->toString() => [
                    'tabs' => [[
                        'name' => 'Content',
                        'elements' => [[
                            'uid' => $innerUid,
                            'type' => CustomField::class,
                            'fieldUid' => $innerField->uid,
                        ]],
                    ]],
                ],
            ],
        ], value: ['fields' => ['innerImages' => [$asset->id]]])
            ->createElementWithFields()->element;
        $layout = $entry->getFieldLayout();
        $layout->thumbSources = ["contentBlock:{$layout->getCustomFieldElements()[0]->uid}.layoutElement:{$innerUid}"];
        $layout->setCardThumbStyle('cover');

        expect($this->elementHtml->elementCardAttributes($entry)['cover-src'] ?? null)->toBe('/transforms/800x600.webp');
    });

    it('covers a user’s card with their photo, with the cover thumb style', function (string $style, bool $covered) {
        new ControlPanelAssetTransformDriver()->register();
        useAssetTransformer('test');
        $user = UserModel::factory()->createElement();
        $user->setPhoto(Asset::factory()->createElement([
            'width' => 800,
            'height' => 600,
            'analysis' => ['colors' => ['grid' => [['#3a6ea5']], 'luminance' => [[[0.1, 0.6]]]]],
        ]));
        $layout = $user->getFieldLayout();
        $layout->setCardThumbStyle($style);
        Fields::saveLayout($layout);

        expect($this->elementHtml->elementCardAttributes($user)['cover-src'] ?? null)
            ->toBe($covered ? '/transforms/800x600.webp' : null);
    })->with([
        'cover' => ['cover', true],
        'normal' => ['normal', false],
    ]);

    it('keeps an asset’s normal card when its volume uses the normal thumb style', function () {
        new ControlPanelAssetTransformDriver()->register();
        useAssetTransformer('test');
        $asset = Asset::factory()->createElement(['filename' => 'photo.jpg', 'width' => 800, 'height' => 600]);
        $asset->analysis = new ImageAnalysis(colors: new ImageColors(grid: [['#3a6ea5']], luminance: [[[0.1, 0.6]]]));
        $asset->getFieldLayout()->setCardThumbStyle('normal');

        expect($this->elementHtml->elementCardAttributes($asset)['cover-src'] ?? null)->toBeNull();
    });

    it('covers asset cards with any image thumbnail, but not folder cards, when the volume uses the cover thumb style', function (string $filename, int $width, bool $isFolder, bool $covered) {
        new ControlPanelAssetTransformDriver()->register();
        useAssetTransformer('test');
        $asset = Asset::factory()->createElement(['filename' => $filename, 'width' => $width, 'height' => 600]);
        $asset->analysis = new ImageAnalysis(colors: new ImageColors(grid: [['#3a6ea580']], luminance: [[[0.1, 0.6]]]));
        $asset->isFolder = $isFolder;
        $asset->getFieldLayout()->setCardThumbStyle('cover');

        expect($this->elementHtml->elementCardAttributes($asset)['cover-src'] ?? null)
            ->toBe($covered ? '/transforms/800x600.webp' : null);
    })->with([
        'small transparent image' => ['logo.png', 200, false, true],
        'folder' => ['photo.jpg', 800, true, false],
    ]);

    it('lets ElementCardPartsResolving listeners change the cards of both card renderers', function () {
        $user = User::findOne(1);

        Event::listen(function (ElementCardPartsResolving $event) {
            $event->parts->attributes['class'][] = 'listener-class';
            $event->parts->contentHtml .= '<p>listener-content</p>';
        });

        $html = $this->elementHtml->elementCardHtml($user);
        $data = $this->elementHtml->elementCardData($user);

        expect($html)->toContain('listener-class')
            ->and($html)->toContain('<p>listener-content</p>')
            ->and($data['cardAttributes']['class'])->toContain('listener-class')
            ->and($data['cardContentHtml'])->toContain('<p>listener-content</p>');
    });

    it('gives listeners the same parts for both card renderers', function () {
        $user = User::findOne(1);
        $config = ['id' => 'card-fixed', 'selectable' => true];
        $parts = [];

        Event::listen(function (ElementCardPartsResolving $event) use (&$parts) {
            $parts[] = clone $event->parts;
        });

        $html = $this->elementHtml->elementCardHtml($user, $config);
        $this->elementHtml->elementCardData($user, $config);

        expect($parts)->toHaveCount(2)
            ->and($parts[0]->thumbHtml)->toContain('<svg')
            ->and($parts[1]->thumbHtml)->toContain('<svg')
            ->and([...get_object_vars($parts[1]), 'thumbHtml' => null])->toBe([...get_object_vars($parts[0]), 'thumbHtml' => null])
            ->and($parts[0]->attributes)->not->toHaveKey('selectable')
            ->and($html)->not->toContain('<craft-checkbox');
    });

    it('lets a selectable card draw its own labelled checkbox', function () {
        $user = User::findOne(1);

        expect($this->elementHtml->elementCardHtml($user, ['selectable' => true]))
            ->toContainTag('craft-card', [
                'selectable' => true,
                'select-label' => "Select {$user->getUiLabel()}",
            ])
            ->not->toContain('<craft-checkbox')
            ->and($this->elementHtml->elementCardHtml($user))
            ->not->toContain('selectable');
    });
});

describe('elementCardLabelHtml', function () {
    beforeEach(function () {
        $this->createPage = function (bool $enableVersioning, Site ...$otherSites): EntryElement {
            $blockType = EntryTypeModel::factory()->create(['handle' => 'block', 'hasTitleField' => true]);
            $blocksField = Field::factory()->create([
                'handle' => 'blocks',
                'type' => Matrix::class,
                'settings' => ['entryTypes' => [$blockType->id], 'enableVersioning' => $enableVersioning],
            ]);
            Fields::refreshFields();
            $pageType = EntryTypeModel::factory()->withField($blocksField)->create(['hasTitleField' => true]);
            EntryTypes::refreshEntryTypes();
            $section = Section::factory()->withEntryTypes($pageType)->withSites(...$otherSites)->create(['enableVersioning' => true]);

            $page = new EntryElement(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
            $page->setFieldValue('blocks', [
                'new1' => ['type' => 'block', 'title' => 'A'],
                'new2' => ['type' => 'block', 'title' => 'B'],
            ]);
            expect(Elements::saveElement($page))->toBeTrue();

            return $page;
        };

        $this->cardStatuses = fn (EntryElement $owner): array => EntryElement::find()
            ->ownerId($owner->id)
            ->revisions($owner->getIsRevision() ? null : false)
            ->drafts($owner->getIsDraft() ? null : false)
            ->status(null)
            ->orderBy('sortOrder')
            ->collect()
            ->mapWithKeys(fn (EntryElement $entry) => [
                $entry->title => preg_match('/<span class="sr-only">([^<]+)</', $this->elementHtml->elementCardLabelHtml($entry), $match)
                    ? $match[1]
                    : null,
            ])
            ->all();
    });

    it('marks the nested entries added or edited in an owner revision since its previous one', function (bool $enableVersioning) {
        $page = ($this->createPage)($enableVersioning);
        [$a, $b] = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => [$a->id, $b->id, 'new1'],
            'entries' => [
                $b->id => ['type' => 'block', 'title' => 'B edited'],
                'new1' => ['type' => 'block', 'title' => 'C'],
            ],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        [$firstRevision, $secondRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();

        expect(($this->cardStatuses)($firstRevision))->toBe([
            'A' => null,
            'B' => null,
        ])->and(($this->cardStatuses)($secondRevision))->toBe([
            'A' => null,
            'B edited' => 'This entry has been edited.',
            'C' => 'This is a new entry.',
        ]);
    })->with([
        'versioned nested entries' => true,
        'unversioned nested entries' => false,
    ]);

    it('marks the nested entries disabled for the site in an owner revision', function () {
        $otherSite = Site::factory()->create();
        Sites::refreshSites();
        $page = ($this->createPage)(true, $otherSite);
        [$a, $b] = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => [$a->id, $b->id],
            'entries' => [
                $b->id => ['type' => 'block', 'enabledForSite' => false],
            ],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        [, $secondRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();
        $secondRevisionB = EntryElement::find()->ownerId($secondRevision->id)->revisions(null)->status(null)->title('B')->one();

        // B is still enabled in the other site.
        expect($secondRevisionB->enabled)->toBeTrue()
            ->and($secondRevisionB->getEnabledForSite())->toBeFalse()
            ->and(($this->cardStatuses)($secondRevision))->toBe([
                'A' => null,
                'B' => 'This entry has been edited.',
            ]);
    });

    it('marks the nested entries whose native attributes changed in an owner revision', function () {
        $page = ($this->createPage)(true);
        [$a, $b] = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $b->postDate = $b->postDate->modify('-1 day');
        expect(Elements::saveElement($b))->toBeTrue();
        $page = EntryElement::find()->id($page->id)->one();
        $page->title = 'Page edited';
        expect(Elements::saveElement($page))->toBeTrue();

        [$firstRevision, $secondRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();
        $bRevisions = EntryElement::find()->revisions()->revisionOf($b->id)->status(null)->orderBy('id')->all();

        expect(collect($bRevisions)->map(fn (EntryElement $revision) => $revision->title)->unique()->all())->toBe(['B'])
            ->and(($this->cardStatuses)($secondRevision))->toBe([
                'A' => null,
                'B' => 'This entry has been edited.',
            ]);
    });

    it('doesn’t mark the nested entries in a restored owner revision whose stored status only went out of date', function () {
        app(GeneralConfig::class)->staticStatuses = true;
        $page = ($this->createPage)(true);
        [, $b] = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $b->expiryDate = now()->addMinutes(5);
        expect(Elements::saveElement($b))->toBeTrue();
        $page = EntryElement::find()->id($page->id)->one();
        $page->title = 'Page saved';
        expect(Elements::saveElement($page))->toBeTrue();

        travel(10)->minutes();

        [, $secondRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();
        app(Revisions::class)->revertToRevision($secondRevision, auth()->id());
        $restoredRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all()[2];
        $bStatuses = collect([$secondRevision, $restoredRevision])
            ->map(fn (EntryElement $owner) => EntryElement::find()->ownerId($owner->id)->revisions(null)->status(null)->title('B')->one()->getStatus())
            ->all();

        expect($bStatuses)->toBe([EntryElement::STATUS_LIVE, EntryElement::STATUS_EXPIRED])
            ->and(($this->cardStatuses)($restoredRevision))->toBe([
                'A' => null,
                'B' => null,
            ]);
    });

    it('doesn’t mark the nested entries whose stored fields only changed order', function () {
        $fields = collect(['first', 'second'])->map(fn (string $handle) => Field::factory()->create(['handle' => $handle, 'type' => PlainText::class]));
        $blockType = EntryTypeModel::factory()->withFieldLayout(FieldLayoutModel::factory()->withContentTab($fields->map(fn (Field $field) => new CustomField(config: ['fieldUid' => $field->uid]))->all()))->create(['handle' => 'twoFields', 'hasTitleField' => true]);
        $blocksField = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$blockType->id], 'enableVersioning' => true],
        ]);
        Fields::refreshFields();
        $pageType = EntryTypeModel::factory()->withField($blocksField)->create(['hasTitleField' => true]);
        EntryTypes::refreshEntryTypes();
        $section = Section::factory()->withEntryTypes($pageType)->create(['enableVersioning' => true]);

        $page = new EntryElement(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
        $page->setFieldValue('blocks', [
            'new1' => ['type' => 'twoFields', 'title' => 'A', 'fields' => ['first' => 'One', 'second' => 'Two']],
            'new2' => ['type' => 'twoFields', 'title' => 'B'],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();
        [$a, $b] = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => [$a->id, $b->id],
            'entries' => [$b->id => ['type' => 'twoFields', 'title' => 'B edited']],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        travel(1)->minutes();

        [$firstRevision, $secondRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();
        app(Revisions::class)->revertToRevision($firstRevision, auth()->id());
        $restoredRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all()[2];

        // As if the fields were reordered in the layout between the two revisions
        $secondRevisionAId = EntryElement::find()->ownerId($secondRevision->id)->revisions(null)->status(null)->title('A')->ids()[0];
        $content = DB::table(Table::ELEMENTS_SITES)->where('elementId', $secondRevisionAId)->value('content');
        $reordered = array_reverse(Json::decode($content), true);
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $secondRevisionAId)->update(['content' => Json::encode($reordered)]);

        expect(array_keys($reordered))->not->toBe(array_keys(Json::decode($content)))
            ->and(($this->cardStatuses)($restoredRevision))->toBe([
                'A' => null,
                'B' => 'This entry has been edited.',
            ]);
    });

    it('compares the nested entries in cards of different types whose fields share a handle', function () {
        $leafType = EntryTypeModel::factory()->create(['handle' => 'leaf', 'hasTitleField' => true]);
        $blockTypes = collect(['first', 'second'])->map(function (string $handle) use ($leafType) {
            $innerField = Field::factory()->create([
                'handle' => "{$handle}Inner",
                'type' => Matrix::class,
                'settings' => ['entryTypes' => [$leafType->id], 'enableVersioning' => true],
            ]);

            return EntryTypeModel::factory()
                ->withFieldLayout(FieldLayoutModel::factory()->withContentTab([new CustomField(config: ['fieldUid' => $innerField->uid, 'handle' => 'inner'])]))
                ->create(['handle' => $handle, 'hasTitleField' => true]);
        });
        $blocksField = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => $blockTypes->pluck('id')->all(), 'enableVersioning' => true],
        ]);
        Fields::refreshFields();
        $pageType = EntryTypeModel::factory()->withField($blocksField)->create(['hasTitleField' => true]);
        EntryTypes::refreshEntryTypes();
        $section = Section::factory()->withEntryTypes($pageType)->create(['enableVersioning' => true]);

        $page = new EntryElement(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
        $page->setFieldValue('blocks', collect(['A' => 'first', 'B' => 'first', 'C' => 'second'])->map(fn (string $type, string $title) => [
            'type' => $type, 'title' => $title, 'fields' => ['inner' => ['new1' => ['type' => 'leaf', 'title' => "$title leaf"]]],
        ])->values()->mapWithKeys(fn (array $block, int $i) => ["new$i" => $block])->all());
        expect(Elements::saveElement($page))->toBeTrue();
        $blocks = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => array_column($blocks, 'id'),
            'entries' => [$blocks[1]->id => ['type' => 'first', 'title' => 'B edited']],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        travel(1)->minutes();

        $firstRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->one();
        app(Revisions::class)->revertToRevision($firstRevision, auth()->id());
        [, $secondRevision, $restoredRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();

        // As if C's nested entry had a different title in the previous revision
        $secondRevisionC = EntryElement::find()->ownerId($secondRevision->id)->revisions(null)->status(null)->title('C')->one();
        $secondRevisionCLeaf = EntryElement::find()->ownerId($secondRevisionC->id)->revisions(null)->status(null)->one();
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $secondRevisionCLeaf->id)->update(['title' => 'C leaf edited']);

        expect(($this->cardStatuses)($restoredRevision))->toBe([
            'A' => null,
            'B' => 'This entry has been edited.',
            'C' => 'This entry has been edited.',
        ]);
    });

    it('compares the content blocks in a restored owner revision’s cards without a query per card', function () {
        $related = Entry::factory()->createElement(['title' => 'Related']);
        $relatedField = Field::factory()->create(['handle' => 'related', 'type' => EntriesField::class]);
        $leafType = EntryTypeModel::factory()->create(['handle' => 'leaf', 'hasTitleField' => true]);
        $innerField = Field::factory()->create([
            'handle' => 'inner',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$leafType->id], 'enableVersioning' => true],
        ]);
        Fields::refreshFields();
        $detailsField = Field::factory()->create([
            'handle' => 'details',
            'type' => ContentBlock::class,
            'settings' => [
                'fieldLayouts' => [
                    Str::uuid()->toString() => [
                        'tabs' => [[
                            'uid' => Str::uuid()->toString(),
                            'name' => 'Content',
                            'elements' => array_map(fn (Field $field) => [
                                'uid' => Str::uuid()->toString(),
                                'type' => CustomField::class,
                                'fieldUid' => $field->uid,
                            ], [$relatedField, $innerField]),
                        ]],
                    ],
                ],
            ],
        ]);
        Fields::refreshFields();
        $blockType = EntryTypeModel::factory()->withField($detailsField)->create(['handle' => 'block', 'hasTitleField' => true]);
        $blocksField = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$blockType->id], 'enableVersioning' => true],
        ]);
        Fields::refreshFields();
        $pageType = EntryTypeModel::factory()->withField($blocksField)->create(['hasTitleField' => true]);
        EntryTypes::refreshEntryTypes();
        $section = Section::factory()->withEntryTypes($pageType)->create(['enableVersioning' => true]);

        $page = new EntryElement(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
        $page->setFieldValue('blocks', collect(['A', 'B', 'C', 'D'])->mapWithKeys(fn (string $title, int $i) => [
            "new$i" => ['type' => 'block', 'title' => $title, 'fields' => ['details' => ['fields' => [
                'related' => [$related->id],
                'inner' => ['new1' => ['type' => 'leaf', 'title' => "$title leaf", 'enabled' => false]],
            ]]]],
        ])->all());
        expect(Elements::saveElement($page))->toBeTrue();
        $blocks = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => array_column($blocks, 'id'),
            'entries' => [$blocks[1]->id => ['type' => 'block', 'title' => 'B edited']],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        travel(1)->minutes();

        $firstRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->one();
        app(Revisions::class)->revertToRevision($firstRevision, auth()->id());
        [, $secondRevision, $restoredRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();

        // As if C's content block's disabled nested entry had a different title in the previous revision
        // (Cards load their content blocks together, as they do when they're rendered.)
        $secondRevisionC = collect(EntryElement::find()->ownerId($secondRevision->id)->revisions(null)->status(null)->all())->firstWhere('title', 'C');
        $secondRevisionCLeaf = $secondRevisionC->getFieldValue('details')->getFieldValue('inner')->status(null)->one();
        expect($secondRevisionCLeaf?->title)->toBe('C leaf');
        DB::table(Table::ELEMENTS_SITES)->where('elementId', $secondRevisionCLeaf->id)->update(['title' => 'C leaf edited']);

        // As if A's content block and its nested entry were still canonical rows in the previous revision, linked to it unchanged
        $secondRevisionA = collect(EntryElement::find()->ownerId($secondRevision->id)->revisions(null)->status(null)->all())->firstWhere('title', 'A');
        $secondRevisionABlock = $secondRevisionA->getFieldValue('details');
        $secondRevisionALeafId = $secondRevisionABlock->getFieldValue('inner')->status(null)->ids()[0];
        DB::table(Table::ELEMENTS)->whereIn('id', [$secondRevisionABlock->id, $secondRevisionALeafId])->update(['revisionId' => null]);

        $cards = EntryElement::find()->ownerId($restoredRevision->id)->revisions(null)->status(null)->orderBy('sortOrder')->all();
        $status = fn (EntryElement $card) => preg_match('/<span class="sr-only">([^<]+)</', $this->elementHtml->elementCardLabelHtml($card), $match) ? $match[1] : null;
        $firstStatus = $status($cards[0]);

        // The first card looks up what the revision's cards share.
        DB::enableQueryLog();
        $statuses = [$firstStatus, ...array_map($status, array_slice($cards, 1))];

        // A's canonical content block loads its own nested entries, so the revisions' content blocks load theirs
        // together on the next card: one query each for the map, the entries, and their stored content.
        expect($statuses)->toBe([null, 'This entry has been edited.', 'This entry has been edited.', null])
            ->and(DB::getQueryLog())->toHaveCount(3);

        // A card rendered on its own loads its nested elements with a query of its own, not eagerly.
        $alone = array_map(fn (EntryElement $card) => $status(EntryElement::find()->id($card->id)->ownerId($restoredRevision->id)->revisions(null)->status(null)->one()), $cards);
        expect($alone)->toBe([null, 'This entry has been edited.', 'This entry has been edited.', null]);
    });

    it('compares the nested entries in a restored owner revision’s cards without a query per card', function () {
        $related = Entry::factory()->createElement(['title' => 'Related']);
        $relatedField = Field::factory()->create(['handle' => 'related', 'type' => EntriesField::class]);
        $leafType = EntryTypeModel::factory()->withField($relatedField)->create(['handle' => 'leaf', 'hasTitleField' => true]);
        $innerField = Field::factory()->create([
            'handle' => 'inner',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$leafType->id], 'enableVersioning' => true],
        ]);
        $blockType = EntryTypeModel::factory()->withField($innerField)->create(['handle' => 'block', 'hasTitleField' => true]);
        $blocksField = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$blockType->id], 'enableVersioning' => true],
        ]);
        Fields::refreshFields();
        $pageType = EntryTypeModel::factory()->withField($blocksField)->create(['hasTitleField' => true]);
        EntryTypes::refreshEntryTypes();
        $section = Section::factory()->withEntryTypes($pageType)->create(['enableVersioning' => true]);

        $page = new EntryElement(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
        $page->setFieldValue('blocks', collect(['A', 'B', 'C', 'D'])->mapWithKeys(fn (string $title, int $i) => [
            "new$i" => ['type' => 'block', 'title' => $title, 'fields' => ['inner' => ['new1' => ['type' => 'leaf', 'title' => "$title leaf", 'fields' => ['related' => [$related->id]]]]]],
        ])->all());
        expect(Elements::saveElement($page))->toBeTrue();
        $blocks = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => array_column($blocks, 'id'),
            'entries' => [$blocks[1]->id => ['type' => 'block', 'title' => 'B edited']],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        travel(1)->minutes();

        $firstRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->one();
        app(Revisions::class)->revertToRevision($firstRevision, auth()->id());
        [, $secondRevision, $restoredRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();

        // As if C's nested entry had a different post date in the previous revision
        $secondRevisionC = EntryElement::find()->ownerId($secondRevision->id)->revisions(null)->status(null)->title('C')->one();
        $secondRevisionCLeaf = EntryElement::find()->ownerId($secondRevisionC->id)->revisions(null)->status(null)->one();
        DB::table(Table::ENTRIES)->where('id', $secondRevisionCLeaf->id)->update(['postDate' => $secondRevisionCLeaf->postDate->modify('-1 day')]);

        $cards = EntryElement::find()->ownerId($restoredRevision->id)->revisions(null)->status(null)->orderBy('sortOrder')->all();

        $status = fn (EntryElement $card) => preg_match('/<span class="sr-only">([^<]+)</', $this->elementHtml->elementCardLabelHtml($card), $match) ? $match[1] : null;
        $firstStatus = $status($cards[0]);

        // The first card looks up what the revision's cards share.
        DB::enableQueryLog();
        $statuses = [$firstStatus, ...array_map($status, array_slice($cards, 1))];

        expect($statuses)->toBe([null, 'This entry has been edited.', 'This entry has been edited.', null])
            ->and(DB::getQueryLog())->toBe([]);

        // Cards whose nested entries were eager-loaded explicitly hold them as collections.
        $eagerCards = EntryElement::find()->ownerId($restoredRevision->id)->revisions(null)->status(null)->orderBy('sortOrder')->with(['inner'])->all();
        expect(array_map($status, $eagerCards))->toBe([null, 'This entry has been edited.', 'This entry has been edited.', null]);

        // A card rendered on its own loads its nested elements with a query of its own, not eagerly.
        $alone = array_map(fn (EntryElement $card) => $status(EntryElement::find()->id($card->id)->ownerId($restoredRevision->id)->revisions(null)->status(null)->one()), $cards);
        expect($alone)->toBe([null, 'This entry has been edited.', 'This entry has been edited.', null]);
    });

    it('marks the nested entries whose disabled nested entries changed in an owner revision', function () {
        $leafType = EntryTypeModel::factory()->create(['handle' => 'leaf', 'hasTitleField' => true]);
        $innerField = Field::factory()->create([
            'handle' => 'inner',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$leafType->id], 'enableVersioning' => true],
        ]);
        $blockType = EntryTypeModel::factory()->withField($innerField)->create(['handle' => 'block', 'hasTitleField' => true]);
        $blocksField = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$blockType->id], 'enableVersioning' => true],
        ]);
        Fields::refreshFields();
        $pageType = EntryTypeModel::factory()->withField($blocksField)->create(['hasTitleField' => true]);
        EntryTypes::refreshEntryTypes();
        $section = Section::factory()->withEntryTypes($pageType)->create(['enableVersioning' => true]);

        $page = new EntryElement(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
        $page->setFieldValue('blocks', [
            'new1' => ['type' => 'block', 'title' => 'A'],
            'new2' => ['type' => 'block', 'title' => 'B', 'fields' => [
                'inner' => ['new1' => ['type' => 'leaf', 'title' => 'Hidden', 'enabled' => false]],
            ]],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();
        [$a, $b] = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();
        $hidden = EntryElement::find()->ownerId($b->id)->status(null)->one();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => [$a->id, $b->id],
            'entries' => [
                $b->id => ['type' => 'block', 'fields' => [
                    'inner' => [
                        'sortOrder' => [$hidden->id],
                        'entries' => [$hidden->id => ['type' => 'leaf', 'title' => 'Hidden edited', 'enabled' => false]],
                    ],
                ]],
            ],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        $secondRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all()[1];
        $secondRevisionB = EntryElement::find()->ownerId($secondRevision->id)->revisions(null)->status(null)->title('B')->one();

        expect(EntryElement::find()->ownerId($secondRevisionB->id)->revisions(null)->status(null)->one()?->title)->toBe('Hidden edited')
            ->and(($this->cardStatuses)($secondRevision))->toBe([
                'A' => null,
                'B' => 'This entry has been edited.',
            ]);
    });

    it('compares a restored owner revision’s nested entries without a query per card', function () {
        $related = Entry::factory()->createElement(['title' => 'Related']);
        $relatedField = Field::factory()->create(['handle' => 'related', 'type' => EntriesField::class]);
        $blockType = EntryTypeModel::factory()->withField($relatedField)->create(['handle' => 'relatedBlock', 'hasTitleField' => true]);
        $blocksField = Field::factory()->create([
            'handle' => 'blocks',
            'type' => Matrix::class,
            'settings' => ['entryTypes' => [$blockType->id], 'enableVersioning' => true],
        ]);
        Fields::refreshFields();
        $pageType = EntryTypeModel::factory()->withField($blocksField)->create(['hasTitleField' => true]);
        EntryTypes::refreshEntryTypes();
        $section = Section::factory()->withEntryTypes($pageType)->create(['enableVersioning' => true]);

        $page = new EntryElement(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
        $page->setFieldValue('blocks', collect(['A', 'B', 'C', 'D'])->mapWithKeys(fn (string $title, int $i) => [
            "new$i" => ['type' => 'relatedBlock', 'title' => $title, 'fields' => ['related' => [$related->id]]],
        ])->all());
        expect(Elements::saveElement($page))->toBeTrue();
        $blocks = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => array_column($blocks, 'id'),
            'entries' => [
                $blocks[1]->id => ['type' => 'relatedBlock', 'fields' => ['related' => []]],
            ],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        travel(1)->minutes();

        $firstRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->one();
        app(Revisions::class)->revertToRevision($firstRevision, auth()->id());
        $restoredRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all()[2];
        $cards = EntryElement::find()->ownerId($restoredRevision->id)->revisions(null)->status(null)->orderBy('sortOrder')->all();

        $status = fn (EntryElement $card) => preg_match('/<span class="sr-only">([^<]+)</', $this->elementHtml->elementCardLabelHtml($card), $match) ? $match[1] : null;
        $firstStatus = $status($cards[0]);

        // The first card looks up what the revision's cards share.
        DB::enableQueryLog();
        $statuses = [$firstStatus, ...array_map($status, array_slice($cards, 1))];

        expect($statuses)->toBe([null, 'This entry has been edited.', null, null])
            ->and(DB::getQueryLog())->toBe([]);
    });

    it('marks only the nested entries a restored owner revision changed', function (bool $enableVersioning) {
        $page = ($this->createPage)($enableVersioning);
        [$a, $b] = EntryElement::find()->ownerId($page->id)->orderBy('sortOrder')->all();

        travel(1)->minutes();

        $page->setFieldValue('blocks', [
            'sortOrder' => [$a->id, $b->id],
            'entries' => [
                $b->id => ['type' => 'block', 'title' => 'B edited'],
            ],
        ]);
        expect(Elements::saveElement($page))->toBeTrue();

        travel(1)->minutes();

        $firstRevision = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->one();
        app(Revisions::class)->revertToRevision($firstRevision, auth()->id());

        [, $secondRevision, $restoredRevision] = EntryElement::find()->revisionOf($page)->status(null)->orderBy('num')->all();
        $revisionIds = fn (EntryElement $owner): array => EntryElement::find()
            ->ownerId($owner->id)
            ->revisions(null)
            ->status(null)
            ->orderBy('sortOrder')
            ->ids();

        // Restoring saves a new revision of each nested entry, so A's has a new ID with the same content.
        expect(array_intersect($revisionIds($restoredRevision), $revisionIds($secondRevision)))->toBe([])
            ->and(($this->cardStatuses)($restoredRevision))->toBe([
                'A' => null,
                'B' => 'This entry has been edited.',
            ]);
    })->with([
        'versioned nested entries' => true,
        'unversioned nested entries' => false,
    ]);

    it('marks the nested entries added or edited in a draft', function () {
        $page = ($this->createPage)(true);
        $draft = app(Drafts::class)->createDraft($page, auth()->id());
        [$a, $b] = EntryElement::find()->ownerId($draft->id)->drafts(null)->orderBy('sortOrder')->all();

        $draft->setFieldValue('blocks', [
            'sortOrder' => [$a->id, $b->id, 'new1'],
            'entries' => [
                $b->id => ['type' => 'block', 'title' => 'B edited'],
                'new1' => ['type' => 'block', 'title' => 'C'],
            ],
        ]);
        expect(Elements::saveElement($draft))->toBeTrue();

        expect(($this->cardStatuses)($draft))->toBe([
            'A' => null,
            'B edited' => 'This entry has been edited.',
            'C' => 'This is a new entry.',
        ]);
    });
});

class ElementHtmlTestElement extends Element
{
    #[Override]
    public function canView(User $user): bool
    {
        return true;
    }

    protected function cpEditUrl(): ?string
    {
        return "custom-elements/$this->id";
    }
}
