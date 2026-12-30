<?php

declare(strict_types=1);

namespace CraftCms\Cms\Asset\Exceptions;

/**
 * Thrown when an image file’s contents are invalid, rather than when processing it fails.
 *
 * @since 6.0.0
 */
class MalformedImageException extends ImageException {}
