<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Assets;

use CraftCms\Cms\Asset\AssetsHelper;
use CraftCms\Cms\Cp\Enums\Theme;
use CraftCms\Cms\Http\Middleware\SetHeaders;
use CraftCms\Cms\Http\RespondsWithFlash;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
readonly class IconController
{
    use RespondsWithFlash;

    /**
     * Only browsers may cache icons, as {@see SetHeaders} requires for control panel responses, since they’re sent
     * with the session cookie.
     */
    private const array HEADERS = [
        'Content-Type' => 'image/svg+xml',
        'Cache-Control' => 'private, max-age=31536000',
    ];

    public function __invoke(Request $request, ?string $extension = null): Response
    {
        // Files without an extension get a blank icon. Browsers cache icons under the URL, so a request body mustn't
        // pick the icon.
        $extension = $request->query('extension', $extension) ?? '';
        $dark = $request->query('theme') === Theme::Dark->value;

        try {
            $svg = AssetsHelper::iconSvg(
                is_string($extension) ? $extension : throw new InvalidArgumentException('Invalid file extension.'),
                $dark,
            );
        } catch (InvalidArgumentException) {
            // A blank icon still shows in place of the thumbnail
            return response(AssetsHelper::iconSvg('', $dark), Response::HTTP_BAD_REQUEST, [
                'Content-Type' => 'image/svg+xml',
            ]);
        }

        // iconSvg() may return a file path when the icon is already cached on disk
        if (is_file($svg)) {
            // File responses are public by default, which replaces the `private` directive
            return response()->file($svg, self::HEADERS)->setPrivate();
        }

        return response($svg, headers: self::HEADERS);
    }
}
