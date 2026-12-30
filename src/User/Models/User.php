<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Models;

use CraftCms\Cms\Asset\Models\Asset;
use CraftCms\Cms\Auth\Concerns\ConfirmsPasswords;
use CraftCms\Cms\Database\Factories\UserFactory;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Element\Models\Element;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Site\Models\Site;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Concerns\CraftUserTrait;
use CraftCms\Cms\User\Contracts\CraftUser;
use Illuminate\Auth\Access\Gate as LaravelGate;
use Illuminate\Auth\Authenticatable;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Override;
use UnitEnum;
use WeakMap;

/**
 * @since 6.0.0
 */
#[Hidden([
    'password',
    'rememberToken',
])]
class User extends BaseModel implements CraftUser, OAuthenticatable
{
    use Authenticatable;
    use Authorizable;
    use CanResetPassword, CraftUserTrait {
        CraftUserTrait::sendPasswordResetNotification insteadof CanResetPassword;
    }
    use ConfirmsPasswords;
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use Notifiable;

    #[Override]
    public $incrementing = false;

    /** @var WeakMap<self, array{state: array<mixed>, element: \CraftCms\Cms\User\Elements\User}>|null */
    private static ?WeakMap $elements = null;

    #[Override]
    protected $with = [
        'element',
    ];

    #[Override]
    protected $casts = [
        'active' => 'bool',
        'pending' => 'bool',
        'locked' => 'bool',
        'suspended' => 'bool',
        'admin' => 'bool',
        'lastLoginDate' => 'datetime',
        'invalidLoginWindowStart' => 'datetime',
        'invalidLoginCount' => 'int',
        'lastInvalidLoginDate' => 'datetime',
        'lockoutDate' => 'datetime',
        'hasDashboard' => 'bool',
        'passwordResetRequired' => 'bool',
        'lastPasswordChangeDate' => 'datetime',
    ];

    #[Override]
    public function getCraftUserId(): ?int
    {
        // The trait's `$this->id ?? null` reads the attribute twice through Eloquent's __isset() and __get().
        return $this->getAttributeValue('id');
    }

    /**
     * @param  string|UnitEnum|iterable<string|UnitEnum>  $abilities
     * @return bool
     */
    #[Override]
    public function can(mixed $abilities, mixed $arguments = [])
    {
        $gate = app(Gate::class)->forUser($this);

        // Laravel's check() wraps even one ability in a collection. Custom gates may override check().
        if (is_string($abilities) && $gate::class === LaravelGate::class) {
            return $gate->inspect($abilities, $arguments)->allowed();
        }

        return $gate->check($abilities, $arguments);
    }

    protected function getNameAttribute(): string
    {
        return $this->defaultName();
    }

    protected function getFriendlyNameAttribute(): ?string
    {
        return $this->defaultFriendlyName();
    }

    protected function getUidAttribute(): ?string
    {
        if (! $this->id) {
            return null;
        }

        return $this->relationLoaded('element')
            ? $this->element?->uid
            : $this->element()->value('uid');
    }

    protected function setUidAttribute(?string $value): void {}

    public function haveIndexAttributesChanged(): bool
    {
        return $this->isDirty([
            'username',
            'fullName',
            'firstName',
            'lastName',
            'email',
            'admin',
            'active',
            'pending',
            'locked',
            'suspended',
            'lastLoginDate',
            'photoId',
        ]);
    }

    #[Override]
    protected function newBaseQueryBuilder(): Builder
    {
        return parent::newBaseQueryBuilder()
            ->whereExists(
                DB::table(Table::ELEMENTS)
                    ->whereColumn(Table::USERS.'.id', Table::ELEMENTS.'.id')
                    ->whereNull(Table::ELEMENTS.'.dateDeleted')
            );
    }

    /**
     * Returns the user element for this model.
     *
     * Building the element is costly, and authorization calls this for every ability it checks, so the element is
     * reused until the model's attributes or its element record change.
     */
    public function asElement(): \CraftCms\Cms\User\Elements\User
    {
        $state = [
            $this->getAttributes(),
            $this->relationLoaded('element') ? $this->element?->getAttributes() : null,
        ];

        self::$elements ??= new WeakMap;
        $cached = self::$elements[$this] ?? null;

        if ($cached !== null && $cached['state'] === $state) {
            return $cached['element'];
        }

        $element = $this->buildElement();

        self::$elements[$this] = [
            'state' => $state,
            'element' => $element,
        ];

        return $element;
    }

    private function buildElement(): \CraftCms\Cms\User\Elements\User
    {
        $row = [
            ...Arr::except($this->toArray(), [
                'element',
                'invalidLoginWindowStart',
            ]),
            // The element’s dates belong to its element record, not the `users` row, which signing in also updates
            ...Arr::only($this->element?->toArray() ?? [], ['dateCreated', 'dateUpdated']),
        ];

        if ($this->id) {
            // Users aren’t localized, so their custom field values live in the primary site’s row, as user queries read them
            $row['content'] = DB::table(Table::ELEMENTS_SITES)
                ->where('elementId', $this->id)
                ->where('siteId', Sites::getPrimarySite()->id)
                ->value('content');
        }

        /** @var \CraftCms\Cms\User\Elements\User $element */
        $element = \CraftCms\Cms\User\Elements\User::find()->createElement($row);

        if ($this->element) {
            $element->enabled = $this->element->enabled;
            $element->archived = $this->element->archived;
        }

        $element->password = $this->password;

        if ($this->id && ! $element->uid) {
            $element->uid = $this->relationLoaded('element')
                ? $this->element?->uid
                : $this->element()->value('uid');
        }

        return $element;
    }

    #[Override]
    public function getRememberTokenName(): string
    {
        return 'rememberToken';
    }

    /**
     * @return BelongsTo<Element, $this>
     */
    public function element(): BelongsTo
    {
        return $this->belongsTo(Element::class, 'id');
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'photoId');
    }

    /**
     * @return BelongsTo<Site, $this>
     */
    public function affiliatedSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'affiliatedSiteId');
    }

    /** @return BelongsToMany<UserGroup, $this, Pivot> */
    public function userGroups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, Table::USERGROUPS_USERS, 'userId', 'groupId')
            ->withPivot(['dateCreated', 'dateUpdated', 'uid']);
    }

    /** @return BelongsToMany<UserPermission, $this, Pivot> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(UserPermission::class, Table::USERPERMISSIONS_USERS, 'userId', 'permissionId')
            ->withTimestamps('dateCreated', 'dateUpdated')
            ->withPivot('uid');
    }
}
