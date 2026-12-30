<?php

declare(strict_types=1);

namespace CraftCms\Cms\Mcp\Validation;

use Closure;
use CraftCms\Cms\Mcp\EndpointConflicts;
use CraftCms\Cms\Mcp\Settings;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * @since 6.0.0
 */
readonly class EndpointRule implements ValidationRule
{
    /**
     * @param  string  $label  The endpoint's name in messages.
     * @param  string  $marker  The route default that marks the endpoint's own routes. See {@see EndpointConflicts::find()}.
     * @param  list<string>|null  $methods  The methods the endpoint is registered for, or null for the MCP endpoints' methods.
     * @param  class-string|null  $controller  See {@see EndpointConflicts::find()}.
     */
    public function __construct(
        private bool $public = false,
        private string $label = 'MCP',
        private string $marker = 'mcp',
        private ?array $methods = null,
        private ?string $controller = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match("#^/(?:[A-Za-z0-9._~!$&'()*+,;=:@-]+)(?:/[A-Za-z0-9._~!$&'()*+,;=:@-]+)*$#D", $value)) {
            $fail("The {$this->label} endpoint must be an app-relative path such as /".strtolower($this->label).', without a query, fragment, encoded characters, or route parameters.');

            return;
        }

        foreach (explode('/', ltrim($value, '/')) as $segment) {
            if ($segment === '.' || $segment === '..') {
                $fail("The {$this->label} endpoint cannot contain dot path segments.");

                return;
            }
        }

        if (str_starts_with($value.'/', '/.well-known/')) {
            $fail("The {$this->label} endpoint cannot be within /.well-known.");

            return;
        }

        if ($this->public && app(Settings::class)->isCpRoute($value)) {
            $fail('The public MCP endpoint cannot be within the control panel.');

            return;
        }

        $conflicts = app(EndpointConflicts::class);
        $conflict = $this->methods === null
            ? $conflicts->find($value, $this->marker, $this->label, controller: $this->controller)
            : $conflicts->find($value, $this->marker, $this->label, $this->methods, $this->controller);

        if ($conflict !== null) {
            $fail($conflict);
        }
    }
}
