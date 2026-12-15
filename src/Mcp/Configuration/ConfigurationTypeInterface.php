<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Configuration;

use CraftCms\Cms\DeletionBlocker\BlockerRegistry;
use CraftCms\Cms\DeletionBlocker\SubjectTypeRegistry;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Mcp\Enums\ConfigurationOperation;
use CraftCms\Cms\Mcp\Enums\ConfigurationType;
use CraftCms\Cms\Mcp\Schema\FieldLayoutConfig;

/**
 * A configuration type exposed through the `configuration_*` MCP tools.
 *
 * Each operation calls the method of the same name (`list`, `get`, `create`, `update`, or `delete`) on the
 * {@see capability()} class. Its parameters become the operation's input schema: lookup parameters form `identifier`,
 * scope parameters form `scope`, and the rest form `attributes` (create and update) or `options` (delete). A create or
 * update method whose only other parameter is `array $attributes` receives the attributes as that array.
 *
 * Register types with {@see ConfigurationTypeRegistry}. A backed enum, such as
 * {@see ConfigurationType}, can implement this interface for a set of related types.
 *
 * @since 6.0.0
 */
interface ConfigurationTypeInterface
{
    /**
     * Returns the `type` value MCP clients pass to select this configuration type, such as `sections`.
     *
     * Plugins should prefix it with their handle, such as `my-plugin-widgets`.
     */
    public function handle(): string;

    /**
     * Returns the class whose `list`, `get`, `create`, `update`, and `delete` methods handle each operation.
     *
     * `list` must return the items under {@see itemsKey()} along with their `count`, and `get`, `create`, and
     * `update` must return the item under {@see itemKey()}. The class is resolved through the container, so its
     * constructor can depend on Craft services.
     *
     * @return class-string
     */
    public function capability(): string;

    /**
     * Returns the key holding the record in the results of `get`, `create`, and `update`.
     */
    public function itemKey(): string;

    /**
     * Returns the key holding the records in the result of `list`.
     */
    public function itemsKey(): string;

    /**
     * Returns the capability parameters that identify a record for `get`, `update`, and `delete`.
     *
     * Clients supply exactly one of them. A `currentHandle` parameter is supplied as `handle`.
     *
     * @return list<string>
     */
    public function lookupParameters(ConfigurationOperation $operation): array;

    /**
     * Returns the capability parameters that select where records live, such as a store ID.
     *
     * Clients supply them in `scope` for every operation, and the revision check reads the record with the same scope.
     *
     * @return list<string>
     */
    public function scopeParameters(): array;

    /**
     * Returns the record’s complete stored configuration, which its revision is a hash of.
     *
     * Include everything a change could affect, such as nested settings and layouts, so that any change to the record
     * changes its revision.
     *
     * Derive it from `$item` when the item holds the complete record. Reads and unchecked changes don't hold
     * {@see acquireLock()}, so if this reads the record again from storage, another writer can change it in between,
     * and the item would be returned with the newer record’s revision.
     *
     * @param  array<string, mixed>  $item  The record as {@see capability()} returns it
     */
    public function revisionData(array $item): mixed;

    /**
     * Acquires the lock that writers of these records hold.
     *
     * Craft holds it from the revision check until the change is saved, so nothing that holds the same lock can change
     * the record in between, then calls {@see releaseLock()}, even when the check or the change fails. Records stored
     * outside project config need a lock that their own services acquire too.
     */
    public function acquireLock(): void;

    /**
     * Releases the lock {@see acquireLock()} acquired.
     *
     * Craft calls it after the change, or after the revision check or the change fails. A lock that must be held until
     * the change is persisted, such as the project config lock, can be left for that to release.
     */
    public function releaseLock(): void;

    /**
     * Returns guidance for MCP clients about this type.
     *
     * @return list<string>
     */
    public function notes(): array;

    /**
     * Describes what deleting a record does.
     *
     * @return list<string>
     */
    public function deletionEffects(): array;

    /**
     * Returns the deletion blocker subject for a record, or `null` if its deletion has no blockers.
     *
     * The type must be registered with {@see SubjectTypeRegistry}. Before `configuration_delete` deletes the record,
     * it returns the subject’s blockers from {@see BlockerRegistry}, as the control panel shows them, and waits for
     * them to be acknowledged.
     *
     * @param  array<string, mixed>  $item  The record as {@see capability()} returns it
     * @return array{type: string, id: int|string}|null
     */
    public function deletionSubject(array $item): ?array;

    /**
     * Returns the element types of the record’s field layouts, indexed by the attributes that hold them, such as
     * `['fieldLayout' => Product::class, 'variantFieldLayout' => Variant::class]`.
     *
     * When an update removes fields from one of these layouts, `configuration_update` warns about conditions that
     * still refer to them. The record must include each layout’s ID under its attribute, such as `fieldLayout.id`, and
     * `update` must take a parameter for each attribute with the {@see FieldLayoutConfig::Schema} schema.
     *
     * @return array<string, class-string<ElementInterface>>
     */
    public function fieldLayoutElementTypes(): array;
}
