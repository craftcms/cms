<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Utilities;

use CraftCms\Cms\Cp\Enums\TableAppearance;
use CraftCms\Cms\Cp\Enums\TableSpacing;
use CraftCms\Cms\Deprecator\Deprecator;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Utility\Utilities;
use CraftCms\Cms\Utility\Utilities\DeprecationErrors;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
readonly class DeprecationErrorsController
{
    use RespondsWithFlash;

    public function __construct(
        Utilities $utilitiesService,
        private Deprecator $deprecator
    ) {
        if (! $utilitiesService->checkAuthorization(DeprecationErrors::class)) {
            abort(403, 'User is not authorized to perform this action.');
        }
    }

    /**
     * The steps leading up to a deprecation warning, latest first.
     */
    public function show(int $logId): CpScreenResponse
    {
        $log = $this->deprecator->getLogById($logId) ?? abort(404);
        $traces = $log->traces ?? [];
        $count = count($traces);

        $rows = array_map(function (array $trace, int $index) use ($log, $count): array {
            $call = $index === 0
                ? sprintf('<strong>%s</strong> %s', t('Deprecation error:'), $log->jsonSerialize()['message'])
                : Html::tag('code', self::callHtml($trace));

            if (! empty($trace['file'])) {
                $call .= Html::tag('div', t('Called from {location}', [
                    'location' => Html::tag('code', Str::replace('/', '/<wbr>', Html::encode($trace['file'])).':'.($trace['line'] ?? '')),
                ]), ['class' => 'text-quiet']);
            }

            return [
                'step' => $count - $index,
                'call' => ['html' => $call],
            ];
        }, $traces, array_keys($traces));

        return new CpScreenResponse()
            ->title(t('Stack Trace'))
            ->ui(Ui::make([
                MarkdownContent::make('intro', t('Steps leading up to the deprecation error:'))->displayInPane(false),
                Table::make('traces')
                    ->columns([
                        ['key' => 'step', 'label' => t('Step'), 'thin' => true, 'headerSrOnly' => true],
                        ['key' => 'call', 'label' => t('Call'), 'wrap' => true, 'headerSrOnly' => true],
                    ])
                    ->rows($rows)
                    ->appearance(TableAppearance::Aligned)
                    ->spacing(TableSpacing::Compact),
            ]));
    }

    public function destroy(int $logId): Response
    {
        $success = $this->deprecator->deleteLogById($logId);
        if (! $success) {
            return $this->asFailure(t('Could not remove deprecation error.'));
        }

        return $this->asSuccess(t('Deprecation error removed.'));
    }

    public function destroyAll(): Response
    {
        $success = $this->deprecator->deleteAllLogs();
        if (! $success) {
            return $this->asFailure(t('Could not remove deprecation errors.'));
        }

        return $this->asSuccess(t('Deprecation errors removed.'));
    }

    /** @param array<string, mixed> $trace */
    private static function callHtml(array $trace): string
    {
        $class = $trace['objectClass'] ?? $trace['class'] ?? null;
        $prefix = $class ? Str::replace('\\', '\\<wbr>', Html::encode($class)).'::<wbr>' : '';

        return $prefix.Html::encode(($trace['method'] ?? '').'('.($trace['args'] ?? '').')');
    }
}
