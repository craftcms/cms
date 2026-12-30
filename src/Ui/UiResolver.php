<?php

declare(strict_types=1);

namespace CraftCms\Cms\Ui;

use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\FieldGridItem;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Contracts\ReadableValueControl;
use CraftCms\Cms\Ui\Contracts\WritableValueControl;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Scope;
use InvalidArgumentException;
use JsonException;

/**
 * @since 6.0.0
 */
class UiResolver
{
    /** @var array<string, true> */
    private array $controlPathIndex = [];

    /** @var array<string, true> */
    private array $nodeUidIndex = [];

    /** @var array<string, mixed> */
    private array $values = [];

    public function __construct(
        private readonly UiNodeTypes $nodeTypes,
        private readonly UiControlTypes $controlTypes,
    ) {}

    /** @throws JsonException */
    public function resolve(Ui $ui, UiContext $context): UiPayload
    {
        $this->controlPathIndex = [];
        $this->nodeUidIndex = [];
        $this->values = [];
        $namespace = $this->normalizePath($context->namespace, 'UI context');
        $nodes = array_map(
            fn (Node $node): NodePayload => $this->resolveNode($node, $context, $namespace),
            $ui->nodes(),
        );
        [$errors, $globalErrors] = $this->resolveErrors($context, $namespace);

        $payload = new UiPayload(
            scope: $namespace,
            refreshable: $context->refreshable,
            nodes: $nodes,
            values: $this->values,
            errors: $errors,
            globalErrors: $globalErrors,
            gap: $ui->getGap()?->value,
            alwaysShowTabs: $ui->getAlwaysShowTabs(),
        );

        Json::encode($payload, JSON_THROW_ON_ERROR);

        return $payload;
    }

    /**
     * @param  list<string>  $namespace
     * @param  list<string>|null  $inheritedDeltaGroup
     */
    private function resolveNode(
        Node $node,
        UiContext $context,
        array $namespace,
        ?array $inheritedDeltaGroup = null,
        ?ControlMode $inheritedMode = null,
    ): NodePayload {
        $type = $node::class;
        $component = $node->component();
        $control = $node->getControl();
        $uid = $node->uid();
        $controlIdentity = $control === null ? 'unknown' : $this->pathIdentity($control->path());
        $identity = $control === null
            ? ($uid === null || $uid === '' ? 'unknown' : $uid)
            : implode('.', [...$namespace, $controlIdentity]);

        if ($this->nodeTypes->types()->doesntContain($type)) {
            throw new InvalidArgumentException("UI Node type [{$type}] with component [{$component}] at [{$identity}] is not registered.");
        }

        $children = $node->children();
        $props = $node->props();
        $this->ensureJsonSafe($props, "UI Node [{$type}] with component [{$component}] at [{$identity}] properties");

        if ($control === null) {
            if ($uid === null || $uid === '') {
                throw new InvalidArgumentException("UI Node [{$type}] with component [{$component}] at [{$identity}] requires a stable UID.");
            }

            $scopedUid = Json::encode([...$namespace, $uid], JSON_THROW_ON_ERROR);

            if (isset($this->nodeUidIndex[$scopedUid])) {
                throw new InvalidArgumentException("Duplicate Node UID [{$uid}] for UI Node [{$type}] with component [{$component}].");
            }

            $this->nodeUidIndex[$scopedUid] = true;
        }

        $childNamespace = $namespace;

        if ($node instanceof Scope) {
            $childNamespace = [...$namespace, ...$this->normalizePath($node->path(), 'UI Scope')];
            $deltaGroup = $node->getDeltaGroup();

            if ($deltaGroup !== null && $inheritedDeltaGroup === null) {
                $inheritedDeltaGroup = [...$childNamespace, ...$this->normalizePath($deltaGroup, 'UI Scope delta group')];
            }
        }

        return new NodePayload(
            type: $type,
            component: $component,
            props: $props,
            uid: $uid,
            control: $control !== null ? $this->resolveControl(
                $control,
                $context,
                $namespace,
                $inheritedDeltaGroup,
                $inheritedMode,
            ) : null,
            children: $control === null || $children !== []
                ? array_map(
                    fn (Node $child): NodePayload => $this->resolveNode(
                        $child,
                        $context,
                        $childNamespace,
                        $inheritedDeltaGroup,
                        $inheritedMode,
                    ),
                    $children,
                )
                : null,
            gridItem: $node instanceof FieldGridItem,
        );
    }

    /**
     * @param  list<string>  $namespace
     * @param  list<string>|null  $inheritedDeltaGroup
     */
    private function resolveControl(
        Control $control,
        UiContext $context,
        array $namespace,
        ?array $inheritedDeltaGroup = null,
        ?ControlMode $inheritedMode = null,
    ): ControlPayload {
        $type = $control::class;
        $component = $control->component();
        $path = [...$namespace, ...$this->normalizePath(
            $control->path(),
            "UI Control [{$type}] with component [{$component}] at [unknown]",
        )];
        $identity = implode('.', $path);

        if ($this->controlTypes->types()->doesntContain($type)) {
            throw new InvalidArgumentException("UI Control type [{$type}] with component [{$component}] at [{$identity}] is not registered.");
        }

        $value = $this->has($context->values, $path)
            ? $this->get($context->values, $path)
            : $control->getValue();
        $mode = $inheritedMode ?? ($context->mode === ControlMode::Editable ? $control->getMode() : $context->mode);
        $props = $control->resolveProps($value, $mode);
        $this->ensureJsonSafe($props, "UI Control [{$type}] with component [{$component}] at [{$identity}] properties");

        if ($path === []) {
            throw new InvalidArgumentException("Control [{$type}] requires a path; component [{$component}], identity [unknown].");
        }

        $pathKey = Json::encode($path, JSON_THROW_ON_ERROR);

        if (isset($this->controlPathIndex[$pathKey])) {
            throw new InvalidArgumentException("Duplicate Control path [{$identity}] for type [{$type}] with component [{$component}].");
        }

        $deltaGroup = $control->getDeltaGroup();
        $deltaGroup = $inheritedDeltaGroup ?? ($deltaGroup === null
            ? $path
            : [...$namespace, ...$this->normalizePath(
                $deltaGroup,
                "UI Control [{$type}] with component [{$component}] at [{$identity}] delta group",
            )]);

        if (array_slice($path, 0, count($deltaGroup)) !== $deltaGroup) {
            throw new InvalidArgumentException("Control delta groups must be ancestors of their paths; type [{$type}], component [{$component}], path [{$identity}].");
        }

        $this->set($this->values, $path, $value);
        $this->controlPathIndex[$pathKey] = true;

        $nestedDefinitions = $control->nestedUis($value);
        $nestedContext = $nestedDefinitions === [] ? $context : new UiContext(
            values: array_replace_recursive($context->values, $this->values),
            mode: $context->mode,
            preview: $context->preview,
        );

        $uis = array_map(function (array $definition) use ($nestedContext, $path, $deltaGroup, $mode, $type, $component, $identity): NestedUiPayload {
            $reused = ($definition['reused'] ?? false) === true;

            if (
                ! isset($definition['scope'], $definition['refreshable']) ||
                ! is_bool($definition['refreshable']) ||
                (! $reused && ! ($definition['ui'] ?? null) instanceof Ui)
            ) {
                throw new InvalidArgumentException("Nested UI definitions for Control [{$type}] with component [{$component}] at [{$identity}] are invalid.");
            }

            $scope = [...$path, ...$this->normalizePath(
                $definition['scope'],
                "Nested UI definition for Control [{$type}] with component [{$component}] at [{$identity}]",
            )];

            if ($reused) {
                return new NestedUiPayload(
                    scope: $scope,
                    refreshable: $definition['refreshable'],
                    nodes: [],
                    reused: true,
                );
            }

            return new NestedUiPayload(
                scope: $scope,
                refreshable: $definition['refreshable'],
                nodes: array_map(
                    fn (Node $node): NodePayload => $this->resolveNode(
                        $node,
                        $nestedContext,
                        $scope,
                        $deltaGroup,
                        $mode === ControlMode::Editable ? null : $mode,
                    ),
                    $definition['ui']->nodes(),
                ),
            );
        }, $nestedDefinitions);

        return new ControlPayload(
            type: $type,
            component: $component,
            props: $props,
            path: $path,
            mode: $mode,
            deltaGroup: $deltaGroup,
            uis: $uis,
            reactive: $control->isReactive(),
            reloadsScreen: $control instanceof Controls\Control && $control->getReloadsScreen(),
            hasInitialValue: $control instanceof Controls\Control && $control->hasInitialValue(),
            initialValue: $control instanceof Controls\Control ? $control->getInitialValue() : null,
            emptyValue: $control->emptyValue(),
            nestsUis: $control->nestsUis(),
            omitNullValue: $control->omitNullValue(),
            readable: $control instanceof ReadableValueControl,
            writable: $control instanceof WritableValueControl,
            valueProps: $control instanceof ReadableValueControl ? $control->valueProps() : [],
            valueScope: $control instanceof ReadableValueControl || $control instanceof WritableValueControl
                ? $control->getValueScope()
                : null,
        );
    }

    /**
     * @param  list<string>  $namespace
     * @return array{list<array{path: list<string>, messages: list<string>, source?: list<string>}>, list<string>}
     */
    private function resolveErrors(UiContext $context, array $namespace): array
    {
        $errors = [];
        $globalErrors = $context->globalErrors;

        foreach ($context->errors as $path => $messages) {
            $absolutePath = [...$namespace, ...$this->normalizePath((string) $path, 'UI error')];
            $messages = is_array($messages) ? array_values($messages) : [$messages];

            $ownerPath = $this->owningControlPath($absolutePath);

            if ($ownerPath === null) {
                array_push($globalErrors, ...$messages);

                continue;
            }

            // Keep the path an error was raised at when a control owns it on
            // a deeper path's behalf, so the control can place it itself.
            $errors[] = $ownerPath === $absolutePath
                ? ['path' => $ownerPath, 'messages' => $messages]
                : ['path' => $ownerPath, 'messages' => $messages, 'source' => $absolutePath];
        }

        return [$errors, $globalErrors];
    }

    /**
     * @param  list<string>  $path
     * @return null|list<string>
     */
    private function owningControlPath(array $path): ?array
    {
        while ($path !== []) {
            if (isset($this->controlPathIndex[Json::encode($path, JSON_THROW_ON_ERROR)])) {
                return $path;
            }

            array_pop($path);
        }

        return null;
    }

    /**
     * @param  string|list<string>  $path
     * @return list<string>
     */
    private function normalizePath(string|array $path, string $location): array
    {
        $segments = is_string($path) ? ($path === '' ? [] : explode('.', $path)) : array_values($path);

        foreach ($segments as $segment) {
            if (! is_string($segment) || $segment === '') {
                throw new InvalidArgumentException("{$location} paths must contain non-empty string segments.");
            }
        }

        return $segments;
    }

    /** @param string|list<string> $path */
    private function pathIdentity(string|array $path): string
    {
        if (is_string($path)) {
            return $path === '' ? 'unknown' : $path;
        }

        foreach ($path as $segment) {
            if (! is_string($segment) || $segment === '') {
                return 'unknown';
            }
        }

        return $path === [] ? 'unknown' : implode('.', $path);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $path
     */
    private function has(array $values, array $path): bool
    {
        foreach ($path as $segment) {
            if (! array_key_exists((string) $segment, $values)) {
                return false;
            }

            $values = is_array($values[$segment]) ? $values[$segment] : [];
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $path
     */
    private function get(array $values, array $path): mixed
    {
        foreach ($path as $segment) {
            $values = $values[$segment];
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $path
     */
    private function set(array &$values, array $path, mixed $value): void
    {
        $current = &$values;

        foreach ($path as $index => $segment) {
            if ($index === array_key_last($path)) {
                $current[$segment] = $value;

                return;
            }

            $current[$segment] ??= [];
            $current = &$current[$segment];
        }
    }

    private function ensureJsonSafe(mixed $value, string $location): void
    {
        if (is_float($value) && ! is_finite($value)) {
            throw new InvalidArgumentException("{$location} must be JSON-safe.");
        }

        if ($value === null || is_scalar($value)) {
            return;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException("{$location} must be JSON-safe.");
        }

        foreach ($value as $child) {
            $this->ensureJsonSafe($child, $location);
        }
    }
}
