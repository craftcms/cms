<?php

declare(strict_types=1);

namespace CraftCms\Cms\PageMeta;

use Closure;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Gql\Data\GqlSchema;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Gate;

/**
 * Limits the elements and fields that breadcrumbs and mapped fields read to what a GraphQL schema can query, while
 * GraphQL resolves an entry’s `breadcrumbs`, `jsonLd` and `openGraph` fields. Front-end pages aren’t limited.
 *
 * @internal
 *
 * @since 6.0.0
 */
#[Scoped]
class PageMetaAccess
{
    private ?GqlSchema $schema = null;

    /**
     * Runs a callback with page metadata limited to what the schema can query.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function forSchema(GqlSchema $schema, Closure $callback): mixed
    {
        $previous = $this->schema;
        $this->schema = $schema;

        try {
            return $callback();
        } finally {
            $this->schema = $previous;
        }
    }

    /**
     * Returns whether page metadata can include an element, such as in a breadcrumb trail or as a mapped field’s value.
     * With a schema, the element must be in a section, volume or other source the schema can query, and the schema’s
     * user, if any, must be able to view it.
     */
    public function allowsElement(ElementInterface $element): bool
    {
        if ($this->schema === null) {
            return true;
        }

        $allowed = match (true) {
            $element instanceof Entry => in_array(
                $element->getSection()?->uid,
                GqlHelper::extractAllowedEntitiesFromSchema('read', $this->schema)['sections'] ?? [],
                true,
            ),
            $element instanceof Asset => GqlHelper::isSchemaAwareOf(Asset::gqlScopesByContext($element->getVolume()), $this->schema),
            $element instanceof User => GqlHelper::canQueryUsers($this->schema),
            default => false,
        };

        $user = $this->schema->user;

        return $allowed && ($user === null || Gate::forUser($user)->allows('view', $element));
    }

    /**
     * Returns whether page metadata can read a field’s value for an element. With a schema, the field must be in the
     * schema, and visible to the schema’s user, if any, the way GraphQL’s own content fields are.
     */
    public function allowsField(ElementInterface $element, FieldInterface $field): bool
    {
        if ($this->schema === null) {
            return true;
        }

        if (! $field->includeInGqlSchema($this->schema)) {
            return false;
        }

        $user = $this->schema->user;

        return $user === null || (
            GqlHelper::isFieldVisibleToUser($field, $user) &&
            array_any(
                $element->getFieldLayout()?->getVisibleCustomFields($element) ?? [],
                fn (FieldInterface $visible): bool => $visible->handle === $field->handle,
            )
        );
    }
}
