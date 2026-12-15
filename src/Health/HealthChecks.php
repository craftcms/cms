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
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Query;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Runs health checks, keeps their latest results, and sends their notifications when they fail.
 *
 * A failed check doesn’t repeat its notification. It sends it again when its message changes, when it’s still failing
 * after the check’s {@see HealthCheckInterface::remindAfter()}, or when it fails again after passing. A check that
 * cannot determine the status preserves its previous failure state.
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
        $handle = $type::handle();

        // The scheduler and the Health utility can trigger the same check at once; lock per check so overlapping runs
        // serialize and cannot send duplicate notifications or overwrite newer results
        return Cache::lock("health-check:$handle", 600)->block(120, fn (): HealthCheckResult => $this->runAndSave($type, $handle));
    }

    /**
     * @param  class-string<HealthCheckInterface>  $type
     */
    private function runAndSave(string $type, string $handle): HealthCheckResult
    {
        $result = $this->runCheck($type);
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
                // Scheduled runs start on the minute, but sending can take a few seconds longer one run than the next
                || ($remindAfter !== null && DateTimeHelper::toDateTime($dateNotified) <= now()->sub($remindAfter)->endOfMinute())
            )
        ) {
            $dateNotified = $type::notificationType() !== null && $this->sendNotification($type, $result)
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
     * Sends a failed check’s notification, reporting an error that kept it from reaching anyone, so the result is still
     * saved and the next run sends it again. Once it reaches anyone through a channel, it counts as sent, and a channel
     * that failed gets it with the next reminder.
     *
     * @param  class-string<HealthCheckInterface>  $type
     */
    private function sendNotification(string $type, HealthCheckResult $result): bool
    {
        try {
            return $this->notifications->send(new HealthCheckFailed($type, $result));
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Runs a check, recording any thrown exception as an Unknown status.
     *
     * @param  class-string<HealthCheckInterface>  $type
     */
    private function runCheck(string $type): HealthCheckResult
    {
        try {
            // Checks run in the primary site’s language, so a failure’s message, and the fingerprint that tells whether
            // it changed, don’t depend on who ran it
            $language = Sites::getPrimarySite()->getLanguage();

            return I18N::withLocale($language, null, fn (): HealthCheckResult => app($type)->run());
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
