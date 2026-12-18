<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment;

use InvalidArgumentException;

/**
 * An unfinished feature that admins can install from Settings → Experiments, in development environments only.
 *
 * Installing an experiment runs the migrations in its `migrationsPath` on their own `experiment:{handle}` track, and
 * uninstalling it rolls them back, so every one of them needs a `down()` method that undoes it.
 *
 * @since 6.0.0
 */
readonly class Experiment
{
    public function __construct(
        public string $handle,
        public string $name,
        public ?string $description = null,
        public ?string $feedbackUrl = null,
        public ?string $migrationsPath = null,
    ) {
        if (! preg_match('/^[a-z][a-zA-Z0-9_-]*$/', $handle)) {
            throw new InvalidArgumentException("Invalid experiment handle [$handle].");
        }
    }

    /**
     * Returns the migration track the experiment’s migrations are recorded on.
     */
    public function track(): string
    {
        return "experiment:$this->handle";
    }
}
