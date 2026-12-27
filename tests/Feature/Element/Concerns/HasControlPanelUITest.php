<?php

declare(strict_types=1);

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Element\Enums\PropagationMethod;
use CraftCms\Cms\Element\Events\ElementActionMenuItemsResolving;
use CraftCms\Cms\Element\Events\ElementAltActionsResolving;
use CraftCms\Cms\Element\Events\ElementAttributeHtmlResolving;
use CraftCms\Cms\Element\Events\ElementHtmlAttributesResolving;
use CraftCms\Cms\Element\Events\ElementInlineAttributeInputHtmlResolving;
use CraftCms\Cms\Element\Events\ElementMetadataResolving;
use CraftCms\Cms\Element\Events\ElementSidebarHtmlResolving;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Events\EntryMetaFieldsResolving;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Matrix;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Http\Controllers\Elements\DeleteElementsController;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Section\Models\SectionSiteSettings;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Elements as ElementsFacade;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Ui\Controls\ElementSites;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\ActionMenu as UiActionMenu;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\postJson;

beforeEach(function () {
    // Create a test entry for each test
    $this->entry = EntryModel::factory()->create();

    // Load it from an ElementQuery so all data is properly set
    $this->entry = entryQuery()->id($this->entry->id)->one();

    actingAs(User::findOne());
});

describe('getCpEditUrl', function () {
    test('returns null when element has no id', function () {
        $entry = new Entry;

        expect($entry->getCpEditUrl())->toBeNull();
    });

    test('returns url when element has id and cpEditUrl is available', function () {
        $url = $this->entry->getCpEditUrl();

        expect($url)->toBeString()->toContain(Cms::config()->routing->cpTrigger);
    });
});

describe('getPostEditUrl', function () {
    test('returns url for entry elements', function () {
        $url = $this->entry->getPostEditUrl();

        expect($url)->toBeString()->toContain(Cms::config()->routing->cpTrigger);
    });
});

describe('getAltActions', function () {
    test('returns default alt actions for canonical element', function () {
        $altActions = $this->entry->getAltActions();

        expect($altActions)->toBeArray()->not->toBeEmpty();

        $labels = collect($altActions)->pluck('label');
        expect($labels)->toContain('Save and continue editing');
    });

    test('includes shortcut and retainScroll for continue editing action', function () {
        $altActions = $this->entry->getAltActions();

        $continueEditingAction = collect($altActions)
            ->firstWhere('label', 'Save and continue editing');

        expect($continueEditingAction)->toHaveKey('shortcut', true);
        expect($continueEditingAction)->toHaveKey('retainScroll', true);
        expect($continueEditingAction)->toHaveKey('redirect');
    });

    test('triggers ElementAltActionsResolving event', function () {
        $eventTriggered = false;
        $customAction = [
            'label' => 'Custom Action',
            'action' => 'custom/action',
        ];

        Event::listen(function (ElementAltActionsResolving $event) use (&$eventTriggered, $customAction) {
            $eventTriggered = true;
            $event->altActions[] = $customAction;
        });

        $altActions = $this->entry->getAltActions();

        expect($eventTriggered)->toBeTrue();
        expect($altActions)->toContain($customAction);
    });

    test('event can modify alt actions', function () {
        Event::listen(function (ElementAltActionsResolving $event) {
            $event->altActions = [
                [
                    'label' => 'Only Action',
                    'action' => 'test/action',
                ],
            ];
        });

        $altActions = $this->entry->getAltActions();

        expect($altActions)->toHaveCount(1);
        expect($altActions[0]['label'])->toBe('Only Action');
    });
});

describe('getActionMenuItems', function () {
    test('pending users with a password can be activated without offering an activation URL', function () {
        $account = UserModel::factory()->pending()->create(['active' => false]);
        $user = User::find()->id($account->id)->status(User::STATUS_PENDING)->one();

        foreach ([$user->getActionMenuItems(), $user->actionMenuDescriptors()] as $items) {
            expect(array_column($items, 'label'))->toContain('Activate account')->not->toContain('Copy activation URL…');
        }
    });

    test('includes destructive items with destructive flag', function () {
        $items = $this->entry->getActionMenuItems();

        $hasDestructiveItems = collect($items)
            ->contains(fn ($item) => ($item['destructive'] ?? false) === true);

        expect($items)->toBeArray();
        expect($hasDestructiveItems)->toBeTrue();
    });

    test('triggers ElementActionMenuItemsResolving event', function () {
        $eventTriggered = false;
        $customItem = [
            'id' => 'custom-action',
            'label' => 'Custom Menu Item',
            'icon' => 'wand',
        ];

        Event::listen(function (ElementActionMenuItemsResolving $event) use (&$eventTriggered, $customItem) {
            $eventTriggered = true;
            $event->items[] = $customItem;
        });

        $items = $this->entry->getActionMenuItems();

        expect($eventTriggered)->toBeTrue();
        expect($items)->toContain($customItem);
    });

    test('event can modify menu items', function () {
        Event::listen(function (ElementActionMenuItemsResolving $event) {
            $event->items = [
                [
                    'id' => 'only-item',
                    'label' => 'Only Item',
                ],
            ];
        });

        $items = $this->entry->getActionMenuItems();

        expect($items)->toHaveCount(1);
        expect($items[0]['label'])->toBe('Only Item');
    });

    test('deletes the entry from a provisional draft’s “Delete entry” item', function (string $menu) {
        $draft = app(Drafts::class)->createDraft($this->entry, auth()->id(), provisional: true);
        $behavior = match ($menu) {
            'editor' => collect($draft->actionMenuDescriptors())->firstWhere('label', 'Delete entry')['behavior'],
            'legacy' => collect($draft->getActionMenuItems())->firstWhere('label', 'Delete entry')['action']['detail']['behavior'],
        };

        expect($behavior['confirm'])->toBe('Are you sure you want to delete this entry?');

        // Building the menu resolves the current request, which the next one would reuse.
        app()->forgetScopedInstances();
        postJson(action([DeleteElementsController::class, 'destroy']), [
            'elementType' => $behavior['elementType'],
            'elementIds' => [$behavior['elementId']],
            'siteId' => $behavior['siteId'],
        ])->assertOk();

        expect(Entry::find()->id($this->entry->id)->status(null)->exists())->toBeFalse();
    })->with(['editor', 'legacy']);

    test('only offers deleting a provisional draft for a site when the canonical entry exists in another site', function () {
        $primarySiteId = Sites::getPrimarySite()->id;
        $secondarySite = Site::factory()->create();
        $section = Section::factory()
            ->withSites($secondarySite)
            ->withEntryTypes($entryType = EntryType::factory()->create())
            ->create(['propagationMethod' => PropagationMethod::Custom]);
        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $draft = app(Drafts::class)->createDraft($entry, auth()->id(), provisional: true);
        $draft->setEnabledForSite([$primarySiteId => true, $secondarySite->id => true]);
        expect(ElementsFacade::saveElement($draft))->toBeTrue();

        $offersDeleteForSite = function (int $siteId) use ($draft): array {
            $siteDraft = Entry::find()->id($draft->id)->drafts()->provisionalDrafts()->siteId($siteId)->status(null)->one();
            $label = 'Delete entry for this site';

            return [
                collect($siteDraft->getActionMenuItems())->pluck('label')->contains($label),
                collect($siteDraft->actionMenuDescriptors())->pluck('label')->contains($label),
            ];
        };

        // Deleting the draft for the original site would delete the canonical entry for its only site
        expect($offersDeleteForSite($primarySiteId))->toBe([false, false])
            ->and($offersDeleteForSite($secondarySite->id))->toBe([true, true]);

        // Once the canonical entry exists in both sites, it can be deleted for the original site too
        $entry->setEnabledForSite([$primarySiteId => true, $secondarySite->id => true]);
        expect(ElementsFacade::saveElement($entry))->toBeTrue()
            ->and($offersDeleteForSite($primarySiteId))->toBe([true, true]);
    });
});

describe('getHtmlAttributes', function () {
    test('returns array with data attributes', function () {
        $attributes = $this->entry->getHtmlAttributes('index');

        expect($attributes)->toBeArray()->toHaveKey('data');
    });

    test('includes disallow-status data attribute', function () {
        $attributes = $this->entry->getHtmlAttributes('index');

        expect($attributes['data'])->toHaveKey('disallow-status');
    });

    test('triggers ElementHtmlAttributesResolving event', function () {
        $eventTriggered = false;
        $customAttribute = 'custom-value';

        Event::listen(function (ElementHtmlAttributesResolving $event) use (&$eventTriggered, $customAttribute) {
            $eventTriggered = true;
            $event->htmlAttributes['data']['custom'] = $customAttribute;
        });

        $attributes = $this->entry->getHtmlAttributes('index');

        expect($eventTriggered)->toBeTrue();
        expect($attributes['data']['custom'])->toBe($customAttribute);
    });

    test('event can modify html attributes', function () {
        Event::listen(function (ElementHtmlAttributesResolving $event) {
            $event->htmlAttributes = [
                'class' => 'custom-class',
                'data' => [
                    'test' => 'value',
                ],
            ];
        });

        $attributes = $this->entry->getHtmlAttributes('index');

        expect($attributes)->toHaveKey('class', 'custom-class');
        expect($attributes['data'])->toHaveKey('test', 'value');
    });
});

describe('getAttributeHtml', function () {
    test('returns string for valid attribute', function () {
        $html = $this->entry->getAttributeHtml('title');

        expect($html)->toBeString();
    });

    test('triggers ElementAttributeHtmlResolving event', function () {
        $eventTriggered = false;
        $customHtml = '<span class="custom">Custom HTML</span>';

        Event::listen(function (ElementAttributeHtmlResolving $event) use (&$eventTriggered, $customHtml) {
            $eventTriggered = true;
            if ($event->attribute === 'title') {
                $event->html = $customHtml;
            }
        });

        $html = $this->entry->getAttributeHtml('title');

        expect($eventTriggered)->toBeTrue();
        expect((string) $html)->toBe($customHtml);
    });

    test('event receives correct attribute name', function () {
        $capturedAttribute = null;

        Event::listen(function (ElementAttributeHtmlResolving $event) use (&$capturedAttribute) {
            $capturedAttribute = $event->attribute;
        });

        $this->entry->getAttributeHtml('slug');

        expect($capturedAttribute)->toBe('slug');
    });
});

describe('getInlineAttributeInputHtml', function () {
    test('returns string for valid attribute', function () {
        $html = $this->entry->getInlineAttributeInputHtml('title');

        expect($html)->toBeString();
    });

    test('triggers ElementInlineAttributeInputHtmlResolving event', function () {
        $eventTriggered = false;
        $customHtml = '<input type="text" value="Custom">';

        Event::listen(function (ElementInlineAttributeInputHtmlResolving $event) use (&$eventTriggered, $customHtml) {
            $eventTriggered = true;
            if ($event->attribute === 'title') {
                $event->html = $customHtml;
            }
        });

        $html = $this->entry->getInlineAttributeInputHtml('title');

        expect($eventTriggered)->toBeTrue();
        expect((string) $html)->toBe($customHtml);
    });

    test('event receives correct attribute name', function () {
        $capturedAttribute = null;

        Event::listen(function (ElementInlineAttributeInputHtmlResolving $event) use (&$capturedAttribute) {
            $capturedAttribute = $event->attribute;
        });

        $this->entry->getInlineAttributeInputHtml('slug');

        expect($capturedAttribute)->toBe('slug');
    });
});

describe('getSidebarHtml', function () {
    test('returns string for static mode', function () {
        $html = $this->entry->getSidebarHtml(true);

        expect($html)->toBeString();
    });

    test('returns string for non-static mode', function () {
        $html = $this->entry->getSidebarHtml(false);

        expect($html)->toBeString();
    });

    test('triggers ElementSidebarHtmlResolving event', function () {
        $eventTriggered = false;
        $customHtml = '<div class="custom-sidebar">Custom</div>';

        Event::listen(function (ElementSidebarHtmlResolving $event) use (&$eventTriggered, $customHtml) {
            $eventTriggered = true;
            $event->html = $customHtml;
        });

        $html = $this->entry->getSidebarHtml(false);

        expect($eventTriggered)->toBeTrue();
        expect((string) $html)->toBe($customHtml);
    });

    test('shows a Status pane on single-site installs', function () {
        $html = (string) $this->entry->getSidebarHtml(false);

        expect($html)->not->toContain('element-sites-pane')
            ->toContain('name="enabled"');
    });

    test('shows a Sites pane with per-site statuses for multi-site entries', function () {
        $section = $this->entry->getSection();
        $sites = Site::factory()->count(2)->create();
        Sites::refreshSites();

        foreach ($sites as $site) {
            SectionSiteSettings::factory()->create([
                'sectionId' => $section->id,
                'siteId' => $site->id,
                'hasUrls' => true,
            ]);
        }
        Sections::refreshSections();

        $entry = entryQuery()->id($this->entry->id)->one();
        $html = (string) $entry->getSidebarHtml(false);

        expect($html)->toContain('element-sites-pane')
            ->toContain("site-{$entry->siteId}-field sel")
            ->toContain("name=\"enabledForSite[{$entry->siteId}]\"")
            ->toContain("name=\"enabledForSite[{$sites[1]->id}]\"")
            ->toContain("site-{$sites[0]->id}-field lightswitch-field\"")
            ->toContain("site={$sites[0]->handle}")
            ->toContain('<span class="sr-only">, selected</span>')
            // 10 or fewer sites shouldn’t be within a disclosure
            ->not->toContain('element-sites-toggle');
    });

    test('offers enabling or disabling a multi-site entry for all of its sites', function (array $statuses, bool $enableDisabled, bool $disableDisabled) {
        $primarySiteId = Sites::getPrimarySite()->id;
        $secondarySite = Site::factory()->create();
        $section = Section::factory()
            ->withSites($secondarySite)
            ->withEntryTypes($entryType = EntryType::factory()->create())
            ->create();
        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();
        $entry->setEnabledForSite([$primarySiteId => $statuses[0], $secondarySite->id => $statuses[1]]);
        expect(ElementsFacade::saveElement($entry))->toBeTrue();

        $entry = Entry::find()->id($entry->id)->status(null)->one();
        $html = (string) $entry->getSidebarHtml(false);
        $actionTag = function (string $statuses) use ($html): string {
            preg_match("/<craft-action-item [^>]*data-site-statuses=\"$statuses\"[^>]*>([^<]*)</", $html, $match);

            return $match[0] ?? '';
        };

        expect($html)->toContain('<div class="element-sites-status-actions">')
            ->and($actionTag('on'))->toContain('Enable for all sites')
            ->and($actionTag('off'))->toContain('Disable for all sites')
            ->and((bool) preg_match('/\sdisabled[\s>]/', $actionTag('on')))->toBe($enableDisabled)
            ->and((bool) preg_match('/\sdisabled[\s>]/', $actionTag('off')))->toBe($disableDisabled)
            ->and(sitesStatusActions($entry))->toBe([
                'Enable for all sites' => ['disabled' => $enableDisabled, 'hidden' => false],
                'Disable for all sites' => ['disabled' => $disableDisabled, 'hidden' => false],
            ]);
    })->with([
        'all enabled' => [[true, true], true, false],
        'some enabled' => [[true, false], false, false],
        'all disabled' => [[false, false], false, true],
    ]);

    test('hides the enable/disable for all sites actions until an entry has multiple sites', function () {
        $secondarySite = Site::factory()->create();
        $section = Section::factory()
            ->withSites($secondarySite)
            ->withEntryTypes($entryType = EntryType::factory()->create())
            ->create(['propagationMethod' => PropagationMethod::Custom]);
        $entry = EntryModel::factory()
            ->forSection($section)
            ->forEntryType($entryType)
            ->createElement();

        // The entry can be added to the other site, but it's only saved in one
        $html = (string) $entry->getSidebarHtml(false);

        expect($html)->toContain('element-sites-pane')
            ->toContain('<div class="element-sites-status-actions hidden">')
            ->toContain('data-site-statuses="on"')
            ->and(sitesStatusActions($entry))->toBe([
                'Enable for all sites' => ['disabled' => true, 'hidden' => true],
                'Disable for all sites' => ['disabled' => false, 'hidden' => true],
            ]);
    });

    test('event can append to existing html', function () {
        Event::listen(function (ElementSidebarHtmlResolving $event) {
            $event->html .= '<div class="appended">Appended</div>';
        });

        $html = $this->entry->getSidebarHtml(false);

        expect((string) $html)->toContain('Appended');
    });

    test('renders the meta fields that EntryMetaFieldsResolving listeners leave', function () {
        Event::listen(function (EntryMetaFieldsResolving $event) {
            unset($event->fields['postDate']);
            $event->fields['subtitle'] = UiField::make('Subtitle')->control(Text::make('subtitle'));
        });

        $html = (string) $this->entry->getSidebarHtml(false);

        expect($html)->toContain('name="slug"')
            ->toContain('name="subtitle"')
            ->not->toContain('name="postDate[date]"');
    });

    test('shows Post Date and Expiry Date per the entry type', function (string $context, bool $showPostDate, bool $showExpiryDate) {
        $entryType = EntryType::factory()->create([
            'handle' => 'block',
            'showPostDateField' => $showPostDate,
            'showExpiryDateField' => $showExpiryDate,
        ]);

        if ($context === 'single') {
            $section = Section::factory()->withEntryTypes($entryType)->create(['type' => SectionType::Single]);
            $entry = EntryModel::factory()->forSection($section)->forEntryType($entryType)->createElement();
        } else {
            $blocksField = Field::factory()->create([
                'handle' => 'blocks',
                'type' => Matrix::class,
                'settings' => ['entryTypes' => [$entryType->id]],
            ]);
            Fields::refreshFields();
            $pageType = EntryType::factory()->withField($blocksField)->create();
            EntryTypes::refreshEntryTypes();
            $section = Section::factory()->withEntryTypes($pageType)->create();

            $page = new Entry(['sectionId' => $section->id, 'typeId' => $pageType->id, 'title' => 'Page']);
            $page->setFieldValue('blocks', ['new1' => ['type' => 'block', 'title' => 'Block']]);
            expect(ElementsFacade::saveElement($page))->toBeTrue();
            $entry = Entry::find()->ownerId($page->id)->one();
        }

        $html = (string) $entry->getSidebarHtml(false);
        $paths = collect($entry->sidebarUi()->nodes())
            ->map(fn ($node) => $node instanceof UiField ? $node->getControl()?->path() : null)
            ->all();

        expect(str_contains($html, 'name="postDate[date]"'))->toBe($showPostDate)
            ->and(str_contains($html, 'name="expiryDate[date]"'))->toBe($showExpiryDate)
            ->and(in_array('postDate', $paths, true))->toBe($showPostDate)
            ->and(in_array('expiryDate', $paths, true))->toBe($showExpiryDate);
    })->with(['nested', 'single'])->with([
        'post date only' => [true, false],
        'expiry date only' => [false, true],
    ]);
});

describe('getMetadata', function () {
    test('returns array of metadata', function () {
        $metadata = $this->entry->getMetadata();

        expect($metadata)->toBeArray()->not->toBeEmpty();
    });

    test('includes ID in metadata', function () {
        $metadata = $this->entry->getMetadata();

        expect($metadata)->toHaveKey('ID');
    });

    test('includes Status in metadata when element has statuses', function () {
        $metadata = $this->entry->getMetadata();

        expect($metadata)->toHaveKey('Status');
    });

    test('includes Created at timestamp', function () {
        $metadata = $this->entry->getMetadata();

        expect($metadata)->toHaveKey('Created at');
    });

    test('includes Updated at timestamp', function () {
        $metadata = $this->entry->getMetadata();

        expect($metadata)->toHaveKey('Updated at');
    });

    test('marks Created at and Updated at with the formatting locale’s language', function () {
        Cms::config()->timezone('UTC');
        $this->entry->dateCreated = Date::parse('2026-11-09 14:05:00', 'UTC');
        $this->entry->dateUpdated = Date::parse('2026-11-10 09:30:00', 'UTC');

        $metadata = I18N::withLocale('en-US', 'el-GR', fn () => $this->entry->getMetadata());

        expect($metadata['Created at'])->toBe("<span lang=\"el-GR\">9/11/2026, 2:05\u{202F}μ.μ.</span> UTC")
            ->and($metadata['Updated at'])->toBe("<span lang=\"el-GR\">10/11/2026, 9:30\u{202F}π.μ.</span> UTC");
    });

    test('triggers ElementMetadataResolving event', function () {
        $eventTriggered = false;

        Event::listen(function (ElementMetadataResolving $event) use (&$eventTriggered) {
            $eventTriggered = true;
            $event->metadata['Custom'] = 'Custom Value';
        });

        $metadata = $this->entry->getMetadata();

        expect($eventTriggered)->toBeTrue();
        expect($metadata)->toHaveKey('Custom');
        expect($metadata['Custom'])->toBe('Custom Value');
    });

    test('event can modify existing metadata', function () {
        Event::listen(function (ElementMetadataResolving $event) {
            $event->metadata = [
                'Only Key' => 'Only Value',
            ];
        });

        $metadata = $this->entry->getMetadata();

        expect($metadata)->toHaveKey('Only Key');
        expect($metadata)->toHaveKey('ID'); // Should still have merged defaults
        expect($metadata)->toHaveKey('Status');
    });

    test('metadata values can be callables', function () {
        $metadata = $this->entry->getMetadata();

        // Status is defined as a callable
        expect($metadata['Status'])->toBeCallable();

        // When called, it should return something
        $statusValue = call_user_func($metadata['Status']);
        expect($statusValue)->not->toBeNull();
    });

    test('callable metadata can return false to omit', function () {
        Event::listen(function (ElementMetadataResolving $event) {
            $event->metadata['Hidden'] = fn () => false;
        });

        $metadata = $this->entry->getMetadata();

        expect($metadata)->toHaveKey('Hidden');

        // The callable returns false, which indicates it should be omitted when rendered
        $hiddenValue = call_user_func($metadata['Hidden']);
        expect($hiddenValue)->toBeFalse();
    });
});

describe('getCrumbs', function () {
    test('leads from the entries index to the entry’s section', function () {
        $section = $this->entry->getSection();

        $crumbs = array_map(
            fn (ActionItem $crumb) => [$crumb->label, $crumb->href],
            $this->entry->getCrumbs(),
        );

        expect($crumbs)->toBe([
            ['Entries', Url::cpUrl('content/entries')],
            [$section->name, Url::cpUrl("content/entries/{$section->handle}")],
        ]);
    });
});

describe('getUiLabel and setUiLabel', function () {
    test('returns string representation by default', function () {
        expect($this->entry->getUiLabel())->toBeString();
    });

    test('returns custom label when set', function () {
        $customLabel = 'Custom UI Label';
        $this->entry->setUiLabel($customLabel);

        expect($this->entry->getUiLabel())->toBe($customLabel);
    });

    test('setting null reverts to default', function () {
        $this->entry->setUiLabel('Custom');
        $this->entry->setUiLabel(null);

        expect($this->entry->getUiLabel())->toBe($this->entry->title);
    });
});

describe('getUiLabelPath and setUiLabelPath', function () {
    test('returns empty array by default', function () {
        expect($this->entry->getUiLabelPath())->toBe([]);
    });

    test('returns custom path when set', function () {
        $path = ['Section', 'Category'];
        $this->entry->setUiLabelPath($path);

        expect($this->entry->getUiLabelPath())->toBe($path);
    });
});

describe('getChipLabelHtml', function () {
    test('returns encoded UI label', function () {
        $html = $this->entry->getChipLabelHtml();

        expect((string) $html)->toBeString()->not->toBeEmpty();
    });

    test('encodes HTML entities', function () {
        $this->entry->setUiLabel('<script>alert("xss")</script>');

        $html = $this->entry->getChipLabelHtml();

        expect((string) $html)->not->toContain('<script>');
        expect((string) $html)->toContain('&lt;script&gt;');
    });
});

describe('showStatusIndicator', function () {
    test('returns true for elements with statuses', function () {
        expect($this->entry->showStatusIndicator())->toBeTrue();
    });
});

describe('getCardTitle', function () {
    test('returns string for entries', function () {
        expect($this->entry->getCardTitle())->toBeString();
    });
});

describe('getCardBodyHtml', function () {
    test('returns string', function () {
        expect($this->entry->getCardBodyHtml())->toBeString();
    });
});

describe('getRef', function () {
    test('returns reference string', function () {
        expect($this->entry->getRef())->toBeString();
    });
});

describe('createAnother', function () {
    test('returns new element instance for entries', function () {
        $newElement = $this->entry->createAnother();

        expect($newElement)->toBeInstanceOf(Entry::class);
        expect($newElement->id)->toBeNull();
    });
});

/**
 * The “Enable/Disable for all sites” items in the sidebar UI's Sites field menu.
 *
 * @return array<string, array{disabled: bool, hidden: bool}>
 */
function sitesStatusActions(Entry $entry): array
{
    $sitesField = collect($entry->sidebarUi()->nodes())
        ->first(fn ($node) => $node instanceof UiField && $node->getControl() instanceof ElementSites);
    $menu = collect($sitesField?->children() ?? [])->first(fn ($node) => $node instanceof UiActionMenu);

    return collect($menu?->props()['items'] ?? [])
        ->filter(fn (array $item) => ($item['action']['name'] ?? null) === 'craft:set-element-site-statuses')
        ->mapWithKeys(fn (array $item) => [$item['label'] => [
            'disabled' => (bool) ($item['disabled'] ?? false),
            'hidden' => (bool) ($item['hidden'] ?? false),
        ]])
        ->all();
}
