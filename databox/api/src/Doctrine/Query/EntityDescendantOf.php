<?php

declare(strict_types=1);

namespace App\Doctrine\Query;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * ENTITY_DESCENDANT_OF(entityId, ancestorId) = true: whether the attribute entity lies below the ancestor in its list
 * hierarchy. The subtree is walked by the database in a recursive subquery, so that a branch of any size takes a
 * single parameter.
 */
final class EntityDescendantOf extends FunctionNode
{
    private Node $entityId;
    private Node $ancestorId;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->entityId = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_COMMA);
        $this->ancestorId = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        return sprintf(
            '(%s IN (WITH RECURSIVE entity_branch(id) AS (
                SELECT id FROM attribute_entity WHERE parent_id = %s
                UNION
                SELECT c.id FROM attribute_entity c INNER JOIN entity_branch b ON c.parent_id = b.id
            ) SELECT id FROM entity_branch))',
            $this->entityId->dispatch($sqlWalker),
            $this->ancestorId->dispatch($sqlWalker),
        );
    }
}
