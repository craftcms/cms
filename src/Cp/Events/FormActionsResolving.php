<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\Events;

use CraftCms\Cms\Element\Events\ElementAltActionsResolving;
use CraftCms\Cms\Http\Responses\CpScreenResponse;

/**
 * @event FormActionsResolving The event that is triggered when preparing the page’s form actions.
 *
 * It fires for control panel screens built with {@see CpScreenResponse},
 * including their slideouts, for release pages, and for templates that extend `_layouts/cp`.
 *
 * The event carries only the actions, so check the request’s route to target a page:
 *
 * ```php
 * use CraftCms\Cms\Cp\Events\FormActionsResolving;
 * use Illuminate\Support\Facades\Crypt;
 * use Illuminate\Support\Facades\Event;
 *
 * Event::listen(function(FormActionsResolving $event) {
 *     if (request()->routeIs('craft.cp.settings.fields.edit')) {
 *         $event->formActions[] = [
 *             'label' => 'Save and view usages',
 *             'redirect' => Crypt::encrypt('settings/fields/edit/{id}#usages'),
 *         ];
 *     }
 * });
 * ```
 *
 * Element editors don’t fire it. Listen for {@see ElementAltActionsResolving}
 * to change their Save menus, since it receives the element.
 *
 * @since 6.0.0
 */
class FormActionsResolving
{
    public function __construct(
        /**
         * @var list<array<string, mixed>> The form actions that will be displayed for the current page.
         *
         * Each action should be defined by an array with any of the following keys:
         *
         * - `label` – The human-facing label for the action.
         * - `action` – The controller action path that should be requested when the action is selected.
         * - `redirect` – The `redirect` param that should be passed to the controller action if the action is selected. Note that this value should be
         *   encrypted via `Crypt::encrypt()`.
         * - `confirm` – A confirmation message that should be displayed when the action is selected.
         * - `params` – An array of param names/values that should be passed to the controller action if the action is selected.
         * - `destructive` – `true` or `false` depending on whether the action should be considered destructive.
         * - `shortcut` – `true` or `false` depending on whether the action should be triggered by the <kbd>Command</kbd>/<kbd>Ctrl</kbd> + <kbd>S</kbd>
         *   keyboard shortcut.
         * - `shift` – `true` or `false` depending on whether the keyboard shortcut requires the <kbd>Shift</kbd> key to be pressed.
         */
        public array $formActions,
    ) {}
}
