<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Settings;

use CraftCms\Cms\Config\GeneralConfig;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Experiment\Exceptions\UninstallBlockedException;
use CraftCms\Cms\Experiment\Experiment;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Html;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Lets admins install and uninstall experiments.
 *
 * @since 6.0.0
 */
readonly class ExperimentsSettingsController
{
    use RespondsWithFlash;

    public function __construct(
        private Experiments $experiments,
        private GeneralConfig $generalConfig,
    ) {}

    public function index(): CpScreenResponse
    {
        return new CpScreenResponse()
            ->title(t('Experiments'))
            ->crumbs([
                new ActionItem()->label(t('Settings'))->href(route('craft.cp.settings.index')),
                new ActionItem()->label(t('Experiments')),
            ])
            ->inertiaPage('settings/Experiments', [
                'experiments' => fn (): array => array_values(array_map($this->info(...), $this->experiments->all())),
                'readOnly' => ! $this->generalConfig->allowAdminChanges,
            ]);
    }

    public function install(string $handle): Response
    {
        $experiment = $this->experiment($handle);

        try {
            $this->experiments->install($handle);
        } catch (Throwable $e) {
            Log::error("Couldn’t install the “{$handle}” experiment: {$e->getMessage()}");
            report($e);

            return $this->asFailure(t('Couldn’t install the “{name}” experiment.', ['name' => $experiment->name]));
        }

        return $this->asSuccess(t('“{name}” installed.', ['name' => $experiment->name]), [
            'experiment' => $this->info($experiment),
        ]);
    }

    public function uninstall(string $handle): Response
    {
        $experiment = $this->experiment($handle);

        try {
            $this->experiments->uninstall($handle);
        } catch (UninstallBlockedException $e) {
            return $this->asFailure($e->getMessage());
        } catch (Throwable $e) {
            Log::error("Couldn’t uninstall the “{$handle}” experiment: {$e->getMessage()}");
            report($e);

            return $this->asFailure(t('Couldn’t uninstall the “{name}” experiment.', ['name' => $experiment->name]));
        }

        return $this->asSuccess(t('“{name}” uninstalled.', ['name' => $experiment->name]), [
            'experiment' => $this->info($experiment),
        ]);
    }

    /**
     * @return array{handle: string, name: string, descriptionHtml: string|null, links: list<array{label: string, url: string}>, hasMigrations: bool, isInstalled: bool}
     */
    private function info(Experiment $experiment): array
    {
        return [
            'handle' => $experiment->handle,
            'name' => $experiment->name,
            // Encoded first so any HTML in it stays text, keeping only inline formatting
            'descriptionHtml' => $experiment->description !== null
                ? strip_tags(Html::decodeDoubles(Markdown::parseParagraph(Html::encode($experiment->description))), '<code><em><strong>')
                : null,
            'links' => array_map(
                fn (string $label, string $url): array => ['label' => $label, 'url' => $url],
                array_keys($experiment->links),
                array_values($experiment->links),
            ),
            'hasMigrations' => $experiment->migrationsPath !== null,
            'isInstalled' => $this->experiments->isInstalled($experiment->handle),
        ];
    }

    private function experiment(string $handle): Experiment
    {
        return $this->experiments->get($handle) ?? abort(404);
    }
}
