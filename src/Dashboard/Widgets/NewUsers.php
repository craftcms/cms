<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard\Widgets;

use CraftCms\Cms\Component\Contracts\ProjectConfigCompatible;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use Override;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class NewUsers extends Widget implements ProjectConfigCompatible
{
    #[Override]
    public static function displayName(): string
    {
        return t('New {type}', [
            'type' => User::pluralDisplayName(),
        ]);
    }

    #[Override]
    public static function isSelectable(): bool
    {
        return self::isAvailable();
    }

    /**
     * The widget is only available for Craft Pro, and requires the `viewUsers` permission.
     */
    private static function isAvailable(): bool
    {
        return Edition::get()->value >= Edition::Pro->value
            && (currentUser()?->can('viewUsers') ?? false);
    }

    #[Override]
    public static function icon(): string
    {
        return 'user-group';
    }

    /**
     * @var string|null The date range
     */
    public ?string $dateRange = null;

    /**
     * @var string|null The UID of the user group, or `null` for all users
     */
    public ?string $userGroupUid = null;

    /**
     * @var int|null The ID of the user group, or `null` for all users
     *
     * @deprecated in 6.0.0. {@see $userGroupUid} should be used instead.
     */
    public ?int $userGroupId {
        get => $this->userGroup()?->id;
        set(?int $value) {
            $this->userGroupUid = $value !== null ? UserGroups::getGroupById($value)?->uid : null;
        }
    }

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        if (isset($config['userGroupUid']) && $config['userGroupUid'] === '') {
            unset($config['userGroupUid']);
        }

        parent::__construct($config);
    }

    /** The deprecated ID property is left out; {@see $userGroupUid} holds the same setting. */
    #[Override]
    public function settingsAttributes(): array
    {
        return array_values(array_diff(parent::settingsAttributes(), ['userGroupId']));
    }

    #[Override]
    public function getTitle(): ?string
    {
        if ($userGroup = $this->userGroup()) {
            return sprintf(
                '%s – %s',
                parent::getTitle(),
                t($userGroup->name, category: 'site'),
            );
        }

        return parent::getTitle();
    }

    public function component(): ?string
    {
        return self::isAvailable() ? 'craft:widget-new-users' : null;
    }

    /** @return array{userGroupId: ?int, userGroupName: ?string, userGroupNameSingular: ?string, dateRange: string, dateRangeLabel: ?string} */
    public function props(): array
    {
        $dateRange = $this->dateRange ?? 'd7';
        $userGroup = $this->userGroup();
        // Lowercased, as the total names it: “264 new members”. Group names
        // are usually plural, so they’re left as they are, and singularized
        // for a single new user.
        $userGroupName = $userGroup ? Str::lower(t($userGroup->name, category: 'site')) : null;

        return [
            'userGroupId' => $userGroup?->id,
            'userGroupName' => $userGroupName,
            'userGroupNameSingular' => $userGroupName !== null ? Str::singular($userGroupName) : null,
            'dateRange' => $dateRange,
            'dateRangeLabel' => $this->dateRangeOptions()[$dateRange] ?? null,
        ];
    }

    private function userGroup(): ?UserGroup
    {
        return $this->userGroupUid !== null ? UserGroups::getGroupByUid($this->userGroupUid) : null;
    }

    /**
     * The date ranges the widget can show, by value.
     *
     * @return array<string, string>
     */
    private function dateRangeOptions(): array
    {
        return [
            'd7' => t('Last {num, number} {num, plural, =1{day} other{days}}', ['num' => 7]),
            'd30' => t('Last {num, number} {num, plural, =1{day} other{days}}', ['num' => 30]),
            'lastweek' => t('Last Week'),
            'lastmonth' => t('Last Month'),
        ];
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $ui = Ui::make([
            Field::make(t('Date Range'))
                ->control(Choice::make('dateRange')->value($this->dateRange)->options(
                    collect($this->dateRangeOptions())
                        ->map(fn (string $label, string $value): array => ['label' => $label, 'value' => $value])
                        ->values()
                        ->all(),
                )),
        ]);

        $userGroups = UserGroups::getAllGroups();

        return $ui->when($userGroups->isNotEmpty(), fn (Ui $ui): Ui => $ui->add(
            Field::make(t('User Group'))
                ->control(Choice::make('userGroupUid')->value($this->userGroupUid)->options([
                    ['label' => t('All'), 'value' => ''],
                    ...$userGroups->map(fn ($userGroup): array => [
                        'label' => t($userGroup->name, category: 'site'),
                        'value' => $userGroup->uid,
                    ])->all(),
                ])),
        ));
    }
}
