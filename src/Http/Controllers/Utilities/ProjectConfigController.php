<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\ProjectConfig\Exceptions\BusyResourceException;
use CraftCms\Cms\ProjectConfig\Exceptions\ProjectConfigWriteException;
use CraftCms\Cms\ProjectConfig\Exceptions\StaleResourceException;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Utility\Utilities;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;
use ZipArchive;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class ProjectConfigController
{
    use RespondsWithFlash;

    public function __construct(Utilities $utilities)
    {
        if (! $utilities->checkAuthorization(Utilities\ProjectConfig::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    public function diff(Request $request): string
    {
        return ProjectConfigHelper::diff($request->boolean('invert'));
    }

    public function rebuild(ProjectConfig $projectConfig, Request $request): Response
    {
        abort_if($projectConfig->readOnly, 403, 'Rebuilding the project config is not allowed while it’s in read-only mode.');

        $projectConfig->rebuild();

        if ($request->inertia()) {
            Flash::success(t('Project config rebuilt successfully.'));

            return back();
        }

        return $this->asSuccess(t('Project config rebuilt successfully.'));
    }

    public function discard(ProjectConfig $projectConfig): Response
    {
        abort_if($projectConfig->readOnly, 403, 'Discarding external project config changes is not allowed while the project config is in read-only mode.');

        try {
            $projectConfig->regenerateExternalConfig();
        } catch (BusyResourceException|StaleResourceException $e) {
            return $this->asFailure($e->getMessage());
        } catch (ProjectConfigWriteException $exception) {
            report($exception);

            return $this->asFailure(t('Project config YAML files can’t be written in this environment.'));
        }

        return $this->asSuccess(t('External project config changes discarded.'));
    }

    public function download(ProjectConfig $projectConfig): Response
    {
        $config = $projectConfig->get();
        $splitConfig = ProjectConfigHelper::splitConfigIntoComponents($config);

        $zip = new ZipArchive;
        $filename = Str::uuid()->toString().'.zip';
        $zipPath = Storage::disk('craft-tmp')->path($filename);

        if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Cannot create zip at '.$zipPath);
        }

        foreach ($splitConfig as $path => $pathConfig) {
            $content = Yaml::dump(ProjectConfigHelper::cleanupConfig($pathConfig), 20, 2, Yaml::DUMP_COMPACT_NESTED_MAPPING);
            $zip->addFromString($path, $content);
        }

        $zip->close();

        $contents = Storage::disk('craft-tmp')->get($filename);

        Storage::disk('craft-tmp')->delete($filename);

        return response()->streamDownload(function () use ($contents): void {
            echo $contents;
        }, 'project.zip', [
            'content-type' => 'application/zip',
        ]);
    }
}
