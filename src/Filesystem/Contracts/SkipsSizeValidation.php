<?php

declare(strict_types=1);

namespace CraftCms\Cms\Filesystem\Contracts;

/**
 * Uploaders that implement this interface aren’t required to return files with the size that the upload session
 * started with, such as uploaders for services that transcode videos as they’re received.
 *
 * Upload handlers authorize uploads, and enforce limits such as the maximum upload size, based on that size, so the
 * uploader must keep clients from uploading more than they declared.
 *
 * @since 6.0.0
 */
interface SkipsSizeValidation extends Uploader {}
