<?php

declare(strict_types=1);

namespace CraftCms\Cms\Database\Scrub;

use Closure;
use CraftCms\Cms\Database\Scrub\Contracts\ScrubberInterface;
use CraftCms\Cms\Support\Str;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Hash;

/**
 * Runs the registered scrubbers against a database.
 *
 * @since 6.0.0
 */
#[Singleton]
readonly class Scrub
{
    public function __construct(
        private Scrubbers $scrubbers,
    ) {}

    /**
     * Returns the operations each scrubber will perform, keyed by the scrubber’s name.
     *
     * Scrubbers with nothing to do are left out.
     *
     * @return array<string, list<string>>
     */
    public function plan(Connection $connection): array
    {
        $context = $this->context($connection);
        $plan = [];

        foreach ($this->scrubbers() as $scrubber) {
            $operations = $scrubber->operations($context);

            if ($operations !== []) {
                // Scrubbers can share a display name, so their operations are combined
                $plan[$scrubber::displayName()] = [...$plan[$scrubber::displayName()] ?? [], ...$operations];
            }
        }

        return $plan;
    }

    /**
     * Runs every scrubber against the given connection.
     *
     * @param  (Closure(string $name, Closure(): void $scrub): void)|null  $each  Called for each scrubber with its name and a callback that runs it.
     */
    public function run(Connection $connection, ?Closure $each = null): void
    {
        $context = $this->context($connection);
        $each ??= fn (string $name, Closure $scrub) => $scrub();

        foreach ($this->scrubbers() as $scrubber) {
            $each($scrubber::displayName(), fn () => $scrubber->scrub($context));
        }
    }

    /**
     * @return list<ScrubberInterface>
     */
    private function scrubbers(): array
    {
        return $this->scrubbers->types()
            ->map(fn (string $type) => app($type))
            ->values()
            ->all();
    }

    private function context(Connection $connection): ScrubContext
    {
        return new ScrubContext(
            connection: $connection,
            unknownPasswordHash: Hash::make(Str::random(64)),
            randomToken: Str::random(32),
        );
    }
}
