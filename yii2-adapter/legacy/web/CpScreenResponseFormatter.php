<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web;

use Craft;
use CraftCms\Cms\Cp\Components\ActionMenu;
use CraftCms\Cms\Cp\Events\FormActionsResolving;
use CraftCms\Cms\Cp\Html\MenuHtml;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Support\Facades\DeltaRegistry;
use CraftCms\Cms\Support\Facades\HtmlStack;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Support\Facades\Crypt;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\web\BadRequestHttpException;
use yii\web\JsonResponseFormatter;
use yii\web\Request;
use yii\web\Response as YiiResponse;
use yii\web\ResponseFormatterInterface;
use function CraftCms\Cms\t;
use function CraftCms\Cms\template;

/**
 * Control panel screen response formatter.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0.0
 */
class CpScreenResponseFormatter extends Component implements ResponseFormatterInterface
{
    public const FORMAT = 'cp-screen';

    /**
     * @throws InvalidConfigException
     */
    public function format($response): void
    {
        /** @var CpScreenResponseBehavior|null $behavior */
        $behavior = $response->getBehavior(CpScreenResponseBehavior::NAME);

        if (!$behavior) {
            throw new InvalidConfigException('CpScreenResponseFormatter can only be used on responses with a CpScreenResponseBehavior.');
        }

        $request = Craft::$app->getRequest();

        if ($request->getAcceptsJson()) {
            $this->_formatJson($request, $response, $behavior);
        } else {
            $this->_formatTemplate($response, $behavior);
        }
    }

    private function _formatJson(Request $request, YiiResponse $response, CpScreenResponseBehavior $behavior): void
    {
        $response->format = Response::FORMAT_JSON;

        $namespace = Str::random(10, extendedChars: false);

        if ($behavior->prepareScreen) {
            $containerId = $request->getHeaders()->get('X-Craft-Container-Id');
            if (!$containerId) {
                throw new BadRequestHttpException('Request missing the X-Craft-Container-Id header.');
            }
            InputNamespace::set($namespace);
            call_user_func($behavior->prepareScreen, $response, $containerId);
            InputNamespace::set(null);
        }

        $extraToolbarItems = is_callable($behavior->toolbarHtml) ? call_user_func($behavior->toolbarHtml) : $behavior->toolbarHtml;
        $notice = $behavior->noticeHtml ? InputNamespace::namespaceInputs($behavior->noticeHtml, $namespace) : null;

        $tabs = count($behavior->tabs) > 1 ? InputNamespace::namespaceInputs(fn (): string => template('_includes/tabs', [
            'tabs' => $behavior->tabs,
        ], templateMode: TemplateMode::Cp), $namespace) : null;

        $content = InputNamespace::namespaceInputs(function () use ($behavior): string {
            $components = [];
            if ($behavior->contentHtml) {
                $components[] = is_callable($behavior->contentHtml) ? call_user_func($behavior->contentHtml) : $behavior->contentHtml;
            }
            if ($behavior->action) {
                $components[] = Html::actionInput($behavior->action, [
                    'class' => 'action-input',
                ]);
            }
            return implode("\n", $components);
        }, $namespace);

        $sidebar = $behavior->metaSidebarHtml ? InputNamespace::namespaceInputs($behavior->metaSidebarHtml, $namespace) : null;
        $errorSummary = $behavior->errorSummary ? InputNamespace::namespaceInputs($behavior->errorSummary, $namespace) : null;

        $response->data = [
            'editUrl' => $behavior->editUrl ? Url::cpUrl($behavior->editUrl) : null,
            'namespace' => $namespace,
            'title' => $behavior->title,
            'notice' => $notice,
            'tabs' => $tabs,
            'bodyClass' => $behavior->slideoutBodyClass,
            'formAttributes' => $behavior->formAttributes,
            'action' => $behavior->action,
            'extraToolbarItems' => $extraToolbarItems,
            'submitButtonLabel' => $behavior->submitButtonLabel,
            'actionMenu' => $this->_slideoutActionMenu($behavior, $namespace),
            'content' => $content,
            'sidebar' => $sidebar,
            'errorSummary' => $errorSummary,
            'headHtml' => HtmlStack::headHtml(),
            'bodyHtml' => HtmlStack::bodyHtml(),
            'deltaNames' => DeltaRegistry::getNames(),
            'initialDeltaValues' => DeltaRegistry::getInitialValues(),
            'data' => $response->data,
        ];

        (new JsonResponseFormatter())->format($response);
    }

    private function _formatTemplate(YiiResponse $response, CpScreenResponseBehavior $behavior): void
    {
        $response->format = Response::FORMAT_HTML;
        $isForm = (bool)$behavior->action;

        if ($behavior->prepareScreen) {
            call_user_func($behavior->prepareScreen, $response, $isForm ? 'main-form' : 'main');
        }

        $docTitle = $behavior->docTitle ?? strip_tags($behavior->title ?? '');
        $crumbs = (is_callable($behavior->crumbs) ? call_user_func($behavior->crumbs) : $behavior->crumbs) ?? [];
        $toolbar = is_callable($behavior->toolbarHtml) ? call_user_func($behavior->toolbarHtml) : $behavior->toolbarHtml;
        $addlButtons = is_callable($behavior->additionalButtonsHtml) ? call_user_func($behavior->additionalButtonsHtml) : $behavior->additionalButtonsHtml;
        $altActions = is_callable($behavior->altActions) ? call_user_func($behavior->altActions) : $behavior->altActions;
        $notice = is_callable($behavior->noticeHtml) ? call_user_func($behavior->noticeHtml) : $behavior->noticeHtml;
        $content = is_callable($behavior->contentHtml) ? call_user_func($behavior->contentHtml) : ($behavior->contentHtml ?? '');
        $sidebar = is_callable($behavior->metaSidebarHtml) ? call_user_func($behavior->metaSidebarHtml) : $behavior->metaSidebarHtml;
        $pageSidebar = is_callable($behavior->pageSidebarHtml) ? call_user_func($behavior->pageSidebarHtml) : $behavior->pageSidebarHtml;
        $errorSummary = is_callable($behavior->errorSummary) ? call_user_func($behavior->errorSummary) : $behavior->errorSummary;

        if (Sites::isMultiSite() && isset($behavior->site)) {
            $siteMenuItems = !empty($behavior->selectableSites)
                ? app(MenuHtml::class)->siteMenuItems($behavior->selectableSites, $behavior->site, [
                    'includeOmittedSites' => true,
                ])
                : [];

            array_unshift($crumbs, [
                'id' => 'site-crumb',
                'icon' => Icons::earth(),
                'label' => t($behavior->site->getName(), category: 'site'),
                'menu' => [
                    'label' => t('Select site'),
                    'items' => $siteMenuItems,
                ],
            ]);
        }

        if ($behavior->action) {
            $content .= Html::actionInput($behavior->action, [
                'class' => 'action-input',
            ]);
            if ($behavior->redirectUrl) {
                $content .= Html::redirectInput($behavior->redirectUrl);
            }
        }

        $variables = [
            'docTitle' => $docTitle,
            'title' => $behavior->title,
            'selectedSubnavItem' => $behavior->selectedSubnavItem,
            'crumbs' => array_map(function (array $crumb): array {
                if (isset($crumb['url'])) {
                    $crumb['url'] = Url::cpUrl($crumb['url']);
                }
                return $crumb;
            }, $crumbs ?? []),
            'contextMenu' => $this->_contextMenu($behavior),
            'toolbar' => $toolbar,
            'actionMenu' => $this->_actionMenu($behavior, config: [
                'hiddenLabel' => t('Actions'),
                'buttonAttributes' => [
                    'id' => 'action-btn',
                    'class' => ['action-btn', 'hairline-dark', 'm'],
                    'title' => t('Actions'),
                ],
            ]),
            'submitButtonLabel' => $behavior->submitButtonLabel,
            'additionalButtons' => $addlButtons,
            'tabs' => $behavior->tabs,
            'fullPageForm' => $isForm,
            'mainAttributes' => $behavior->mainAttributes,
            'mainFormAttributes' => $behavior->formAttributes,
            'formActions' => array_map(function (array $action): array {
                if (isset($action['redirect'])) {
                    $action['redirect'] = Crypt::encrypt($action['redirect']);
                }
                return $action;
            }, $altActions ?? []),
            'saveShortcutRedirect' => $behavior->saveShortcutRedirectUrl
                ? Crypt::encrypt($behavior->saveShortcutRedirectUrl)
                : null,
            'contentNotice' => $notice,
            'content' => $content,
            'details' => $sidebar,
            'sidebar' => $pageSidebar,
            'errorSummary' => $errorSummary,
        ];

        /**
         * Nothing in Craft 6 calls `asCpScreen()` — it exists only on
         * `craft\web\Controller`. So every screen arriving here is Craft
         * 5-era plugin code, and every one of them renders in the Inertia
         * shell. `_layouts/cp` is no longer a destination for a screen
         * response; it still backs the control panel templates that render
         * through it directly.
         */
        event($event = new FormActionsResolving($variables['formActions']));
        $variables['formActions'] = $event->formActions;

        BridgedScreen::send($response, $variables);
    }

    private function _contextMenu(
        CpScreenResponseBehavior $behavior,
        ?string $namespace = null,
    ): ?string {
        return $this->_menu($behavior->contextMenuItems, [
            'id' => 'context-menu',
            'class' => 'padded',
            'autoLabel' => true,
            'hiddenLabel' => t('Select context'),
        ], $namespace);
    }

    private function _actionMenu(
        CpScreenResponseBehavior $behavior,
        bool $withDestructive = true,
        array $config = [],
        ?string $namespace = null,
    ): ?string {
        if ($behavior->actionMenuItems === null) {
            return null;
        }

        if ($withDestructive) {
            $itemsFactory = $behavior->actionMenuItems;
        } else {
            $itemsFactory = fn (): array => array_filter(
                call_user_func($behavior->actionMenuItems),
                fn (array $item): bool => !($item['destructive'] ?? false),
            );
        }

        return $this->_menu($itemsFactory, $config + [
            'id' => 'action-menu',
        ], $namespace);
    }

    /**
     * Renders a slideout's action menu as a `<craft-action-menu>`.
     */
    private function _slideoutActionMenu(CpScreenResponseBehavior $behavior, ?string $namespace): ?string
    {
        if ($behavior->actionMenuItems === null) {
            return null;
        }

        $render = function () use ($behavior): ?string {
            $items = array_filter(
                app(MenuHtml::class)->normalizeMenuItems(call_user_func($behavior->actionMenuItems) ?? []),
                fn (array $item): bool => !($item['destructive'] ?? false),
            );

            if ($items === []) {
                return null;
            }

            return ActionMenu::make()
                ->menuItems(array_values($items))
                ->label(t('Actions'))
                ->toHtml();
        };

        if ($namespace) {
            return InputNamespace::namespaceInputs($render, $namespace);
        }

        return $render();
    }

    private function _menu(?callable $itemsFactory, array $config, ?string $namespace): ?string
    {
        if ($itemsFactory === null) {
            return null;
        }

        $render = function () use ($itemsFactory, $config): ?string {
            $items = app(MenuHtml::class)->normalizeMenuItems($itemsFactory() ?? []);

            if (empty($items)) {
                return null;
            }

            return app(MenuHtml::class)->disclosureMenu($items, $config);
        };

        if ($namespace) {
            return InputNamespace::namespaceInputs($render, $namespace);
        }

        return $render();
    }
}
