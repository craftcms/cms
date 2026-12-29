<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\search;

use yii\base\BaseObject;

/**
 * Search Query Term class
 * Represents a term in the search query.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class SearchQueryTerm extends BaseObject
{
    public ?bool $subLeft = null;

    public ?bool $subRight = null;

    public ?bool $exclude = null;

    public ?bool $exact = null;

    public ?string $attribute = null;

    public ?string $term = null;

    public bool $phrase = false;
}
