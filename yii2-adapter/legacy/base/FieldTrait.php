<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\base;

use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use DateTime;

/**
 * FieldTrait implements the common methods and properties for field classes.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 * @deprecated 6.0.0 extend {@see \CraftCms\Cms\Field\Field} instead.
 * @phpstan-ignore-next-line
 */
trait FieldTrait
{
    /**
     * @var string|null The field’s name
     */
    public ?string $name = null;

    /**
     * @var string|null The field’s handle
     */
    public ?string $handle = null;

    /**
     * @var string|null The field’s context
     */
    public ?string $context = null;

    /**
     * @var string|null The field’s instructions
     */
    public ?string $instructions = null;

    /**
     * @var string|null The field’s default tip text
     * @since 5.12.0
     */
    public ?string $tip = null;

    /**
     * @var string|null The field’s default warning text
     * @since 5.12.0
     */
    public ?string $warning = null;

    /**
     * @var bool Whether the field's values should be registered as search keywords on the elements.
     */
    public bool $searchable = false;

    /**
     * @var string|null The `aria-describedby` attribute value that should be set on the focusable input(s).
     * @see FieldInterface::getInputHtml()
     * @since 3.7.24
     */
    public ?string $describedBy = null;

    /**
     * @var string The field’s translation method
     * @phpstan-var value-of<TranslationMethod>
     */
    public string $translationMethod = TranslationMethod::None->value;

    /**
     * @var string|null The field’s translation key format, if [[translationMethod]] is "custom"
     */
    public ?string $translationKeyFormat = null;

    /**
     * @var string|null The field’s previous handle
     */
    public ?string $oldHandle = null;

    /**
     * @var array|null The field’s previous settings
     * @since 3.1.2
     */
    public ?array $oldSettings = null;

    /**
     * @var string|null The field's UID
     */
    public ?string $uid = null;

    /**
     * @var bool|null Whether the field is required in the field layout it was fetched from
     * @deprecated in 4.1.4. [[\CraftCms\Cms\FieldLayout\LayoutElements\BaseField::$required]] should be used instead
     */
    public ?bool $required = null;

    /**
     * @var DateTime|null The date that the field was trashed
     * @since 5.3.0
     */
    public ?DateTime $dateDeleted = null;

    /**
     * @var CustomField|null The field layout element
     * @since 5.0.0
     */
    public ?CustomField $layoutElement = null;

    /**
     * @var bool Whether the field is being displayed statically.
     * @since 5.7.0
     */
    public bool $static = false;
}
