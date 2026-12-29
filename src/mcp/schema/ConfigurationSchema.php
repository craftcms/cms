<?php

declare(strict_types=1);

namespace craft\mcp\schema;

use craft\mcp\configuration\ConfigurationTypeInterface;
use craft\mcp\enums\ConfigurationOperation;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Discovery\SchemaGenerator;
use ReflectionMethod;

/**
 * Builds the configuration interface from the existing typed operations.
 *
 * @since 5.12.0
 */
class ConfigurationSchema
{
    /** The precondition update and delete accept. */
    public const ExpectedRevision = [
        'type' => 'string',
        'minLength' => 1,
        'description' => 'The revision from the read your change is based on. The call fails without changing anything if the record has changed since. Without it, changes made since your read can be overwritten.',
    ];

    /**
     * The acknowledgement a delete accepts once the user has seen its blockers.
     *
     * @since 5.13.0
     */
    public const Acknowledgement = [
        'type' => 'string',
        'minLength' => 1,
        'description' => 'The acknowledgement from a delete that returned its blockers instead of deleting. Pass it only once the user has seen the blockers and still wants to delete. If the blockers have changed since, nothing is deleted and the current blockers are returned.',
    ];

    public function __construct(private readonly SchemaGenerator $generator)
    {
    }

    /** @return array<string, mixed> */
    public function for(ConfigurationTypeInterface $type, ConfigurationOperation $operation): array
    {
        [$parameters, $requiredParameters] = $this->parameters($type, $operation);
        $properties = ['type' => ['const' => $type->handle()]];
        $required = ['type'];

        if ($operation->needsIdentifier()) {
            $identifier = [];

            foreach ($type->lookupParameters($operation) as $name) {
                $property = $parameters[$name];
                $types = array_values(array_diff((array) $property['type'], ['null']));
                $property['type'] = count($types) === 1 ? $types[0] : $types;
                unset($property['default']);
                $identifier[$name === 'currentHandle' ? 'handle' : $name] = $property;
                unset($parameters[$name]);
            }

            $properties['identifier'] = [
                ...$this->object($identifier),
                'minProperties' => 1,
                'maxProperties' => 1,
            ];
            $required[] = 'identifier';
        }

        if ($type->scopeParameters() !== []) {
            $scope = array_intersect_key($parameters, array_flip($type->scopeParameters()));
            $scopeRequired = array_values(array_intersect($requiredParameters, array_keys($scope)));
            $properties['scope'] = $this->object($scope, $scopeRequired);
            $parameters = array_diff_key($parameters, $scope);

            if ($scopeRequired !== []) {
                $required[] = 'scope';
            }
        }

        if (in_array($operation, [ConfigurationOperation::Create, ConfigurationOperation::Update], true)) {
            $properties['attributes'] = $this->takesAttributesArray($parameters)
                ? [...array_diff_key($parameters['attributes'], ['items' => true, 'default' => true]), 'type' => 'object']
                : $this->object($parameters, array_values(array_intersect($requiredParameters, array_keys($parameters))));
            $required[] = 'attributes';
        }

        if ($operation === ConfigurationOperation::Delete) {
            $properties['options'] = $this->object($parameters);
            $properties['acknowledgement'] = self::Acknowledgement;
        }

        if (in_array($operation, [ConfigurationOperation::Update, ConfigurationOperation::Delete], true)) {
            $properties['expectedRevision'] = self::ExpectedRevision;
        }

        return (new Tool(
            name: 'configuration_' . $operation->value,
            title: null,
            inputSchema: $this->object($properties, $required),
            description: null,
            annotations: null,
        ))->inputSchema;
    }

    /**
     * Maps configuration tool input to the capability method’s arguments.
     *
     * @param  array<string, mixed>  $identifier
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public function arguments(ConfigurationTypeInterface $type, ConfigurationOperation $operation, array $identifier, array $attributes, array $options, array $scope = []): array
    {
        if (array_key_exists('handle', $identifier) && in_array('currentHandle', $type->lookupParameters($operation), true)) {
            $identifier['currentHandle'] = $identifier['handle'];
            unset($identifier['handle']);
        }

        if (in_array($operation, [ConfigurationOperation::Create, ConfigurationOperation::Update], true)) {
            $lookupParameters = $operation->needsIdentifier() ? $type->lookupParameters($operation) : [];
            $parameters = array_diff_key($this->parameters($type, $operation)[0], array_flip([...$lookupParameters, ...$type->scopeParameters()]));

            return $this->takesAttributesArray($parameters)
                ? [...$identifier, ...$scope, 'attributes' => $attributes]
                : [...$identifier, ...$scope, ...$attributes];
        }

        return [...$identifier, ...$scope, ...$options];
    }

    /**
     * Returns the schemas of the capability method’s parameters, and the names of the required ones.
     *
     * @return array{array<string, array<string, mixed>>, list<string>}
     */
    private function parameters(ConfigurationTypeInterface $type, ConfigurationOperation $operation): array
    {
        $schema = $this->generator->generate(new ReflectionMethod($type->capability(), $operation->value));

        return [(array) $schema['properties'], $schema['required'] ?? []];
    }

    /**
     * Returns whether a create or update method takes its attributes as a single `array $attributes` parameter.
     *
     * @param  array<string, mixed>  $parameters  The parameters besides lookup and scope parameters
     */
    private function takesAttributesArray(array $parameters): bool
    {
        return array_keys($parameters) === ['attributes']
            && array_intersect((array)($parameters['attributes']['type'] ?? []), ['array', 'object']) !== [];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private function object(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }
}
