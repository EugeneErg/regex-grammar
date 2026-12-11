<?php

declare(strict_types=1);

namespace EugeneErg\RegexGrammar;

use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

/**
 * A walk through the nodes of a pattern's syntax tree, outside character classes, which hold no
 * groups, calls or references.
 *
 * @internal
 */
final class Tree
{
    /**
     * Whether the test is true of the node or of a node inside it; every node is tested until one is.
     *
     * @param callable(SyntaxNode): bool $test
     */
    public static function has(SyntaxNode $node, callable $test): bool
    {
        if ($test($node)) {
            return true;
        }

        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Group => [$node->body],
            $node instanceof Quantified => [$node->node],
            $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
            default => [],
        };

        foreach ($children as $child) {
            if (self::has($child, $test)) {
                return true;
            }
        }

        return false;
    }
}
