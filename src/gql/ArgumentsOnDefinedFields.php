<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\gql;

use GraphQL\Error\Error;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Validator\Rules\ValidationRule;
use GraphQL\Validator\ValidationContext;

/**
 * Validation rule that refuses arguments on fields that GraphQL resolves but can’t validate.
 *
 * It’s used when `FieldsOnCorrectType` isn’t. Without that rule, a field can be selected on an interface or union
 * that doesn’t define it, and GraphQL still resolves it on the types that do. It can’t validate the field’s arguments
 * though, or the arguments of the fields within it outside of a fragment, so they’d reach element queries unchecked.
 *
 * Fields that an object type doesn’t define are left alone, as GraphQL never resolves them or the fields within them.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class ArgumentsOnDefinedFields extends ValidationRule
{
    public function getVisitor(ValidationContext $context)
    {
        // How deep the current field is within a field that GraphQL doesn’t resolve
        $unresolvedDepth = 0;

        return [
            NodeKind::FIELD => [
                'enter' => function (FieldNode $node) use ($context, &$unresolvedDepth): void {
                    if ($unresolvedDepth !== 0) {
                        $unresolvedDepth++;
                        return;
                    }

                    if ($context->getFieldDef() !== null) {
                        return;
                    }

                    if ($context->getParentType() instanceof ObjectType) {
                        $unresolvedDepth = 1;
                        return;
                    }

                    if (count($node->arguments) !== 0) {
                        $context->reportError(new Error(
                            sprintf('Field "%s" can’t have arguments, because the type it’s selected on doesn’t define it. Select it within a fragment on a type that does.', $node->name->value),
                            $node,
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
