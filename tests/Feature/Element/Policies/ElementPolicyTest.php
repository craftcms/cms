<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\Events\ElementAuthorizing;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Policies\ElementPolicy;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Elements\ContentBlock;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->policy = app(ElementPolicy::class);
});

it('is registered with the gate', function (): void {
    expect(Gate::getPolicyFor(createElementPolicyElement()))->toBeInstanceOf(ElementPolicy::class);
});

it('returns null from before for non-elements', function (): void {
    $user = UserModel::factory()->create();

    $result = $this->policy->before($user, 'view', 'not-an-element');

    expect($result)->toBeNull();
});

it('delegates unpublished save canonical checks to a cloned save check', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();
    $element->draftId = 100;

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event) use ($element): void {
        expect($event->ability)->toBe('save')
            ->and($event->element)->not->toBe($element)
            ->and($event->element->draftId)->toBeNull();

        $event->authorize();
    });

    $result = $this->policy->saveCanonical($user, $element);

    expect($result)->toBeTrue()
        ->and($element->draftId)->toBe(100);
});

it('delegates published save canonical checks to the canonical element', function (): void {
    $user = UserModel::factory()->create();
    $canonical = createElementPolicyElement();
    $element = createElementPolicyElement(canonical: $canonical);

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event) use ($canonical): void {
        expect($event->ability)->toBe('save')
            ->and($event->element)->toBe($canonical);

        $event->authorize();
    });

    $result = $this->policy->saveCanonical($user, $element);

    expect($result)->toBeTrue();
});

it('allows gate save canonical checks for unpublished drafts when save is authorized', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();
    $element->draftId = 100;

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event) use ($element): void {
        if ($event->ability !== 'save') {
            return;
        }

        expect($event->element)->not->toBe($element)
            ->and($event->element->draftId)->toBeNull();

        $event->authorize();
    });

    expect(Gate::forUser($user)->check('saveCanonical', $element))->toBeTrue();
});

it('denies gate save canonical checks when the delegated save check is denied', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();
    $element->draftId = 100;

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event): void {
        if ($event->ability === 'save') {
            $event->deny();
        }
    });

    expect(Gate::forUser($user)->check('saveCanonical', $element))->toBeFalse();
});

it('returns false for view when the site does not exist', function (): void {
    $user = UserModel::factory()->create();
    Site::factory()->create();
    Sites::refreshSites();
    $element = createElementPolicyElement(siteId: 999999);

    $result = $this->policy->before($user, 'view', $element);

    expect($result)->toBeFalse();
});

it('bypasses site authorization in single-site installations', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement(siteId: Site::query()->sole()->id);

    $result = $this->policy->before($user, 'view', $element);

    expect($result)->toBeNull();
});

it('returns false for changes when the user cannot edit the site', function (string $ability): void {
    $user = UserModel::factory()->create();
    $site = Site::factory()->create();
    Sites::refreshSites();
    $element = createElementPolicyElement(siteId: $site->id);

    $result = $this->policy->before($user, $ability, $element);

    expect($result)->toBeFalse();
})->with(['save', 'duplicate', 'duplicateAsDraft']);

it('continues save checks when the user can edit the site', function (): void {
    $site = Site::factory()->create();
    Sites::refreshSites();
    $user = UserModel::factory()->withPermissions(["editSite:$site->uid"])->create();
    $element = createElementPolicyElement(siteId: $site->id);

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event) use ($element): void {
        expect($event->ability)->toBe('save')
            ->and($event->element)->toBe($element);

        $event->authorize();
    });

    $result = $this->policy->before($user, 'save', $element);

    expect($result)->toBeTrue();
});

it('bypasses site authorization for other abilities', function (): void {
    $user = UserModel::factory()->create();
    $site = Site::factory()->create();
    $element = createElementPolicyElement(siteId: $site->id);

    $result = $this->policy->before($user, 'delete', $element);

    expect($result)->toBeNull();
});

it('falls through when nested elements do not have a container field', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyNestedElement();

    $result = $this->policy->before($user, 'view', $element);

    expect($result)->toBeNull();
});

it('delegates nested view checks to the field', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(view: true);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'view', $element);

    expect($result)->toBeTrue();
});

it('delegates nested copy checks to the field view check', function (bool $view): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(view: $view);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'copy', $element);

    expect($result)->toBe($view);
})->with([true, false]);

it('returns false when nested save is denied by the field', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(save: false);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'save', $element);

    expect($result)->toBeFalse();
});

it('delegates nested save checks to the field for element types without drafts', function (): void {
    $user = UserModel::factory()->create();
    $element = new class extends ContentBlock
    {
        public ?ElementContainerFieldInterface $mockField = null;

        public static function hasDrafts(): bool
        {
            return false;
        }

        public function getField(): ?ElementContainerFieldInterface
        {
            return $this->mockField;
        }
    };
    $element->siteId = null;
    $element->mockField = createElementPolicyField(save: false);

    $result = $this->policy->before($user, 'save', $element);

    expect($result)->toBeFalse();
});

it('returns null when nested save authorization is unresolved', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField();
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'save', $element);

    expect($result)->toBeNull();
});

it('allows nested save when the field allows it without a layout element', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(save: true);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'save', $element);

    expect($result)->toBeTrue();
});

it('returns false for nested save when the field layout element exists but there is no owner', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(save: true);
    $field->layoutElement = createElementPolicyLayoutElement(editable: true);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'save', $element);

    expect($result)->toBeFalse();
});

it('returns the layout element editability for nested save when an owner exists', function (bool $editable, bool $expected): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(save: true);
    $field->layoutElement = createElementPolicyLayoutElement(editable: $editable);
    $element = createElementPolicyNestedElement(
        field: $field,
        owner: createElementPolicyElement(),
    );

    $result = $this->policy->before($user, 'save', $element);

    expect($result)->toBe($expected);
})->with([
    'editable owner field' => [true, true],
    'non-editable owner field' => [false, false],
]);

it('delegates nested delete checks to the field', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(delete: true);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'delete', $element);

    expect($result)->toBeTrue();
});

it('delegates nested duplicate checks to the field', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(duplicate: true);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'duplicate', $element);

    expect($result)->toBeTrue();
});

it('delegates nested duplicate as draft checks to the field', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(duplicate: true);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'duplicateAsDraft', $element);

    expect($result)->toBeTrue();
});

it('delegates nested delete for site checks to the field', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField(deleteForSite: true);
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'deleteForSite', $element);

    expect($result)->toBeTrue();
});

it('falls through to the authorizing event for nested abilities without field delegation', function (): void {
    $user = UserModel::factory()->create();
    $field = createElementPolicyField();
    $element = createElementPolicyNestedElement(field: $field);

    $result = $this->policy->before($user, 'createDrafts', $element);

    expect($result)->toBeNull();
});

it('returns the authorizing event default authorization', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();

    $result = $this->policy->before($user, 'view', $element);

    expect($result)->toBeNull();
});

it('allows authorizing event listeners to authorize an element', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event): void {
        $event->authorize();
    });

    $result = $this->policy->before($user, 'view', $element);

    expect($result)->toBeTrue();
});

it('allows authorizing event listeners to deny an element', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();

    Event::listen(ElementAuthorizing::class, function (ElementAuthorizing $event): void {
        $event->deny();
    });

    $result = $this->policy->before($user, 'view', $element);

    expect($result)->toBeFalse();
});

it('returns false for built-in abilities via __call', function (string $ability): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();

    $result = $this->policy->{$ability}($user, $element);

    expect($result)->toBeFalse();
})->with([
    'view',
    'save',
    'delete',
    'duplicate',
    'copy',
    'createDrafts',
    'deleteForSite',
    'duplicateAsDraft',
]);

it('throws for unsupported methods via __call', function (): void {
    $user = UserModel::factory()->create();
    $element = createElementPolicyElement();

    $this->policy->unsupportedAbility($user, $element);
})->throws(BadMethodCallException::class, 'Method unsupportedAbility does not exist.');

function createElementPolicyElement(?int $siteId = null, ?ElementInterface $canonical = null): Element
{
    $element = new class extends Element
    {
        public ?ElementInterface $canonicalResult = null;

        public static function isLocalized(): bool
        {
            return true;
        }

        public function getCanonical(bool $anySite = false): ElementInterface
        {
            return $this->canonicalResult ?? parent::getCanonical($anySite);
        }
    };

    $element->siteId = $siteId;
    $element->canonicalResult = $canonical;

    return $element;
}

function createElementPolicyNestedElement(
    ?ElementContainerFieldInterface $field = null,
    ?ElementInterface $owner = null,
): ContentBlock {
    $element = new class extends ContentBlock
    {
        public ?ElementContainerFieldInterface $mockField = null;

        public ?ElementInterface $mockOwner = null;

        public function getField(): ?ElementContainerFieldInterface
        {
            return $this->mockField;
        }

        public function getOwner(): ?ElementInterface
        {
            return $this->mockOwner;
        }
    };

    $element->siteId = null;
    $element->mockField = $field;
    $element->mockOwner = $owner;

    return $element;
}

function createElementPolicyField(
    ?bool $view = null,
    ?bool $save = null,
    ?bool $delete = null,
    ?bool $duplicate = null,
    ?bool $deleteForSite = null,
): ElementContainerFieldInterface {
    $field = new class extends Field implements ElementContainerFieldInterface
    {
        public ?bool $viewResult = null;

        public ?bool $saveResult = null;

        public ?bool $deleteResult = null;

        public ?bool $duplicateResult = null;

        public ?bool $deleteForSiteResult = null;

        public static function displayName(): string
        {
            return 'Test Field';
        }

        public static function icon(): string
        {
            return 'circle';
        }

        public static function supportedTranslationMethods(): array
        {
            return [];
        }

        public static function phpType(): string
        {
            return 'mixed';
        }

        public static function dbType(): array|string|null
        {
            return null;
        }

        public function getFieldLayoutProviders(): array
        {
            return [];
        }

        public function getUriFormatForElement(NestedElementInterface $element): ?string
        {
            return null;
        }

        public function getRouteForElement(NestedElementInterface $element): mixed
        {
            return null;
        }

        public function getSupportedSitesForElement(NestedElementInterface $element): array
        {
            return [];
        }

        public function canViewElement(NestedElementInterface $element, User $user): ?bool
        {
            return $this->viewResult;
        }

        public function canSaveElement(NestedElementInterface $element, User $user): ?bool
        {
            return $this->saveResult;
        }

        public function canDeleteElement(NestedElementInterface $element, User $user): ?bool
        {
            return $this->deleteResult;
        }

        public function canDuplicateElement(NestedElementInterface $element, User $user): ?bool
        {
            return $this->duplicateResult;
        }

        public function canDeleteElementForSite(NestedElementInterface $element, User $user): ?bool
        {
            return $this->deleteForSiteResult;
        }
    };

    $field->viewResult = $view;
    $field->saveResult = $save;
    $field->deleteResult = $delete;
    $field->duplicateResult = $duplicate;
    $field->deleteForSiteResult = $deleteForSite;

    return $field;
}

function createElementPolicyLayoutElement(bool $editable): CustomField
{
    $layoutElement = new class extends CustomField
    {
        public bool $editableResult = false;

        public function editable(?ElementInterface $element): bool
        {
            return $this->editableResult;
        }
    };

    $layoutElement->editableResult = $editable;

    return $layoutElement;
}
