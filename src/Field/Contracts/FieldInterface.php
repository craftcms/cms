<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Contracts;

use CraftCms\Cms\Component\Concerns\SavableComponent;
use CraftCms\Cms\Component\Contracts\Chippable;
use CraftCms\Cms\Component\Contracts\ConfigurableComponentInterface;
use CraftCms\Cms\Component\Contracts\CpEditable;
use CraftCms\Cms\Component\Contracts\Grippable;
use CraftCms\Cms\Component\Contracts\SavableComponentInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Enums\AttributeStatus;
use CraftCms\Cms\Element\Queries\Contracts\ElementQueryInterface;
use CraftCms\Cms\Field\Conditions\Contracts\FieldConditionRuleInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Field;
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Validation\Contracts\Validatable;
use DateTimeInterface;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InputObjectField;
use GraphQL\Type\Definition\Type;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;

/**
 * FieldInterface defines the common interface to be implemented by field classes.
 * A class implementing this interface should also use {@see SavableComponent} and extend {@see Field}.
 *
 * @phpstan-import-type FieldDefinitionConfig from FieldDefinition
 * @phpstan-import-type InputObjectFieldConfig from InputObjectField
 */
interface FieldInterface extends Chippable, ConfigurableComponentInterface, CpEditable, Grippable, SavableComponentInterface, Validatable
{
    /** @var string|null The field’s name */
    public ?string $name { get; set; }

    /** @var string|null The field’s handle */
    public ?string $handle { get; set; }

    /** @var string|null The field’s context */
    public ?string $context { get; set; }

    /** @var string|null The field’s instructions */
    public ?string $instructions { get; set; }

    /** @var string|null The field’s default tip text */
    public ?string $tip { get; set; }

    /** @var string|null The field’s default warning text */
    public ?string $warning { get; set; }

    /** @var bool Whether the field's values should be registered as search keywords on the elements. */
    public bool $searchable { get; set; }

    /**
     * @var string|null The `aria-describedby` attribute value that should be set on the focusable input(s).
     *
     * @see FieldInterface::uiControl()
     */
    public ?string $describedBy { get; set; }

    /** @var string The field’s translation method */
    public string $translationMethod {
        get;
        set(string|TranslationMethod $value);
    }

    /** @var string|null The field’s translation key format, if [[translationMethod]] is "custom" */
    public ?string $translationKeyFormat { get; set; }

    /** @var string|null The field’s previous handle */
    public ?string $oldHandle { get; set; }

    /** @var array<string, mixed>|null The field’s previous settings */
    public ?array $oldSettings { get; set; }

    /** @var string|null The field's UID */
    public ?string $uid { get; set; }

    /** @var DateTimeInterface|null The date that the field was trashed */
    public ?DateTimeInterface $dateDeleted { get; set; }

    /** @var CustomField|null The field layout element */
    public ?CustomField $layoutElement { get; set; }

    /** @var bool Whether the field is being displayed statically. */
    public bool $static { get; set; }

    /**
     * Returns the field type’s SVG icon.
     *
     * The returned icon can be a system icon’s name (e.g. `'whiskey-glass-ice'`),
     * the path to an SVG file, or raw SVG markup.
     *
     * System icons can be found in `cms-assets/resources/icons/solid/`.
     */
    public static function icon(): string;

    /**
     * Returns whether the field can be included multiple times within a field layout.
     */
    public static function isMultiInstance(): bool;

    /**
     * Returns whether the field can be marked as required.
     */
    public static function isRequirable(): bool;

    /**
     * Returns which translation methods the field supports.
     *
     * This method should return an array with at least one of the following values:
     * - 'none' (values will always be copied to other sites)
     * - 'language' (values will be copied to other sites with the same language)
     * - 'site' (values will never be copied to other sites)
     * - 'custom' (values will be copied/not copied depending on a custom translation key)
     *
     * @return TranslationMethod[]
     *
     * @see getTranslationKey()
     */
    public static function supportedTranslationMethods(): array;

    /**
     * Returns the PHPDoc type this field’s values will have.
     *
     * It will be used by the generated `CustomFieldBehavior` class.
     *
     * If the values can be of more than one type, return multiple types separated by `|`s.
     *
     * ```php
     * public static function valueType(): string
     * {
     *      return 'int|string';
     * }
     * ```
     */
    public static function phpType(): string;

    /**
     * Returns the DB data type(s) that fields of this type will store within the `elements_sites.content` column.
     *
     * ```php
     * return \CraftCms\Cms\Support\Query::TYPE_STRING;
     * ```
     *
     * Specifying the DB type isn’t strictly necessary, but it enables individual field values to be targeted
     * by functional indexes.
     *
     * If field values will consist of an associative array, each of the array keys can be specified here,
     * so the nested values can receive their own functional indexes.
     *
     * ```php
     * return [
     *     'date' => \CraftCms\Cms\Support\Query::TYPE_DATETIME,
     *     'tz' => \CraftCms\Cms\Support\Query::TYPE_STRING,
     * ];
     * ```
     *
     * If `null` is returned, the field’s values won’t be stored in the `elements_sites.content` column at all.
     * In that case, the field will be solely responsible for storing and retrieving its own values from
     * [[normalizeValue()]] and [[afterElementSave()]]/[[afterElementPropagate()]].
     *
     * @return string|string[]|null The column type(s).
     */
    public static function dbType(): array|string|null;

    /**
     * Applies a condition to the query builder for the given field instances, for a user-provided param value.
     *
     * @param  Builder  $query  The query builder to modify
     * @param  static[]  $instances  The field instances to search
     * @param  mixed  $value  The user-supplied param value
     * @param  ElementQueryInterface  $elementQuery  The element query being executed
     */
    public static function modifyQuery(Builder $query, array $instances, mixed $value, ElementQueryInterface $elementQuery): void;

    /**
     * Returns the orientation the field should use (`ltr` or `rtl`).
     *
     * @param  ElementInterface|null  $element  The element being edited
     */
    public function getOrientation(?ElementInterface $element): string;

    /**
     * Returns whether the field should be shown as translatable in the UI.
     *
     * Note this method has no effect on whether the field’s value will get copied over to other
     * sites when the element is actually getting saved. That is determined by [[getTranslationKey()]].
     *
     * @param  ElementInterface|null  $element  The element being edited
     */
    public function getIsTranslatable(?ElementInterface $element): bool;

    /**
     * Returns the description of this field’s translation support.
     *
     * @param  ElementInterface|null  $element  The element being edited
     */
    public function getTranslationDescription(?ElementInterface $element): ?string;

    /**
     * Returns the field’s translation key, based on a given element.
     *
     * When saving an element on a multi-site Craft install, if `$propagate` is `true` for [[\CraftCms\Cms\Element\Elements::saveElement()]],
     * then `getTranslationKey()` will be called for each custom field and for each site the element should be propagated to.
     * If the method returns the same value as it did for the initial site, then the initial site’s value will be copied over
     * to the target site.
     *
     * @param  ElementInterface  $element  The element being saved
     */
    public function getTranslationKey(ElementInterface $element): string;

    /**
     * Returns whether the field should show a status indicator when modified.
     */
    public function showStatus(): bool;

    /**
     * Returns the status of the field for a given element.
     *
     * If the field has a known status, an array should be returned with two elements:
     *
     * - An {@see AttributeStatus} case
     * - The status label
     *
     * For example:
     *
     * ```php
     * return [AttributeStatus::Modified, 'The field has been modified.');
     * ```
     *
     * @return array{0:AttributeStatus|value-of<AttributeStatus>,1:string}|null
     */
    public function getStatus(ElementInterface $element): ?array;

    /**
     * Returns the input’s ID, which the `<label>`’s `for` attribute should reference.
     */
    public function getInputId(): string;

    /**
     * Returns the input’s label ID.
     */
    public function getLabelId(): string;

    /**
     * Returns whether the field should use a `<fieldset>` + `<legend>` instead of a `<div>` + `<label>`.
     */
    public function useFieldset(): bool;

    /**
     * Returns the UI that lets field layouts override this field’s settings.
     *
     * The UI is shown in the field layout element’s settings, and its values are saved with the field layout and
     * passed to {@see applySettingOverrides()}. Give each control the path of the setting it overrides, such as
     * `defaultValue`. An empty value means the setting isn’t overridden.
     *
     * @param  array<string, mixed>  $overrides  The field layout element’s current setting overrides
     * @return Ui|null The UI, or `null` if the field doesn’t support setting overrides
     */
    public function settingOverridesUi(array $overrides, UiContext $context = new UiContext): ?Ui;

    /**
     * Applies a field layout’s setting overrides to this field instance.
     *
     * Overrides the field doesn’t support or can no longer apply, such as a default value that isn’t one of the
     * field’s options anymore, should be ignored.
     *
     * @param  array<string, mixed>  $overrides  The setting overrides, indexed by the control paths from {@see settingOverridesUi()}
     * @return list<string> The labels of the settings that were overridden
     */
    public function applySettingOverrides(array $overrides): array;

    /**
     * Returns the action menu items contributed by the field when it is used by a custom field layout component.
     *
     * @return list<array<string, mixed>>
     */
    public function getFieldLayoutActionMenuItems(FieldLayoutElementContext $context): array;

    /**
     * Returns the renderer-neutral Control used to edit the field's value.
     */
    public function uiControl(FieldContext $context): Control;

    /**
     * Returns a warning the field itself needs to show, on top of any the
     * field layout author wrote, or `null` when it has nothing to say.
     *
     * For misconfiguration the author can't see from the layout — an Assets
     * field pointed at a volume that no longer exists, say.
     */
    public function uiWarning(?ElementInterface $element = null): ?string;

    /**
     * Rekeys the errors the field added to an element so the element's UI can show each one where it was raised.
     *
     * A field that shows nested elements' fields, such as Matrix, moves their errors from the keys it copied
     * them to onto the paths of the nested controls.
     *
     * @param  array<string, list<string>>  $errors  The element's errors, keyed as {@see ElementInterface::uiErrors()} keys them
     * @return array<string, list<string>>
     */
    public function uiErrors(ElementInterface $element, array $errors): array;

    /**
     * Prepare the field value for validation.
     *
     * Use this method to normalize or transform the value before
     * validation runs (e.g., trimming strings, normalizing slugs).
     */
    public function prepareForElementValidation(mixed $value): mixed;

    /**
     * Returns the validation rules for an element with this field.
     *
     * Rules should be defined in the array syntax required by Laravel's Validator
     *
     * ```php
     * [
     *      'string',
     *      'min:3',
     *      'max:12',
     * ]
     * ```
     *
     * Use `:attribute` in rule messages so the validator can substitute the field label.
     *
     * To register validation rules that should only be enforced for _live_ elements,
     * you can use the `inScenarios()` method to conditionally return rules.
     * to `live`:
     *
     * ```php
     * [
     *       'string',
     *       'min:3',
     *       Rule::when($element->ruleset->inScenarios(\CraftCms\Cms\Element\Validation\ElementRules::SCENARIO_LIVE), ['max:12']),
     *  ]
     * ```
     */
    /** @return array<int, mixed> */
    public function getElementRules(ElementInterface $element): array;

    /**
     * Returns whether the given value should be considered “empty” to a validator.
     *
     * @param  mixed  $value  The field’s value
     * @param  ElementInterface  $element  The element the field is associated with, if there is one
     * @return bool Whether the value should be considered “empty”
     *
     * @see Validator::$isEmpty
     */
    public function isValueEmpty(mixed $value, ElementInterface $element): bool;

    /**
     * Returns the search keywords that should be associated with this field.
     *
     * The keywords can be separated by commas and/or whitespace; it doesn’t really matter. [[\CraftCms\Cms\Search\Search]]
     * will be able to find the individual keywords in whatever string is returned, and normalize them for you.
     *
     * @param  mixed  $value  The field’s value
     * @param  ElementInterface  $element  The element the field is associated with, if there is one
     * @return string A string of search keywords.
     */
    public function getSearchKeywords(mixed $value, ElementInterface $element): string;

    /**
     * Normalizes the field’s value for use.
     *
     * This method is called when the field’s value is first accessed from the element. For example, the first time
     * `element.myFieldHandle` is called from a template, or before [[uiControl()]] is called. Whatever
     * this method returns is what `element.myFieldHandle` will likewise return, and what [[uiControl()]]’s and
     * [[serializeValue()]]’s value arguments will be set to.
     *
     * The value passed into this method will vary depending on the context.
     *
     * - If a new, unsaved element is being edited for the first time (such as an entry within a Quick Post widget
     *   on the Dashboard), the value will be `null`.
     * - If an element is currently being saved, the value will be the field’s POST data.
     * - If an existing element was retrieved from the database, the value will be whatever is stored in the field’s
     *   `content` table column. (Or if the field doesn’t have a `content` table column per [[hasContentColumn()]],
     *   the value will be `null`.)
     * - If the field is being cleared out (e.g. via the `resave:entries` command with `--to :empty:`),
     *   the value will be an empty string (`''`).
     *
     * There are cases where a pre-normalized value could be passed in as well, so be sure to account for that.
     *
     * @param  mixed  $value  The raw field value
     * @param  ElementInterface|null  $element  The element the field is associated with, if there is one
     * @return mixed The prepared field value
     */
    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed;

    /**
     * Normalizes a posted field value for use.
     *
     * This should call [[normalizeValue()]] by default, unless there are any special considerations that
     * need to be made for posted values.
     *
     * @param  mixed  $value  The serialized value
     * @param  ElementInterface|null  $element  The element the field is associated with, if there is one
     * @return mixed The prepared field value
     */
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed;

    /**
     * Serializes the field’s value into a transportable format (either a scalar value or array of scalar values).
     *
     * Whatever this returns should be something [[normalizeValue()]] can handle.
     *
     * @param  mixed  $value  The raw field value
     * @param  ElementInterface|null  $element  The element the field is associated with, if there is one
     * @return mixed The serialized field value
     */
    public function serializeValue(mixed $value, ?ElementInterface $element): mixed;

    /**
     * Serializes the field’s value into a transportable format (either a scalar value or array of scalar values),
     * for database storage.
     *
     * Whatever this returns should be something [[normalizeValue()]] can handle.
     */
    public function serializeValueForDb(mixed $value, ElementInterface $element): mixed;

    /**
     * Copies the field’s value from one element to another.
     */
    public function copyValue(ElementInterface $from, ElementInterface $to): void;

    /**
     * Returns the element condition rule class that should be used for this field.
     *
     * The rule class must be an instance of {@see FieldConditionRuleInterface} and {@see ElementConditionRuleInterface} and/or {@see ElementQueryConditionRuleInterface}.
     *
     * @phpstan-return string|array{class:string}|null
     */
    public function getElementConditionRuleType(): array|string|null;

    /**
     * Returns a SQL expression which extracts the field’s value from the `elements_sites.content` column.
     *
     * > [!NOTE]
     * > This method expects the resulting SQL to be used within a query where the `elements_sites`
     * > table has been explicitly aliased to `elements_sites`, in case the actual table name has a prefix.
     *
     * @param  string|null  $key  The data key to fetch, if this field stores multiple values
     */
    public function getValueSql(?string $key = null): string|Expression|null;

    /**
     * Modifies an element index query.
     *
     * This method will be called whenever an element index is being loaded,
     * which contains a column for this field.
     *
     * @param  ElementQueryInterface  $query  The element query
     */
    public function modifyElementIndexQuery(ElementQueryInterface $query): void;

    /**
     * Sets whether the field is fresh.
     *
     * @param  bool|null  $isFresh  Whether the field is fresh.
     */
    public function setIsFresh(?bool $isFresh = null): void;

    /**
     * Copies the field value from one site to another.
     */
    public function propagateValue(ElementInterface $from, ElementInterface $to): void;

    /**
     * Returns whether the field should be included in the given GraphQL schema.
     */
    public function includeInGqlSchema(GqlSchema $schema): bool;

    /**
     * Returns the GraphQL type to be used for this field type.
     */
    /** @phpstan-return Type|FieldDefinitionConfig */
    public function getContentGqlType(): Type|array;

    /**
     * Returns the GraphQL type to be used as an argument in mutations for this field type.
     */
    /** @phpstan-return Type|InputObjectFieldConfig */
    public function getContentGqlMutationArgumentType(): Type|array;

    /**
     * Returns the GraphQL type to be used as an argument in queries for this field type.
     */
    /** @phpstan-return Type|InputObjectFieldConfig */
    public function getContentGqlQueryArgumentType(): Type|array;

    // Events
    // -------------------------------------------------------------------------

    /**
     * Performs actions before an element is saved.
     *
     * @param  ElementInterface  $element  The element that is about to be saved
     * @param  bool  $isNew  Whether the element is brand new
     * @return bool Whether the element should be saved
     */
    public function beforeElementSave(ElementInterface $element, bool $isNew): bool;

    /**
     * Performs actions after the element has been saved.
     *
     * @param  ElementInterface  $element  The element that was just saved
     * @param  bool  $isNew  Whether the element is brand new
     */
    public function afterElementSave(ElementInterface $element, bool $isNew): void;

    /**
     * Performs actions after the element has been fully saved and propagated to other sites.
     *
     * @param  ElementInterface  $element  The element that was just saved and propagated
     * @param  bool  $isNew  Whether the element is brand new
     */
    public function afterElementPropagate(ElementInterface $element, bool $isNew): void;

    /**
     * Performs actions before an element is deleted.
     *
     * @param  ElementInterface  $element  The element that is about to be deleted
     * @return bool Whether the element should be deleted
     */
    public function beforeElementDelete(ElementInterface $element): bool;

    /**
     * Performs actions after the element has been deleted.
     *
     * @param  ElementInterface  $element  The element that was just deleted
     */
    public function afterElementDelete(ElementInterface $element): void;

    /**
     * Performs actions before an element is deleted for a site.
     *
     * @param  ElementInterface  $element  The element that is about to be deleted
     * @return bool Whether the element should be deleted for a site
     */
    public function beforeElementDeleteForSite(ElementInterface $element): bool;

    /**
     * Performs actions after the element has been deleted.
     *
     * @param  ElementInterface  $element  The element that was just deleted for a site
     */
    public function afterElementDeleteForSite(ElementInterface $element): void;

    /**
     * Performs actions before an element is restored.
     *
     * @param  ElementInterface  $element  The element that is about to be restored
     * @return bool Whether the element should be restored
     */
    public function beforeElementRestore(ElementInterface $element): bool;

    /**
     * Performs actions after the element has been restored.
     *
     * @param  ElementInterface  $element  The element that was just restored
     */
    public function afterElementRestore(ElementInterface $element): void;
}
