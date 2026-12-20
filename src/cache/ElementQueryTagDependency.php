<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\cache;

use craft\base\ElementInterface;
use craft\elements\db\ElementQuery;
use yii\caching\TagDependency;

/**
 * ElementQueryTagDependency is used to determine if an entry query’s cache tags have changed.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.7.14
 */
class ElementQueryTagDependency extends TagDependency
{
    /**
     * @param ElementQuery<covariant array-key, covariant ElementInterface>|null $elementQuery
     */
    public function __construct(public ?ElementQuery $elementQuery, array $config = [])
    {
        parent::__construct($config);
    }

    public function __sleep(): array
    {
        return ['tags', 'data', 'reusable'];
    }

    protected function generateDependencyData($cache)
    {
        if ($this->elementQuery) {
            $this->tags = array_unique(array_merge($this->tags, $this->elementQuery->getCacheTags()));
        }
        return parent::generateDependencyData($cache);
    }
}
