<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\web\twig\tokenparsers;

use craft\web\twig\nodes\PaginateNode;
use Twig\Node\Expression\Variable\AssignContextVariable;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/**
 * Paginates elements via an [[\craft\elements\db\ElementQuery]] instance.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class PaginateTokenParser extends AbstractTokenParser
{
    /**
     * @inheritdoc
     */
    public function parse(Token $token): PaginateNode
    {
        $lineno = $token->getLine();
        $stream = $this->parser->getStream();

        $nodes = [
            'query' => $this->parser->parseExpression(),
        ];
        $stream->expect('as');
        $targets = $this->parseAssignmentExpression();
        $stream->expect(Token::BLOCK_END_TYPE);

        if (count($targets) > 1) {
            $infoVariable = $targets->getNode('0');
            $nodes['infoVariable'] = new AssignContextVariable($infoVariable->getAttribute('name'), $infoVariable->getTemplateLine());
            $resultVariable = $targets->getNode('1');
        } else {
            $nodes['infoVariable'] = new AssignContextVariable('paginate', $lineno);
            $resultVariable = $targets->getNode('0');
        }

        $nodes['resultVariable'] = new AssignContextVariable($resultVariable->getAttribute('name'), $resultVariable->getTemplateLine());

        return new PaginateNode($nodes, [], $lineno);
    }

    /**
     * @inheritdoc
     */
    public function getTag(): string
    {
        return 'paginate';
    }
}
