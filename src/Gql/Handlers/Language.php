<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql\Handlers;

use CraftCms\Cms\Gql\GqlHelper;
use Override;

/**
 * Replaces the `language` argument with the IDs of the schema’s allowed sites that use the given language(s).
 *
 * @since 6.0.0
 */
class Language extends ArgumentHandler
{
    #[Override]
    protected string $argumentName = 'language';

    #[Override]
    public function handleArgumentCollection(array $argumentList = []): array
    {
        $argumentList['siteId'] = $this->handleArgument($argumentList[$this->argumentName]);
        unset($argumentList[$this->argumentName]);

        return $argumentList;
    }

    protected function handleArgument(mixed $argumentValue): mixed
    {
        $languages = (array) $argumentValue;

        if ($not = (strtolower((string) reset($languages)) === 'not')) {
            array_shift($languages);
        }

        $siteIds = [];

        foreach (GqlHelper::getAllowedSites() as $site) {
            if (in_array($site->language, $languages, true) === ! $not) {
                $siteIds[] = $site->id;
            }
        }

        // If we're left with nothing, create a value that will hopefully net 0 results.
        // An empty array would make eager-loaded relation fields fall back to the source element's site.
        return $siteIds ?: [99999];
    }
}
