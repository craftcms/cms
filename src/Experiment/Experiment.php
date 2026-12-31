<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment;

use Closure;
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
    /**
     * @param  string|null  $description  What the experiment does, as one paragraph of Markdown. Only inline code,
     *                                    emphasis and bold are shown.
     * @param  array<string, string>  $links  Links shown with the experiment, such as to its documentation or where to
     *                                        share feedback, keyed by their labels.
     * @param  (Closure(): ?string)|null  $uninstallBlocker  Returns why the experiment can’t be uninstalled right now,
     *                                                       such as work still running against its tables, or `null` when it can be.
     */
    public function __construct(
        public string $handle,
        public string $name,
        public ?string $description = null,
        public array $links = [],
        public ?string $migrationsPath = null,
        public ?Closure $uninstallBlocker = null,
    ) {
        // Up to 244 characters, so its `experiment:{handle}` track fits the 255-character track column
        if (! preg_match('/^[a-z][a-zA-Z0-9_-]{0,243}\z/', $handle)) {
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
