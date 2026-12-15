<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql\handlers;

use craft\gql\base\ArgumentHandler;
use craft\helpers\Gql as GqlHelper;

/**
 * Class Language
 *
 * Replaces the `language` argument with the IDs of the schema’s allowed sites that use the given language(s).
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.7
 */
class Language extends ArgumentHandler
{
    protected string $argumentName = 'language';

    /**
     * @inheritdoc
     */
    public function handleArgumentCollection(array $argumentList = []): array
    {
        $argumentList['siteId'] = $this->handleArgument($argumentList[$this->argumentName]);
        unset($argumentList[$this->argumentName]);

        return $argumentList;
    }

    /**
     * @inheritdoc
     */
    protected function handleArgument($argumentValue): mixed
    {
        $languages = (array)$argumentValue;

        if ($not = (strtolower((string)reset($languages)) === 'not')) {
            array_shift($languages);
        }

        $siteIds = [];

        foreach (GqlHelper::getAllowedSites() as $site) {
            if (in_array($site->language, $languages, true) === !$not) {
                $siteIds[] = $site->id;
            }
        }

        // If we're left with nothing, create a value that will hopefully net 0 results.
        return $siteIds ?: [99999];
    }
}
