<?php

declare(strict_types=1);

namespace CraftCms\Cms\Health;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Health\Contracts\HealthCheckInterface;
use CraftCms\Cms\Health\Data\HealthCheckResult;
use CraftCms\Cms\Health\Enums\HealthCheckStatus;
use CraftCms\Cms\Health\Notifications\HealthCheckFailed;
use CraftCms\Cms\Notification\Notifications;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Runs health checks, keeps their latest results, and sends their notifications when they fail.
 *
 * A failed check doesn’t repeat its notification. It sends it again when its message changes, when it’s still failing
 * after the check’s {@see HealthCheckInterface::remindAfter()}, or when it fails again after passing. A check that
 * couldn’t tell leaves things as they were.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class HealthChecks
{
    public function __construct(
        private HealthCheckTypes $healthCheckTypes,
        private Notifications $notifications,
    ) {}

    /** Runs every registered check. */
    public function runAll(): void
    {
        foreach ($this->healthCheckTypes->types() as $type) {
            $this->run($type);
        }
    }

    /**
     * Runs a check, saves its result, and sends its notification when needed.
     *
     * @param  class-string<HealthCheckInterface>  $type
     */
    public function run(string $type): HealthCheckResult
    {
        $result = $this->runCheck($type);
        $handle = $type::handle();
        $previous = $this->results()->get($handle);

        // A check that couldn’t run keeps its last failure, so it isn’t sent again once the check runs
        $fingerprint = match ($result->status) {
            HealthCheckStatus::Passed => null,
            HealthCheckStatus::Failed => hash('xxh128', (string) $result->message),
            HealthCheckStatus::Unknown => $previous?->fingerprint,
        };
        $dateNotified = $result->status === HealthCheckStatus::Passed ? null : $previous?->dateNotified;
        $remindAfter = $type::remindAfter();

        if (
            $result->status === HealthCheckStatus::Failed
            && (
                $fingerprint !== $previous?->fingerprint
                || $dateNotified === null
                || ($remindAfter !== null && DateTimeHelper::toDateTime($dateNotified) < now()->sub($remindAfter))
            )
        ) {
            $dateNotified = $type::notificationType() !== null && $this->notifications->send(new HealthCheckFailed($type, $result))
                ? Query::prepareDateForDb(now())
                : null;
        }

        DB::table(Table::HEALTHCHECKS)->upsert([
            'handle' => $handle,
            'status' => $result->status->value,
            'message' => $result->message,
            'actions' => $result->actions !== [] ? Json::encode(array_map(fn (ActionItem $action): array => $action->toArray(), $result->actions)) : null,
            'fingerprint' => $fingerprint,
            'dateChecked' => Query::prepareDateForDb(now()),
            'dateNotified' => $dateNotified,
        ], ['handle']);

        return $result;
    }

    /**
     * Runs a check, reporting a check that throws as one that couldn’t tell.
     *
     * @param  class-string<HealthCheckInterface>  $type
     */
    private function runCheck(string $type): HealthCheckResult
    {
        try {
            return app($type)->run();
        } catch (Throwable $exception) {
            report($exception);

            return new HealthCheckResult(HealthCheckStatus::Unknown, t('Couldn’t run the check: {error}', ['error' => $exception->getMessage()]));
        }
    }

    /**
     * Returns the checks’ latest results, indexed by handle.
     *
     * @return Collection<string, stdClass>
     */
    public function results(): Collection
    {
        return DB::table(Table::HEALTHCHECKS)->get()->keyBy('handle');
    }
}
