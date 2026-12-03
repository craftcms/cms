<?php

declare(strict_types=1);

namespace Workbench\App\IconAudit;

/**
 * Icon audit concepts: each lists the places a concept shows an icon, grouped
 * by the icon they should share.
 *
 * A row's icon is read from source: the first line at or after `anchor` (or
 * before it, with `'before' => true`) that names an icon.
 */
final class Concepts
{
    /** @return array<string, array{title: string, summary: string, demos: list<string>, groups: list<array<string, mixed>>}> */
    public static function all(): array
    {
        $callout = 'packages/craftcms-ui/src/components/callout/callout.ts';
        $danger = ['file' => $callout, 'anchor' => 'case Variant.Danger', 'via' => 'danger callout default'];
        $warning = ['file' => $callout, 'anchor' => 'case Variant.Warning', 'via' => 'warning callout default'];

        return [
            'success' => [
                'title' => 'Success',
                'summary' => 'Something the person did worked. A plain check stays where it means selected, on or current, and for copy confirmations.',
                'demos' => ['flash', 'show-success', 'display-success', 'callout', 'copy-button', 'copy-link'],
                'groups' => [
                    [
                        'heading' => 'Something worked',
                        'expect' => 'circle-check',
                        'rows' => [
                            ['label' => 'Server flash', 'context' => 'Flash::success(), shown after most saves', 'file' => 'src/Support/Flash.php', 'anchor' => "'success' => [", 'demo' => 'flash'],
                            ['label' => 'JS success message', 'context' => 'showSuccess() from @craftcms/cp', 'file' => 'resources/js/modules/messages/messages.ts', 'anchor' => "success: ['", 'demo' => 'show-success'],
                            ['label' => 'Legacy displaySuccess()', 'context' => 'Craft.cp.displaySuccess(), passes its own icon. Needs the legacy bundle rebuilt.', 'file' => 'packages/craftcms-legacy/cpcompat/src/craft-cp.js', 'anchor' => 'displaySuccess: function', 'demo' => 'display-success'],
                            ['label' => 'Inline flash', 'context' => 'Success message shown beside a form’s buttons', 'file' => 'resources/js/common/components/InlineFlash.vue', 'anchor' => ':icon="current.type'],
                            ['label' => 'Success callout', 'context' => 'Default icon for <craft-callout variant="success">', 'file' => 'packages/craftcms-ui/src/components/callout/callout.ts', 'anchor' => 'case Variant.Success', 'demo' => 'callout'],
                            ['label' => 'Action item, succeeded', 'context' => 'Async action menu item after it finishes', 'file' => 'packages/craftcms-ui/src/components/action-item/action-item.ts', 'anchor' => 'case AsyncStates.Success'],
                            ['label' => 'Validate element', 'context' => 'Element action menu → Validate', 'file' => 'src/Element/Concerns/HasControlPanelUI.php', 'anchor' => "t('Validate {type}'", 'before' => true, 'href' => 'entries'],
                            ['label' => 'Auth method set up', 'context' => 'Account → Authentication, after adding a method', 'file' => 'resources/js/modules/auth-method-setup/auth-method-setup-slideout.ts', 'anchor' => "classList.add('auth-method-setup-success')", 'href' => 'myaccount'],
                            ['label' => 'Recovery codes saved', 'context' => 'Recovery codes setup, final step', 'file' => 'resources/js/modules/auth-method-setup/recovery-codes-setup.ts', 'anchor' => 'data-color="success"', 'before' => true, 'href' => 'myaccount'],
                            ['label' => 'Deletion blocker resolved', 'context' => 'Delete modal, after resolving a blocker', 'file' => 'resources/js/modules/deletion-blockers-modal/deletion-blockers-modal.ts', 'anchor' => "'edm-blocker-resolved-message'"],
                            ['label' => 'Up to date', 'context' => 'Updates screen with nothing to update', 'file' => 'resources/js/modules/updater/components/Updates.vue', 'anchor' => '<!-- No Updates Available -->', 'href' => 'updates'],
                            ['label' => 'Update finished', 'context' => 'Updater, after it finishes', 'file' => 'resources/js/pages/updater/Index.vue', 'anchor' => 'v-else-if="isFinished"', 'href' => 'workbench/ported-pages/updater-progress'],
                            ['label' => 'Craft installed', 'context' => 'Installer, final screen', 'file' => 'resources/js/modules/install/components/InstallingScreen.vue', 'anchor' => 'color: var(--c-color-success-fill-loud)', 'before' => true],
                            ['label' => 'About Craft, no updates', 'context' => 'About Craft → Updates row', 'file' => 'resources/js/common/components/AboutCraftUpdates.vue', 'anchor' => '<craft-icon v-else name='],
                            ['label' => 'Caches cleared', 'context' => 'Utilities → Caches', 'file' => 'resources/js/modules/utilities/components/clear-caches/ClearCaches.vue', 'anchor' => 'variant="success"', 'href' => 'utilities/clear-caches'],
                            ['label' => 'Data caches invalidated', 'context' => 'Utilities → Caches', 'file' => 'resources/js/modules/utilities/components/clear-caches/ClearCaches.vue', 'anchor' => 'variant="success"', 'occurrence' => 2, 'href' => 'utilities/clear-caches'],
                            ['label' => 'No pending config changes', 'context' => 'Utilities → Project Config', 'file' => 'resources/js/modules/utilities/components/project-config/ProjectConfig.vue', 'anchor' => 'variant="success"', 'href' => 'utilities/project-config'],
                            ['label' => 'Config rebuilt', 'context' => 'Utilities → Project Config', 'file' => 'resources/js/modules/utilities/components/project-config/ProjectConfig.vue', 'anchor' => 'variant="success"', 'occurrence' => 2, 'href' => 'utilities/project-config'],
                            ['label' => 'Scheduler running', 'context' => 'Utilities → System Report', 'file' => 'resources/templates/_components/utilities/SystemReport.twig', 'anchor' => 'scheduler.isRunning ?', 'href' => 'utilities/system-report'],
                            ['label' => 'Requirement passed', 'context' => 'Utilities → System Report', 'file' => 'resources/templates/_components/utilities/SystemReport.twig', 'anchor' => "'Passed'|t", 'href' => 'utilities/system-report'],
                            ['label' => 'Assistant: Approved', 'context' => 'AI assistant approval badge', 'file' => 'resources/js/modules/ai/assistant/AssistantApprovals.vue', 'anchor' => "t('Approved')", 'before' => true],
                            ['label' => 'Assistant: Applied', 'context' => 'AI assistant proposal badge', 'file' => 'resources/js/modules/ai/assistant/AssistantProposals.vue', 'anchor' => "t('Applied')", 'before' => true],
                            ['label' => 'Workflow approved', 'context' => 'Workflow activity: approved, stage approved, override', 'file' => 'src/Workflow/Workflows.php', 'anchor' => 'WorkflowActivityType::Approve, WorkflowActivityType::StageApproved'],
                            ['label' => 'Activity: Applied a draft', 'context' => 'Element activity timeline. Judgment call: an outcome, not a selection', 'file' => 'src/Activity/EventTypes/DraftApplied.php', 'anchor' => 'ICON ='],
                            ['label' => 'Activity: Published with release', 'context' => 'Element activity timeline. Judgment call: an outcome, not a selection', 'file' => 'src/Release/Activity/ReleaseDraftPublished.php', 'anchor' => 'ICON ='],
                        ],
                    ],
                    [
                        'heading' => 'Copy feedback',
                        'expect' => 'check',
                        'note' => 'Copy confirmations stay a plain check: the circled check is too small at copy-button size.',
                        'rows' => [
                            ['label' => 'Copy button, copied', 'context' => '<craft-copy-button> after a copy', 'file' => 'packages/craftcms-ui/src/components/copy-button/copy-button.ts', 'anchor' => "success: '", 'demo' => 'copy-button'],
                            ['label' => 'Copy link, copied', 'context' => '<craft-link> copy state', 'file' => 'packages/craftcms-ui/src/components/link/link.ts', 'anchor' => "t('Copied')", 'demo' => 'copy-link'],
                        ],
                    ],
                    [
                        'heading' => 'Selected, on or current',
                        'expect' => 'check',
                        'rows' => [
                            ['label' => 'Selected option', 'context' => '<craft-option> checked', 'file' => 'packages/craftcms-ui/src/components/option/option.ts', 'anchor' => 'class="check"'],
                            ['label' => 'Checked action item', 'context' => 'Action menu item with checked', 'file' => 'packages/craftcms-ui/src/components/action-item/action-item.ts', 'anchor' => 'this.checked ?'],
                            ['label' => 'Current site', 'context' => 'Element sites control', 'file' => 'resources/js/modules/ui/ElementSitesControl.vue', 'anchor' => 'v-if="site.current"'],
                            ['label' => 'Current revision', 'context' => 'Revisions list', 'file' => 'resources/js/modules/elements/components/RevisionsList.vue', 'anchor' => 'v-show="item.active"'],
                            ['label' => 'Credentialed', 'context' => 'Users index column', 'file' => 'src/User/Elements/User.php', 'anchor' => "'label' => t('Credentialed'),", 'occurrence' => 2, 'href' => 'users'],
                            ['label' => 'Two-Step Verification', 'context' => 'Users index column', 'file' => 'src/User/Elements/User.php', 'anchor' => "'label' => t('Two-Step Verification'),", 'occurrence' => 2, 'href' => 'users'],
                            ['label' => 'Active auth method', 'context' => 'Account → Authentication', 'file' => 'resources/templates/users/_auth-methods.twig', 'anchor' => 'auth-method-active-icon', 'href' => 'myaccount'],
                            ['label' => 'Primary site', 'context' => 'Settings → Sites, Primary column', 'file' => 'src/Http/Controllers/Settings/SitesController.php', 'anchor' => "'primary' => \$site->primary", 'href' => 'settings/sites'],
                            ['label' => 'Lightswitch on', 'context' => 'Lightswitch field in an index', 'file' => 'src/Field/Lightswitch.php', 'anchor' => "'icon' => \$value ?"],
                            ['label' => 'Select all blocks', 'context' => 'Matrix field menu', 'file' => 'src/Field/Matrix.php', 'anchor' => "selectionAction('select',"],
                            ['label' => 'Plugin installed', 'context' => 'Plugin Store card', 'file' => 'resources/js/modules/plugin-store/components/PluginCard.vue', 'anchor' => 'isInstalled(plugin.handle)', 'href' => 'plugin-store'],
                            ['label' => 'Edition feature', 'context' => 'Plugin Store edition feature list', 'file' => 'resources/js/modules/plugin-store/components/PluginEdition.vue', 'anchor' => 'v-for="feature in edition.features"', 'href' => 'plugin-store'],
                            ['label' => 'In cart', 'context' => 'Plugin Store edition button', 'file' => 'resources/js/modules/plugin-store/components/EditionActions.vue', 'anchor' => '@click="openCart"', 'href' => 'plugin-store'],
                            ['label' => 'Added to cart', 'context' => 'Upgrade Craft screen', 'file' => 'resources/js/pages/plugin-store/UpgradeCraft.vue', 'anchor' => "purchase === 'in-cart'", 'href' => 'plugin-store/upgrade-craft'],
                            ['label' => 'Installed edition', 'context' => 'Upgrade Craft screen', 'file' => 'resources/js/pages/plugin-store/UpgradeCraft.vue', 'anchor' => "card.actions.status === 'installed' ||", 'href' => 'plugin-store/upgrade-craft'],
                            ['label' => 'Craft partner badge', 'context' => 'Plugin Store developer badge', 'file' => 'resources/js/modules/plugin-store/components/PartnerBadge.vue', 'anchor' => 'craft:'],
                        ],
                    ],
                ],
            ],
            'errors' => [
                'title' => 'Errors & Warnings',
                'summary' => 'Errors and anything blocking use the triangle. Warnings, which let you carry on, use the circle. Callouts take theirs from the variant, so don’t pass an icon to one.',
                'demos' => ['flash-error', 'show-error', 'display-error', 'callout-danger', 'callout-warning'],
                'groups' => [
                    [
                        'heading' => 'Error or blocking',
                        'expect' => 'triangle-exclamation',
                        'rows' => [
                            ['label' => 'Danger callout', 'context' => 'Default icon for <craft-callout variant="danger">', 'file' => $callout, 'anchor' => 'case Variant.Danger', 'demo' => 'callout-danger'],
                            ['label' => 'Server error flash', 'context' => 'Flash::error()', 'file' => 'src/Support/Flash.php', 'anchor' => "'error' => [", 'demo' => 'flash-error'],
                            ['label' => 'JS error message', 'context' => 'showError() from @craftcms/cp', 'file' => 'resources/js/modules/messages/messages.ts', 'anchor' => "error: ['", 'demo' => 'show-error'],
                            ['label' => 'Legacy displayError()', 'context' => 'Craft.cp.displayError(). Needs the legacy bundle rebuilt.', 'file' => 'packages/craftcms-legacy/cpcompat/src/craft-cp.js', 'anchor' => 'displayError: function', 'demo' => 'display-error'],
                            ['label' => 'CP alert banner', 'context' => 'Alerts across the top of the CP (license, critical updates)', 'file' => 'resources/js/common/components/CpAlerts.vue', 'anchor' => 'v-if="alert.showIcon"'],
                            ['label' => 'CP alert banner (Twig)', 'context' => 'Legacy layout alerts', 'file' => 'resources/templates/_layouts/components/alerts.twig', 'anchor' => "type: 'craft-icon'"],
                            ['label' => 'Legacy alert banner', 'context' => 'Alerts loaded by Craft.cp', 'file' => 'packages/craftcms-legacy/cpcompat/src/craft-cp.js', 'anchor' => 'if (alert.showIcon)'],
                            ['label' => 'Element save errors', 'context' => 'Error summary above a form with errors', 'file' => 'resources/js/common/form/ErrorSummary.vue', 'anchor' => '<craft-callout', 'iconFrom' => $danger],
                            ['label' => 'Element save errors (server)', 'context' => 'Error summary in a server-rendered element response', 'file' => 'src/Http/Responses/ElementResponse.php', 'anchor' => "'class' => 'notification-icon',"],
                            ['label' => 'Inline flash error', 'context' => 'Error beside a form’s buttons', 'file' => 'resources/js/common/components/InlineFlash.vue', 'anchor' => 'v-if="current && isError"', 'iconFrom' => $danger],
                            ['label' => 'Tab has errors', 'context' => 'Modern screens with tabs', 'file' => 'resources/js/modules/ui/UiNodeList.vue', 'anchor' => 'v-if="tabHasErrors(tab)"'],
                            ['label' => 'Tab has errors (Compare)', 'context' => 'Compare revisions screen', 'file' => 'resources/js/pages/elements/Compare.vue', 'anchor' => 'erroredTabs[key].has(tab.key)'],
                            ['label' => 'Tab has errors (layout designer)', 'context' => 'Field layout designer tabs', 'file' => 'resources/js/modules/ui/FieldLayoutDesignerControl.vue', 'anchor' => "icon = document.createElement('craft-icon')"],
                            ['label' => 'Tab has errors (layout view)', 'context' => 'Field layout view tabs', 'file' => 'resources/views/forms/fld/field.blade.php', 'anchor' => '$errorIcon ='],
                            ['label' => 'Tab has errors (Twig)', 'context' => 'Legacy tabs', 'file' => 'resources/templates/_includes/tabs.twig', 'anchor' => "if 'error' in tab.class"],
                            ['label' => 'Tab menu has errors (Twig)', 'context' => 'Legacy tabs overflow menu', 'file' => 'resources/templates/_includes/tabs.twig', 'anchor' => 'if tabsHaveErrors'],
                            ['label' => 'Tab has errors (slideout)', 'context' => 'Legacy slideout tabs', 'file' => 'resources/js/modules/slideout/cp-screen-slideout.ts', 'anchor' => 'const tabErrorIndicator ='],
                            ['label' => 'Nested entry has errors', 'context' => 'Matrix block titlebar', 'file' => 'resources/js/modules/ui/nested-elements/NestedElementBlocksControl.vue', 'anchor' => 'v-if="hasErrors(uid)"'],
                            ['label' => 'Element chip has errors', 'context' => 'Element chip in a relation field', 'file' => 'src/Cp/Html/ElementHtml.php', 'anchor' => "'aria' => ['label' => t('Error')],", 'before' => true],
                            ['label' => 'Element card has errors', 'context' => 'Card or chip after a slideout save fails', 'file' => 'resources/js/modules/slideout/element-editor-slideout.ts', 'anchor' => 'for (let i = 0; i < $errorCardsAndChips.length'],
                            ['label' => 'Column has invalid settings', 'context' => 'Table columns control', 'file' => 'resources/js/modules/ui/TableColumnsControl.vue', 'anchor' => 'invalidSettingsColumns.has(rowKey) ?'],
                            ['label' => 'Template error', 'context' => 'Template UI element in a field layout (adapter)', 'file' => 'yii2-adapter/src/FieldLayout/LayoutElements/Template.php', 'anchor' => 'private function error('],
                            ['label' => 'Requirement failed', 'context' => 'Utilities → System Report', 'file' => 'resources/templates/_components/utilities/SystemReport.twig', 'anchor' => "'Failed'|t", 'href' => 'utilities/system-report'],
                            ['label' => 'Couldn’t check for updates', 'context' => 'About Craft → Updates row', 'file' => 'resources/js/common/components/AboutCraftUpdates.vue', 'anchor' => 'v-else-if="!known"'],
                            ['label' => 'Couldn’t fetch updates', 'context' => 'Updates screen error state. Was a missing icon', 'file' => 'resources/js/modules/updater/components/Updates.vue', 'anchor' => '<!-- Error State -->', 'href' => 'updates'],
                            ['label' => 'Update failed', 'context' => 'Updater error state. Was a missing icon', 'file' => 'resources/js/pages/updater/Index.vue', 'anchor' => 'v-else-if="hasError"', 'href' => 'workbench/ported-pages/updater-progress'],
                            ['label' => 'Live Preview failed', 'context' => 'Live Preview error', 'file' => 'resources/js/modules/elements/live-preview/PreviewLayout.vue', 'anchor' => 'v-if="preview.error.value"', 'iconFrom' => $danger],
                            ['label' => 'Release is blocked', 'context' => 'Release screen', 'file' => 'resources/js/pages/releases/Show.vue', 'anchor' => 'v-if="blockingSummary"', 'iconFrom' => $danger, 'href' => 'releases'],
                            ['label' => 'Release publish failed', 'context' => 'Release screen', 'file' => 'resources/js/pages/releases/Show.vue', 'anchor' => 'v-if="release.lastError"', 'iconFrom' => $danger, 'href' => 'releases'],
                            ['label' => 'Release callout, blocking', 'context' => 'Release callout on an element', 'file' => 'resources/js/modules/releases/components/ReleaseCallout.vue', 'anchor' => 'return blocking.value ?'],
                            ['label' => 'Release item blockers', 'context' => 'Release preview list', 'file' => 'resources/js/modules/releases/components/ReleasePreview.vue', 'anchor' => 'class="release-preview__blockers"', 'href' => 'releases'],
                            ['label' => 'Workflow action failed', 'context' => 'Workflow actions', 'file' => 'resources/js/modules/workflows/components/WorkflowDefaultActions.vue', 'anchor' => '<craft-callout', 'iconFrom' => $danger],
                            ['label' => 'Workflow review failed', 'context' => 'Workflow user review actions', 'file' => 'resources/js/modules/workflows/user-review/WorkflowUserReviewActions.vue', 'anchor' => '<craft-callout', 'iconFrom' => $danger],
                            ['label' => 'Plugin Store unavailable', 'context' => 'Plugin Store', 'file' => 'resources/js/modules/plugin-store/components/StoreContainer.vue', 'anchor' => 'v-if="failed"', 'iconFrom' => $danger, 'href' => 'plugin-store'],
                            ['label' => 'Featured plugins failed', 'context' => 'Plugin Store', 'file' => 'resources/js/pages/plugin-store/Index.vue', 'anchor' => 'v-if="sectionsFailed"', 'iconFrom' => $danger, 'href' => 'plugin-store'],
                            ['label' => 'Plugin failed to load', 'context' => 'Plugin Store plugin screen', 'file' => 'resources/js/pages/plugin-store/Plugin.vue', 'anchor' => "loadError === 'failed'", 'iconFrom' => $danger],
                            ['label' => 'Plugin abandoned', 'context' => 'Plugin Store plugin screen', 'file' => 'resources/js/modules/plugin-store/components/PluginOverview.vue', 'anchor' => 'v-if="plugin.abandoned"', 'iconFrom' => $danger],
                        ],
                    ],
                    [
                        'heading' => 'Warning',
                        'expect' => 'circle-exclamation',
                        'rows' => [
                            ['label' => 'Warning callout', 'context' => 'Default icon for <craft-callout variant="warning">', 'file' => $callout, 'anchor' => 'case Variant.Warning', 'demo' => 'callout-warning'],
                            ['label' => 'Field has a warning', 'context' => 'Indicator beside a field label', 'file' => 'src/FieldLayout/LayoutElements/BaseField.php', 'anchor' => "t('This field has a warning')"],
                            ['label' => 'Warning UI element', 'context' => 'Field layout designer: the Warning element’s icon', 'file' => 'src/FieldLayout/LayoutElements/Tip.php', 'anchor' => 'protected function selectorIcon()', 'pick' => 2],
                            ['label' => 'Converted to a draft', 'context' => 'Element editor notice', 'file' => 'resources/js/modules/elements/components/ElementEditor.vue', 'anchor' => 'payload.workflow.convertedToDraft', 'iconFrom' => $warning],
                            ['label' => 'Activity is stale', 'context' => 'Element editor notice', 'file' => 'resources/js/modules/elements/components/ElementEditor.vue', 'anchor' => 'v-if="activity.isStale.value"', 'iconFrom' => $warning],
                            ['label' => 'Merged changes', 'context' => 'Element editor notice', 'file' => 'resources/js/modules/elements/components/ElementEditor.vue', 'anchor' => 'v-if="payload.mergeNotice"', 'iconFrom' => $warning],
                            ['label' => 'Scheduler not running', 'context' => 'Release screen', 'file' => 'resources/js/pages/releases/Show.vue', 'anchor' => 'v-if="schedulerWarning"', 'iconFrom' => $warning, 'href' => 'releases'],
                            ['label' => 'Requirement passed with warning', 'context' => 'Utilities → System Report', 'file' => 'resources/templates/_components/utilities/SystemReport.twig', 'anchor' => "label=\"{{ 'Passed with warning'|t('app') }}\"", 'before' => true, 'href' => 'utilities/system-report'],
                            ['label' => 'Scheduler not running', 'context' => 'Utilities → System Report', 'file' => 'resources/templates/_components/utilities/SystemReport.twig', 'anchor' => 'scheduler.isRunning ?', 'href' => 'utilities/system-report', 'pick' => 2],
                        ],
                    ],
                ],
            ],
            'delete' => [
                'title' => 'Delete & Remove',
                'summary' => 'Trash when the action deletes something saved on its own. The X when it takes an item out of what you’re editing, clears an input, or closes something.',
                'demos' => [],
                'groups' => [
                    [
                        'heading' => 'Deletes something saved',
                        'expect' => 'trash',
                        'rows' => [
                            ['label' => 'Delete element', 'context' => 'Element action menu', 'file' => 'src/Element/Concerns/HasControlPanelUI.php', 'anchor' => "t('Delete {type}', ['type' => \$type])", 'before' => false, 'href' => 'entries'],
                            ['label' => 'Delete element for this site', 'context' => 'Element action menu, multi-site', 'file' => 'src/Element/Concerns/HasControlPanelUI.php', 'anchor' => "t('Delete {type} for this site', ['type' => \$type])", 'href' => 'entries'],
                            ['label' => 'Delete draft', 'context' => 'Element action menu on a draft', 'file' => 'src/Element/Concerns/HasControlPanelUI.php', 'anchor' => "t('Delete {type}', ['type' => t('draft')])", 'href' => 'entries'],
                            ['label' => 'Delete draft for this site', 'context' => 'Element action menu on a draft, multi-site', 'file' => 'src/Element/Concerns/HasControlPanelUI.php', 'anchor' => "t('Delete {type} for this site', ['type' => t('draft')])", 'href' => 'entries'],
                            ['label' => 'Delete element (chip/card)', 'context' => 'Element chip and card menus', 'file' => 'src/Cp/Html/ElementHtml.php', 'anchor' => "'icon' => 'trash'"],
                            ['label' => 'Delete element (command palette)', 'context' => 'Command palette', 'file' => 'src/Cp/CommandPalette/Actions.php', 'anchor' => "->icon('trash')", 'occurrence' => 2],
                            ['label' => 'Delete nested entry', 'context' => 'Matrix block menu', 'file' => 'src/Field/Matrix.php', 'anchor' => "'icon' => 'trash'"],
                            ['label' => 'Delete nested entry (blocks)', 'context' => 'Matrix block menu, modern', 'file' => 'resources/js/modules/ui/nested-elements/nested-element-block-menu.ts', 'anchor' => "icon: 'trash'"],
                            ['label' => 'Admin table Delete', 'context' => 'Every admin table row (sections, fields, sites…). Was the X', 'file' => 'resources/js/modules/admin-table/components/DeleteButton.vue', 'anchor' => "label: t('Delete item')", 'href' => 'settings/fields'],
                            ['label' => 'Delete site', 'context' => 'Settings → Sites → edit. Was the X', 'file' => 'resources/js/modules/sites/components/DeleteSiteButton.vue', 'anchor' => "t('Delete site')", 'href' => 'settings/sites'],
                            ['label' => 'Delete route', 'context' => 'Settings → Routes', 'file' => 'resources/js/pages/settings/routes/Index.vue', 'anchor' => '@click="deleteRoute(route)"', 'href' => 'settings/routes'],
                            ['label' => 'Delete passkey', 'context' => 'Account → Passkeys', 'file' => 'resources/js/pages/users/Passkeys.vue', 'anchor' => "'trash'", 'href' => 'myaccount/passkeys'],
                            ['label' => 'Revoke token', 'context' => 'Account → Tokens. Was a small X', 'file' => 'resources/js/pages/users/Tokens.vue', 'anchor' => "label: t('Revoke')", 'before' => true, 'href' => 'myaccount/tokens'],
                            ['label' => 'Remove auth method', 'context' => 'Account → two-step verification. Was the X', 'file' => 'resources/js/modules/two-step-verification/TwoStepVerification.vue', 'anchor' => "label: t('Remove')", 'href' => 'myaccount'],
                            ['label' => 'Remove auth method (Twig)', 'context' => 'Account → Authentication. Was the X', 'file' => 'resources/templates/users/_auth-methods.twig', 'anchor' => "label: 'Remove'|t('app')", 'href' => 'myaccount'],
                            ['label' => 'Delete widget', 'context' => 'Dashboard → widget manager', 'file' => 'resources/js/modules/dashboard/WidgetManager.vue', 'anchor' => 'trash', 'href' => 'dashboard'],
                            ['label' => 'Delete comment', 'context' => 'Activity timeline comment menu', 'file' => 'resources/js/modules/activity/components/ActivityTimelineComment.vue', 'anchor' => "label: t('Remove')"],
                            ['label' => 'Delete release', 'context' => 'Release screen', 'file' => 'src/Http/ViewModels/ReleaseViewModel.php', 'anchor' => "'trash'", 'href' => 'releases'],
                            ['label' => 'Delete conversation', 'context' => 'AI assistant conversation menu', 'file' => 'resources/js/modules/ai/assistant/AssistantConversationMenu.vue', 'anchor' => "icon: 'trash'"],
                            ['label' => 'Delete blockers: delete', 'context' => 'Delete modal, sections blocker', 'file' => 'src/DeletionBlocker/SiteSectionsBlocker.php', 'anchor' => "'trash'"],
                            ['label' => 'Delete blockers: delete entries', 'context' => 'Delete modal, entry authors blocker', 'file' => 'src/Element/DeletionBlockers/EntryAuthorsBlocker.php', 'anchor' => "'icon' => 'trash'"],
                            ['label' => 'Delete blockers: remove relations', 'context' => 'Delete modal, relations blocker. Was the X', 'file' => 'src/Element/DeletionBlockers/RelationDeletionBlocker.php', 'anchor' => "t('Remove {numRelations", 'before' => true],
                            ['label' => 'Remove plugin', 'context' => 'Settings → Plugins, uninstalled plugin. Was a minus', 'file' => 'resources/js/modules/plugin-manager/components/PluginActionMenu.vue', 'anchor' => "label: t('Remove')", 'before' => true, 'href' => 'settings/plugins'],
                            ['label' => 'Uninstall plugin', 'context' => 'Settings → Plugins, installed plugin. Was the X', 'file' => 'resources/js/modules/plugin-manager/components/PluginActionMenu.vue', 'anchor' => "label: t('Uninstall')", 'before' => true, 'href' => 'settings/plugins'],
                            ['label' => 'Release job', 'context' => 'Utilities → Queue Manager. Judgment call: releasing deletes the job. Was the X', 'file' => 'resources/js/modules/utilities/components/queue-manager/ReleaseJobButton.vue', 'anchor' => "t('Release')", 'before' => true, 'href' => 'utilities/queue-manager'],
                            ['label' => 'Release all jobs', 'context' => 'Utilities → Queue Manager. Was the X', 'file' => 'resources/js/modules/utilities/components/queue-manager/QueueManagerToolbar.vue', 'anchor' => "t('Release all jobs')", 'before' => true, 'href' => 'utilities/queue-manager'],
                            ['label' => 'Release all jobs (command palette)', 'context' => 'Command palette', 'file' => 'src/Cp/CommandPalette/Actions.php', 'anchor' => "t('Release all jobs')"],
                            ['label' => 'Discard indexing session', 'context' => 'Utilities → Asset Indexes. Judgment call: discards a saved session. Was the X', 'file' => 'resources/js/modules/utilities/components/asset-indexes/SessionActions.vue', 'anchor' => "t('Discard')", 'before' => true, 'href' => 'utilities/asset-indexes'],
                        ],
                    ],
                    [
                        'heading' => 'Takes an item out of what you’re editing',
                        'expect' => 'xmark-large',
                        'rows' => [
                            ['label' => 'Table row', 'context' => 'Table control rows. Was trash', 'file' => 'resources/js/modules/ui/TableControl.vue', 'anchor' => 'control.props.allowDelete"'],
                            ['label' => 'Editable table row', 'context' => 'Legacy editable table rows', 'file' => 'resources/js/modules/editable-table/editable-table.ts', 'anchor' => "class: 'thin action',"],
                            ['label' => 'Workflow stage', 'context' => 'Workflow settings → stages. Was trash', 'file' => 'resources/js/modules/workflows/components/WorkflowStagesInput.vue', 'anchor' => "t('Remove stage')"],
                            ['label' => 'Entry type group', 'context' => 'Grouped entry type manager. Was trash', 'file' => 'resources/js/modules/grouped-entry-type-manager/grouped-entry-type-manager.ts', 'anchor' => "label: t('Remove')", 'before' => true],
                            ['label' => 'Clear content block', 'context' => 'Content block control. Was trash', 'file' => 'src/Ui/Controls/ContentBlock.php', 'anchor' => "->label(\$control->props['clearLabel'])"],
                            ['label' => 'Field layout tab', 'context' => 'Field layout designer', 'file' => 'resources/js/modules/field-layout-designer/tab.ts', 'anchor' => "label: t('Remove'),"],
                            ['label' => 'Field layout element', 'context' => 'Field layout designer', 'file' => 'resources/js/modules/field-layout-designer/element.ts', 'anchor' => "label: t('Remove'),"],
                            ['label' => 'Condition rule', 'context' => 'Condition builder', 'file' => 'resources/js/modules/conditions/ConditionRule.vue', 'anchor' => 'xmark-large'],
                            ['label' => 'Condition group', 'context' => 'Condition builder', 'file' => 'resources/js/modules/conditions/ConditionGroup.vue', 'anchor' => 'xmark-large'],
                            ['label' => 'Relation chip', 'context' => 'Relation field chip menu', 'file' => 'resources/js/modules/ui/element-select/chipMenu.ts', 'anchor' => "handlers.removeLabel ?? t('Remove')", 'before' => true],
                            ['label' => 'Relation chips (selected)', 'context' => 'Relation field chip menu', 'file' => 'resources/js/modules/ui/element-select/chipMenu.ts', 'anchor' => "t('Remove selected')", 'before' => true],
                            ['label' => 'Element select input', 'context' => 'Legacy relation field', 'file' => 'resources/js/modules/element-select-input/base-element-select-input.ts', 'anchor' => "t('Remove')", 'before' => true],
                            ['label' => 'Component select', 'context' => 'Component select input', 'file' => 'resources/js/modules/component-select/component-select.ts', 'anchor' => "t('Remove')", 'before' => true],
                            ['label' => 'Link', 'context' => 'Link field', 'file' => 'resources/js/modules/link-field/craft-link-field.ts', 'anchor' => "label: t('Remove link'),", 'before' => true],
                            ['label' => 'Link (input)', 'context' => 'Link input', 'file' => 'resources/js/modules/link-field/link-input.ts', 'anchor' => "t('Remove')", 'before' => true],
                            ['label' => 'User group', 'context' => 'User group select', 'file' => 'resources/js/modules/user/components/UserGroupSelect.vue', 'anchor' => 'xmark-large'],
                            ['label' => 'Ignore references', 'context' => 'Delete modal, field references blocker', 'file' => 'src/Element/DeletionBlockers/FieldReferencesDeletionBlocker.php', 'anchor' => "t('Ignore {numReferences", 'before' => true],
                        ],
                    ],
                    [
                        'heading' => 'Remove, at chip size',
                        'expect' => 'xmark',
                        'note' => 'Chips use the small X: xmark-large is too big at chip size.',
                        'rows' => [
                            ['label' => 'Checkbox select chip', 'context' => '<craft-checkbox-select> selected chip. A small X', 'file' => 'packages/craftcms-ui/src/components/checkbox-select/checkbox-select.ts', 'anchor' => "t('Remove {name}'", 'before' => true],
                        ],
                    ],
                ],
            ],
        ];
    }
}
