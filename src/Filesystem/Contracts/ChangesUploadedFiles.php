<?php

declare(strict_types=1);

namespace CraftCms\Cms\Filesystem\Contracts;

/**
 * Marks an uploader whose storage can change files as they're uploaded, such as a video service that transcodes them.
 *
 * Craft normally rejects a completed upload whose file size differs from the size given when the upload started.
 * Uploads through uploaders with this interface skip that check, so the uploader is responsible for the file it
 * returns from `complete()`.
 *
 * @since 6.0.0
 */
interface ChangesUploadedFiles extends Uploader {}
