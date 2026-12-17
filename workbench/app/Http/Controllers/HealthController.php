<?php

declare(strict_types=1);

namespace Workbench\App\Http\Controllers;

use Carbon\CarbonInterface;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Cp\Enums\ButtonVariant;
use CraftCms\Cms\Health\Enums\HealthCheckStatus;
use CraftCms\Cms\Health\Notifications\CriticalUpdatesNotificationType;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Utility\Utilities\Health;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Sleep;
use Inertia\Inertia;
use Inertia\Response;

use function CraftCms\Cms\cp_redirect;
use function CraftCms\Cms\cp_url;

/**
 * The Health utility in each state it can be in, with sample checks in place of the registered ones, so nothing is
 * saved and no notifications are sent.
 *
 * @phpstan-type Check array{handle: string, label: string, status: string, statusLabel: string, messageHtml: string, dateChecked: string|null, nextCheck: string, actions: list<array<string, mixed>>, notification: array{label: string, enabled: bool, editUrl: string|null}|null}
 */
class HealthController
{
    /** @var array<string, string> */
    public const array STATES = [
        'all' => 'Every kind of check',
        'passed' => 'All passed',
        'pending' => 'Not checked yet',
        'non-admin' => 'Not an admin',
        'empty' => 'No checks',
    ];

    /** Session key set once the fixable check’s action has run. */
    private const string FIXED = 'workbench.health.fixed';

    public function show(string $state): Response
    {
        $runUrl = cp_url("workbench/health/{$state}/run");

        return Inertia::render('utilities/Show', [
            'crumbs' => [
                new ActionItem()->label('Health')->href(cp_url('workbench/health')),
                new ActionItem()->label(self::STATES[$state]),
            ],
            'id' => Health::id(),
            'title' => self::STATES[$state],
            'contentHtml' => Html::tag('HealthChecks', attributes: [
                ':checks' => $this->checks($state),
                'run-action' => $runUrl,
            ]),
            'toolbarHtml' => Html::tag('HealthToolbar', attributes: ['action' => $runUrl]),
            'contentMaxWidth' => Health::contentMaxWidth(),
        ]);
    }

    /** Stands in for running the checks. Running all of them breaks the fixable check again. */
    public function run(Request $request, string $state): RedirectResponse
    {
        Sleep::sleep(1);

        if (! $request->has('check')) {
            $request->session()->forget(self::FIXED);
            Flash::success('Health checks ran.');
        }

        return cp_redirect("workbench/health/{$state}");
    }

    /** Stands in for an action that fixes its check. */
    public function fix(Request $request): JsonResponse
    {
        Sleep::sleep(1);
        $request->session()->put(self::FIXED, true);

        return new JsonResponse(['message' => 'Fixed.']);
    }

    /** Stands in for an action that fails. */
    public function fail(): JsonResponse
    {
        Sleep::sleep(1);

        return new JsonResponse(['message' => 'The backup server refused the connection.'], 500);
    }

    /** @return list<Check> */
    private function checks(string $state): array
    {
        $all = [
            ...$this->passed(),
            ...$this->pending(),
            ...$this->unknown(),
            ...$this->failed(),
        ];

        return match ($state) {
            'all' => $all,
            'passed' => $this->passed(),
            'pending' => $this->pending(),
            'non-admin' => array_map($this->withoutEditUrl(...), $all),
            'empty' => [],
            default => abort(404),
        };
    }

    /** @return list<Check> */
    private function failed(): array
    {
        return [
            $this->check(
                'critical-updates',
                'Failed, with a list and a link',
                HealthCheckStatus::Failed,
                "Install these critical updates as soon as possible:\n\n- Craft CMS 6.0.3, 6.0.4\n- Commerce 6.1.2",
                actions: [new ActionItem()->label('View updates')->href(cp_url('utilities/updates'))],
                notification: $this->notification('Critical updates available'),
            ),
            session(self::FIXED)
                ? $this->check(
                    'fixable',
                    'Failed, with an action that fixes it',
                    HealthCheckStatus::Passed,
                    'Fixed. Run the checks to break it again.',
                    notification: $this->notification('Search index out of date'),
                )
                : $this->check(
                    'fixable',
                    'Failed, with an action that fixes it',
                    HealthCheckStatus::Failed,
                    'The search index is out of date. Once the action succeeds, the check runs again and moves to **Passed**.',
                    actions: [
                        new ActionItem()
                            ->label('Rebuild index')
                            ->icon('arrows-rotate')
                            ->variant(ButtonVariant::Primary->value)
                            ->action($this->post('fix'))
                            ->feedback(['success' => ['message' => 'Rebuilt']]),
                    ],
                    notification: $this->notification('Search index out of date'),
                ),
            $this->check(
                'failing-action',
                'Failed, with an action that doesn’t work',
                HealthCheckStatus::Failed,
                'No database backup has completed in the last 24 hours.',
                actions: [
                    new ActionItem()
                        ->label('Back up now')
                        ->action($this->post('fail'))
                        ->feedback(['error' => ['message' => 'Backup failed']]),
                ],
                notification: $this->notification('Database backup overdue', enabled: false),
            ),
            $this->check(
                'every-action',
                'Failed, with every kind of action',
                HealthCheckStatus::Failed,
                'Enough buttons to wrap on a narrow screen.',
                actions: [
                    new ActionItem()->label('Link')->href(cp_url('workbench/health/all')),
                    new ActionItem()->label('Link with icon')->icon('gear')->href(cp_url('workbench/health/all')),
                    new ActionItem()->label('External link')->icon('arrow-up-right-from-square')->href('https://craftcms.com/docs')->external(true),
                    new ActionItem()->label('Copy command')->icon('custom-icons/clone-dashed')
                        ->action(['type' => 'clipboard', 'value' => 'php artisan queue:work'])
                        ->feedback(['success' => ['message' => 'Copied']]),
                    new ActionItem()->label('Confirm first')->variant(ButtonVariant::Danger->value)
                        ->action([...$this->post('fail'), 'confirm' => 'Are you sure you want to do this?']),
                    new ActionItem()->label('Disabled')->disabled(true)->action($this->post('fail')),
                ],
            ),
            $this->check(
                'long',
                'Failed, with a name long enough to wrap onto a second line on a narrow screen, and every kind of formatting in its message',
                HealthCheckStatus::Failed,
                <<<'MD'
                Visitors can see error details, including **stack traces** and *environment information*. Set `APP_DEBUG=false` in production, then read [the docs](https://craftcms.com/docs).

                1. Edit the `.env` file.
                2. Clear the config cache.

                ```
                php artisan config:clear
                ```

                /var/www/html/storage/framework/cache/data/a-path-without-any-spaces-that-is-too-long-to-fit-on-one-line/0123456789abcdef0123456789abcdef

                <strong>HTML is escaped.</strong>
                MD,
                notification: $this->notification('Debug mode on in production'),
            ),
        ];
    }

    /** @return list<Check> */
    private function unknown(): array
    {
        return [
            $this->check(
                'unreachable',
                'Couldn’t run',
                HealthCheckStatus::Unknown,
                'Couldn’t run the check: Craft’s updates API couldn’t be reached.',
                notification: $this->notification('Critical updates available'),
            ),
            $this->check(
                'unreachable-without-notification',
                'Couldn’t run, without a notification',
                HealthCheckStatus::Unknown,
                'Couldn’t run the check: SQLSTATE[HY000] [2002] Connection refused',
                nextCheck: now()->addMinutes(5),
            ),
        ];
    }

    /** @return list<Check> */
    private function pending(): array
    {
        return [
            $this->check(
                'pending',
                'Not checked yet',
                message: 'Checks that the queue is running. This is the check’s description.',
                notification: $this->notification('Queue stopped'),
                nextCheck: now()->addMinute(),
            ),
            $this->check(
                'pending-notification-off',
                'Not checked yet, with its notification off',
                message: 'Checks that the site’s certificate isn’t about to expire.',
                notification: $this->notification('Certificate expiring', enabled: false),
            ),
            $this->check('pending-bare', 'Not checked yet, with only a name'),
        ];
    }

    /** @return list<Check> */
    private function passed(): array
    {
        return [
            $this->check(
                'passed',
                'Passed',
                HealthCheckStatus::Passed,
                'No critical updates are available.',
                notification: $this->notification('Critical updates available'),
            ),
            $this->check(
                'passed-notification-off',
                'Passed, with its notification off',
                HealthCheckStatus::Passed,
                'Debug mode is off, or this isn’t production.',
                notification: $this->notification('Debug mode on in production', enabled: false),
                dateChecked: now()->subMonths(3),
                nextCheck: now()->addMonths(3)->startOfQuarter(),
            ),
            $this->check('passed-bare', 'Passed, without a message or notification', HealthCheckStatus::Passed),
        ];
    }

    /**
     * Builds a check as {@see Health::checks()} does. One without a status hasn’t run yet.
     *
     * @param  list<ActionItem>  $actions
     * @param  array{label: string, enabled: bool, editUrl: string|null}|null  $notification
     * @return Check
     */
    private function check(
        string $handle,
        string $label,
        ?HealthCheckStatus $status = null,
        string $message = '',
        array $actions = [],
        ?array $notification = null,
        ?CarbonInterface $dateChecked = null,
        ?CarbonInterface $nextCheck = null,
    ): array {
        return [
            'handle' => "workbench:{$handle}",
            'label' => $label,
            'status' => $status->value ?? 'pending',
            'statusLabel' => $status?->label() ?? 'Not checked yet',
            'messageHtml' => Markdown::parse(Html::encode($message)),
            'dateChecked' => $status !== null ? ($dateChecked ?? now())->format(DATE_ATOM) : null,
            'nextCheck' => ($nextCheck ?? now()->addDay()->startOfDay())->format(DATE_ATOM),
            'actions' => array_map(fn (ActionItem $action): array => $action->toArray(), $actions),
            'notification' => $notification,
        ];
    }

    /**
     * Every notification links to a real type’s settings, so its slideout opens.
     *
     * @return array{label: string, enabled: bool, editUrl: string}
     */
    private function notification(string $label, bool $enabled = true): array
    {
        return [
            'label' => $label,
            'enabled' => $enabled,
            'editUrl' => route('craft.cp.settings.notifications.edit', ['typeHandle' => CriticalUpdatesNotificationType::handle()]),
        ];
    }

    /**
     * @param  Check  $check
     * @return Check
     */
    private function withoutEditUrl(array $check): array
    {
        if ($check['notification'] !== null) {
            $check['notification']['editUrl'] = null;
        }

        return $check;
    }

    /** @return array{type: string, method: string, url: string} */
    private function post(string $action): array
    {
        return ['type' => 'http', 'method' => 'POST', 'url' => cp_url("workbench/health-actions/{$action}")];
    }
}
