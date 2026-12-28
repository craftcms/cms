<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Validator\QueryValidationContext;
use GraphQL\Validator\Rules\ValidationRule;
use Override;

/**
 * Validation rule that refuses arguments on fields that the type they’re selected on doesn’t define.
 *
 * It’s used when `FieldsOnCorrectType` isn’t. Without that rule, a field can be selected on a type that doesn’t
 * define it, and GraphQL still resolves it on the types that do. It can’t validate the field’s arguments though,
 * or the arguments of the fields within it outside of a fragment, so they’d reach element queries unchecked.
 *
 * @since 6.0.0
 */
class ArgumentsOnDefinedFields extends ValidationRule
{
    #[Override]
    public function getVisitor(QueryValidationContext $context): array
    {
        return [
            NodeKind::FIELD => function (Node $node) use ($context): void {
                if ($node instanceof FieldNode && $context->getFieldDef() === null && count($node->arguments) !== 0) {
                    $context->reportError(new Error(
                        sprintf('Field "%s" can’t have arguments, because the type it’s selected on doesn’t define it. Select it within a fragment on a type that does.', $node->name->value),
                        [$node],
                    ));
                }
            },
        ];
    }
}
