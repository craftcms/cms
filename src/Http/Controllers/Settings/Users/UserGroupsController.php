<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Settings\Users;

use CraftCms\Cms\Auth\Concerns\ConfirmsPasswords;
use CraftCms\Cms\Auth\Concerns\EnforcesPermissions;
use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Components\CopyAttribute;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Html\ContentHtml;
use CraftCms\Cms\Edition;
use CraftCms\Cms\Field\Markdown as MarkdownField;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Ui\Controls\Handle;
use CraftCms\Cms\Ui\Controls\Markdown as MarkdownControl;
use CraftCms\Cms\Ui\Controls\PermissionTree;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Enums\CreateActionPosition;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Models\UserGroup as UserGroupModel;
use CraftCms\Cms\User\UserGroups;
use CraftCms\Cms\User\UserPermissions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class UserGroupsController extends BaseUserSettingsController
{
    use ConfirmsPasswords;
    use EnforcesPermissions;
    use RespondsWithFlash;

    private bool $readOnly;

    public function __construct(
        private readonly GeneralConfig $generalConfig,
        private readonly UserGroups $userGroups,
        private readonly UiResolver $uiResolver,
    ) {
        $this->readOnly = ! $this->generalConfig->allowAdminChanges;
    }

    public function index(): RedirectResponse|CpScreenResponse
    {
        if (Edition::get() === Edition::Team) {
            return redirect()->action([self::class, 'edit'], $this->userGroups->getTeamGroup()->id);
        }

        $table = Table::make('user-groups')
            ->columns([
                ['key' => 'name', 'label' => t('Name')],
                ['key' => 'handle', 'label' => t('Handle')],
            ])
            ->rows($this->userGroups->getAllGroups()->map(fn (UserGroup $group): array => [
                'id' => $group->id,
                'name' => [
                    'label' => $group->name,
                    'url' => route('craft.cp.settings.users.groups.edit', ['userGroup' => $group->id]),
                ],
                'handle' => [
                    'html' => CopyAttribute::make()->value($group->handle)->toHtml(),
                ],
                ...($this->readOnly ? [] : [
                    '_deleteUrl' => route('craft.cp.settings.users.groups.destroy', ['groupId' => $group->id]),
                    '_deleteConfirmMessage' => t('Are you sure you want to delete “{name}”?', ['name' => $group->name]),
                ]),
            ]))
            ->emptyMessage(t('No groups exist yet.'))
            ->unless($this->readOnly, fn (Table $table): Table => $table
                ->createAction(t('New user group'), route('craft.cp.settings.users.groups.create'))
                ->createActionPosition(CreateActionPosition::Header)
                ->deletable()
                ->deletionBlockers('user-group'));

        return new CpScreenResponse()
            ->title(t('User Settings'))
            ->crumbs($this->crumbs())
            ->subnav($this->subnav())
            ->ui(Ui::make([$table]));
    }

    public function create(UserPermissions $userPermissions): CpScreenResponse
    {
        $group = new UserGroup;

        return new CpScreenResponse()
            ->title(t('Create a new user group'))
            ->crumbs([
                ...$this->crumbs(),
                new ActionItem()->label(t('User Groups'))->href(cp_url('settings/users')),
                new ActionItem()->label(t('New user group')),
            ])
            ->redirectUrl('settings/users')
            ->inertiaPage('settings/users/groups/Edit', [
                'ui' => $this->ui($group, $userPermissions, true),
                'submit' => $this->submit(),
            ]);
    }

    public function edit(UserGroupModel $userGroup, UserPermissions $userPermissions): CpScreenResponse|View
    {
        if (Edition::get() === Edition::Team) {
            $group = $this->userGroups->getTeamGroup();

            return view('settings/users/groups/_team', [
                'group' => $group,
                'readOnly' => $this->readOnly,
            ]);
        }

        $group = $this->userGroups->getGroupById($userGroup->id);

        return new CpScreenResponse()
            ->editUrl($group->getCpEditUrl())
            ->title(trim($group->name) ?: t('Edit User Group'))
            ->crumbs([
                ...$this->crumbs(),
                new ActionItem()->label(t('User Groups'))->href(cp_url('settings/users')),
                new ActionItem()->label($group->name),
            ])
            ->redirectUrl('settings/users')
            ->inertiaPage('settings/users/groups/Edit', [
                'ui' => $this->ui($group, $userPermissions),
                'submit' => $this->submit(),
                'elevatedFields' => ['permissions'],
                'deleteAction' => $this->readOnly ? null : [
                    'label' => t('Delete group'),
                    'confirm' => t('Are you sure you want to delete “{name}”?', [
                        'name' => $group->name,
                    ]),
                    'url' => action([self::class, 'destroy'], ['groupId' => $group->id]),
                ],
            ])
            ->when($this->readOnly, function (CpScreenResponse $response): void {
                $response->noticeHtml(app(ContentHtml::class)->readOnlyNoticeHtml());
            });
    }

    public function store(Request $request, UserPermissions $userPermissions): Response
    {
        $userGroupData = new UserGroup;
        $userGroupData->id = $request->integer('id', $request->input('groupId'));
        $userGroupData->name = $request->input('name');
        $userGroupData->handle = $request->input('handle');
        $userGroupData->description = $request->input('description');
        $userGroupData->uid = $request->input('uid');

        if (Edition::get() === Edition::Team) {
            $group = $this->userGroups->getTeamGroup();
            $userGroupData->name = $group->name;
            $userGroupData->handle = $group->handle;
            $userGroupData->description = $group->description;
        } elseif ($userGroupData->id) {
            $group = $this->userGroups->getGroupById($userGroupData->id);
            abort_if($group === null, 404, "Invalid user group ID: $userGroupData->id");
        } else {
            $group = $userGroupData;
        }

        $isNewGroup = ! $group->id;
        $permissions = $request->array('permissions');

        if (! $isNewGroup) {
            foreach ($permissions as $permission) {
                if ($group->can($permission)) {
                    continue;
                }

                // Yep. This will require an elevated session
                $this->requireConfirmedPassword();
                break;
            }
        }

        $group->name = $userGroupData->name;
        $group->handle = $userGroupData->handle;
        $group->description = $userGroupData->description;

        if (! $this->userGroups->saveGroup($group)) {
            throw ValidationException::withMessages($group->errors()->getMessages());
        }

        if (Edition::get() === Edition::Team) {
            $permissions[] = 'accessCp';
        } elseif ($isNewGroup) {
            // assignNewUserGroup => assignUserGroup:<uid>
            $assignNewGroupKey = array_search('assignNewUserGroup', $permissions, true);
            if ($assignNewGroupKey !== false) {
                $permissions[$assignNewGroupKey] = "assignUserGroup:$group->uid";
            }
        }

        $userPermissions->saveGroupPermissions($group->id, $permissions);

        $message = Edition::get() === Edition::Team
            ? t('Permissions saved.')
            : t('Group saved.');

        return $this->asSuccess($message, ['group' => [
            'id' => $group->id,
            'uid' => $group->uid,
            'name' => $group->name,
            'handle' => $group->handle,
            'description' => $group->description,
        ]], $isNewGroup ? $this->createdRedirectUrl(route('craft.cp.settings.users.groups.edit', ['userGroup' => $group->id])) : null);
    }

    /**
     * Saves the Team group's permissions. Team's permissions page posts back to its own URL.
     */
    public function updateTeam(Request $request, UserPermissions $userPermissions): Response
    {
        abort_unless(Edition::get() === Edition::Team, 404);

        return $this->store($request, $userPermissions);
    }

    public function destroy(Request $request, int $groupId): Response
    {
        $this->userGroups->deleteGroupById($groupId);

        return $this->asSuccess(t('Group deleted.'), redirect: route('craft.cp.settings.users.groups.index'));
    }

    private function ui(UserGroup $group, UserPermissions $userPermissions, bool $brandNew = false): UiPayload
    {
        $handle = Handle::make('handle');
        $values = $group->getConfig(true);

        if ($brandNew) {
            $handle->source('name');
        }

        return $this->uiResolver->resolve(Ui::make([
            HiddenField::make('id'),
            Field::make(t('Name'), Text::make('name')->autofocus())->required(),
            Field::make(t('Handle'), $handle)->required(),
            Field::make(t('Description'), MarkdownControl::make('description')->toolbarButtons(MarkdownField::DEFAULT_TOOLBAR_BUTTONS)->rows(1)),
            Separator::make('permissions-separator'),
            Heading::make('permissions-heading', t('Permissions')),
            Field::make(null, PermissionTree::make('permissions')
                ->ariaLabel(t('Permissions'))
                ->groups($userPermissions->getAllPermissions())),
        ]), new UiContext(
            values: [
                'id' => $group->id,
                ...$values,
                'description' => $group->description ?? '',
                'permissions' => $values['permissions'] ?? [],
            ],
            mode: $this->readOnly ? ControlMode::ReadOnly : ControlMode::Editable,
        ));
    }

    /** @return array{method: 'post', url: string} */
    private function submit(): array
    {
        return [
            'method' => 'post',
            'url' => action([self::class, 'store']),
        ];
    }
}
