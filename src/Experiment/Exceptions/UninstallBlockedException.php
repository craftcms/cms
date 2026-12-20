<?php

declare(strict_types=1);

namespace CraftCms\Cms\Experiment\Exceptions;

use RuntimeException;

/**
 * Thrown when an experiment can’t be uninstalled yet. Its message says why, for the admin who tried.
 *
 * @internal
 *
 * @since 6.0.0
 */
class UninstallBlockedException extends RuntimeException {}
