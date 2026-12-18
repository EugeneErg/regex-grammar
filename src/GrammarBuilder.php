<?php

declare(strict_types=1);

namespace EugeneErg\RegexGrammar;

use EugeneErg\PegParser\Expressions\Expression;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Peg;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_map;
use function count;
use function implode;
use function is_int;
use function is_string;
use function preg_replace;
use function sprintf;

/**
 * A pattern as a parsing expression grammar: a named group becomes a rule that makes a node of
 * the tree, (?&name), (?1) and (?R) become references to rules, and the parts between them stay
 * PCRE patterns, matched by PCRE with its backtracking. Where structure meets structure — a choice
 * between branches that call rules, a repeat of a call — the grammar does not backtrack: a PEG
 * takes the first branch that matches and repeats as often as it can.
 *
 * @internal
 */
final class GrammarBuilder
{
    /**
     * the start rule, the whole pattern; (?R) when a group takes the name.
     */
    private const START = 'pattern';

    /**
     * @var array<string, Expression> the rules made so far
     */
    private array $rules = [];

    /**
     * @var array<int, string> the rule of each group that has one, by number
     */
    private array $keys = [];

    /**
     * @var array<int, true> the groups that are called
     */
    private array $called = [];

    private string $start = self::START;

    private string $flags = '';

    /**
     * @throws ConversionException a pattern a grammar cannot say
     * @throws RegularExpressionException
     */
    public function build(RegularExpression $regex): Grammar
    {
        $tree = $regex->syntaxTree();

        if ($tree->options !== []) {
            throw new ConversionException(sprintf('the start options %s have no place in a grammar', implode('', array_map(strval(...), $tree->options))));
        }

        $refused = null;
        Walker::any($tree->body, function (SyntaxNode|ClassItem $node) use (&$refused): bool {
            $refused ??= match (true) {
                $node instanceof Backreference => sprintf('the backreference %s matches text found before, which a grammar cannot', $node),
                $node instanceof Conditional && $node->condition !== 'DEFINE' => sprintf('the condition %s cannot be said in a grammar', $node),
                $node instanceof Subroutine && $node->returns !== [] => sprintf('the call %s gives back groups, which a grammar cannot', $node),
                default => null,
            };

            if ($node instanceof Subroutine && is_int($node->group)) {
                $this->called[$node->group] = true;
            }

            return false;
        });

        if ($refused !== null) {
            throw new ConversionException($refused);
        }

        foreach ($tree->groups as $number => $name) {
            if ($name !== null) {
                $this->keys[$number] = $name;
            } elseif (isset($this->called[$number])) {
                // named as it is called: no group name has parentheses
                $this->keys[$number] = '(?' . $number . ')';
            }

            if ($name === self::START) {
                $this->start = '(?R)';
            }
        }

        // the flags of the parts: x is gone from the tree's text, A and the like are the grammar's
        $this->flags = (string) preg_replace('{[^imsDUn]}', '', $regex->modifiers);
        $this->rules[$this->start] = $this->alternation($tree->body);

        return new Grammar($this->rules, $this->start);
    }

    /**
     * Whether a node must be grammar: it calls a rule, holds a rule's group, or a DEFINE of them.
     */
    private function structural(SyntaxNode $node): bool
    {
        return Walker::any($node, fn (SyntaxNode|ClassItem $item): bool => $item instanceof Subroutine
            || ($item instanceof Group && $item->number !== null && isset($this->keys[$item->number]))
            || ($item instanceof Conditional && $item->condition === 'DEFINE'));
    }

    private function pattern(SyntaxNode|string $part): Expression
    {
        $text = (string) $part;

        return $text === '' ? Peg::empty() : Peg::pattern($text, $this->flags);
    }

    private function alternation(Alternation $alternation): Expression
    {
        if (!$this->structural($alternation)) {
            return $this->pattern($alternation);
        }

        $branches = [];

        foreach ($alternation->branches as $branch) {
            $branches[] = $this->sequence($branch);
        }

        return count($branches) === 1 ? $branches[0] : Peg::choice(...$branches);
    }

    private function sequence(Sequence $sequence): Expression
    {
        if (!$this->structural($sequence)) {
            return $this->pattern($sequence);
        }

        $parts = [];
        // the parts of PCRE side by side are one pattern: PCRE backtracks between them
        $run = '';

        foreach ($sequence->items as $item) {
            if ($item instanceof OptionSetting) {
                throw new ConversionException(sprintf('the option setting %s spans the parts of a grammar; write the modifiers instead', $item));
            }

            if (!$this->structural($item)) {
                $run .= $item;

                continue;
            }

            if ($run !== '') {
                $parts[] = $this->pattern($run);
                $run = '';
            }

            $part = $this->node($item);

            if ($part !== null) {
                $parts[] = $part;
            }
        }

        if ($run !== '') {
            $parts[] = $this->pattern($run);
        }

        return match (count($parts)) {
            0 => Peg::empty(),
            1 => $parts[0],
            default => Peg::seq(...$parts),
        };
    }

    /**
     * A part that is grammar; null for a DEFINE, which only makes rules.
     */
    private function node(SyntaxNode $node): Expression|null
    {
        return match (true) {
            $node instanceof Subroutine => Peg::ref($this->reference($node->group)),
            $node instanceof Group => $this->group($node),
            $node instanceof Quantified => $this->quantified($node),
            $node instanceof Conditional => $this->define($node),
            $node instanceof Alternation => $this->alternation($node),
            $node instanceof Sequence => $this->sequence($node),
            default => throw new ConversionException(sprintf('%s cannot be said in a grammar', $node)),
        };
    }

    private function reference(int|string $group): string
    {
        if ($group === 0) {
            return $this->start;
        }

        if (is_string($group)) {
            return $group;
        }

        return $this->keys[$group] ?? throw new ConversionException(sprintf('the call (?%d) names no group', $group));
    }

    private function group(Group $group): Expression
    {
        if ($group->on !== '' || $group->off !== '') {
            throw new ConversionException(sprintf('the modifiers of %s span the parts of a grammar; write them for the whole pattern', $group));
        }

        if ($group->number !== null && isset($this->keys[$group->number])) {
            $key = $this->keys[$group->number];

            if (!isset($this->rules[$key])) {
                // set first: the group may call itself
                $this->rules[$key] = Peg::empty();
                $body = $this->alternation($group->body);
                $this->rules[$key] = $group->name === null ? $body : Peg::node($group->name, $body);
            }

            return Peg::ref($key);
        }

        return match ($group->kind) {
            Group::CAPTURING, Group::NON_CAPTURING, Group::ATOMIC => $this->alternation($group->body),
            Group::LOOKAHEAD => Peg::and($this->alternation($group->body)),
            Group::NEGATIVE_LOOKAHEAD => Peg::not($this->alternation($group->body)),
            default => throw new ConversionException(sprintf('a %s group around calls of groups cannot be said in a grammar', $group->kind)),
        };
    }

    private function quantified(Quantified $quantified): Expression
    {
        if ($quantified->mode === Quantified::LAZY) {
            throw new ConversionException(sprintf('the lazy repeat %s of calls of groups cannot be said in a grammar: it repeats as often as it can', $quantified));
        }

        $body = $this->node($quantified->node) ?? Peg::empty();

        return Peg::repeat($body, $quantified->min, $quantified->max);
    }

    private function define(Conditional $conditional): null
    {
        // (?(DEFINE)(?<a>…)(?<b>…)): its groups are rules and it matches nothing
        Walker::any($conditional->body, function (SyntaxNode|ClassItem $node): bool {
            if ($node instanceof Group && $node->number !== null && isset($this->keys[$node->number])) {
                $this->group($node);
            }

            return false;
        });

        return null;
    }
}
