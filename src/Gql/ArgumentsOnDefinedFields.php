<?php

declare(strict_types=1);

namespace CraftCms\Cms\Gql;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Validator\QueryValidationContext;
use GraphQL\Validator\Rules\ValidationRule;
use Override;

/**
 * Validation rule that refuses arguments on fields that GraphQL resolves but can’t validate.
 *
 * It’s used when `FieldsOnCorrectType` isn’t. Without that rule, a field can be selected on an interface or union
 * that doesn’t define it, and GraphQL still resolves it on the types that do. It can’t validate the field’s arguments
 * though, or the arguments of the fields within it outside of a fragment, so they’d reach element queries unchecked.
 *
 * Fields that an object type doesn’t define are left alone, as GraphQL never resolves them or the fields within them.
 *
 * @since 6.0.0
 */
class ArgumentsOnDefinedFields extends ValidationRule
{
    #[Override]
    public function getVisitor(QueryValidationContext $context): array
    {
        // How deep the current field is within a field that GraphQL doesn't resolve
        $unresolvedDepth = 0;

        return [
            NodeKind::FIELD => [
                'enter' => function (Node $node) use ($context, &$unresolvedDepth): void {
                    if ($unresolvedDepth !== 0) {
                        $unresolvedDepth++;

                        return;
                    }

                    if (! $node instanceof FieldNode || $context->getFieldDef() !== null) {
                        return;
                    }

                    if ($context->getParentType() instanceof ObjectType) {
                        $unresolvedDepth = 1;

                        return;
                    }

                    if (count($node->arguments) !== 0) {
                        $context->reportError(new Error(
                            sprintf('Field "%s" can’t have arguments, because the type it’s selected on doesn’t define it. Select it within a fragment on a type that does.', $node->name->value),
                            [$node],
                        ));
                    }
                },
                'leave' => function () use (&$unresolvedDepth): void {
                    if ($unresolvedDepth !== 0) {
                        $unresolvedDepth--;
                    }
                },
            ],
        ];
    }
}
