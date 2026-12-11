<?php

declare(strict_types=1);

namespace EugeneErg\RegexGrammar;

use EugeneErg\PegParser\Exceptions\GrammarException;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Parser;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_keys;
use function array_map;
use function preg_match;
use function str_replace;
use function strlen;
use function usort;

/**
 * Where a grammar made from a pattern and the pattern part ways: strings the pattern matches
 * whole, and near misses, read by both.
 *
 * @internal
 */
final class GrammarCheck
{
    /**
     * the group the pattern is put in to be matched whole; (?R) calls it.
     */
    private const WHOLE = 'grammarCheckWhole';

    /**
     * @return list<string> the subjects the two read differently, shortest first
     *
     * @throws RegularExpressionException
     */
    public static function mismatches(RegularExpression $regex, Grammar $grammar, int $samples, int $seed): array
    {
        $whole = self::whole($regex);
        $parser = new Parser($grammar);
        $generator = new StringGenerator(randomizer: new Randomizer(new Mt19937($seed)));
        $found = [];

        for ($i = 0; $i < $samples; ++$i) {
            foreach ([false, true] as $near) {
                try {
                    $subject = $near ? $regex->generateNonMatching(generator: $generator) : $regex->generate(generator: $generator);
                } catch (Throwable) {
                    continue;
                }

                if (isset($found[$subject])) {
                    continue;
                }

                $pcre = preg_match($whole, $subject);

                if ($pcre === false) {
                    continue;
                }

                try {
                    $peg = $parser->matches($subject);
                } catch (GrammarException) {
                    continue;
                }

                if (($pcre === 1) !== $peg) {
                    $found[$subject] = true;
                }
            }
        }

        $subjects = array_map('strval', array_keys($found));
        usort($subjects, static fn (string $a, string $b): int => [strlen($a), $a] <=> [strlen($b), $b]);

        return $subjects;
    }

    /**
     * The pattern matched whole: \A(?&whole)\z(?(DEFINE)(?<whole>…)), its group numbers kept.
     *
     * @throws RegularExpressionException
     */
    private static function whole(RegularExpression $regex): string
    {
        $body = self::node($regex->syntaxTree()->body);
        $modifiers = str_replace(['x', 'A'], '', $regex->modifiers);
        $pattern = '\\A(?&' . self::WHOLE . ')\\z(?(DEFINE)(?<' . self::WHOLE . '>' . $body . '))';

        return (string) new RegularExpression($pattern, $modifiers);
    }

    /**
     * The node with (?R) calling the whole group.
     */
    private static function node(SyntaxNode $node): SyntaxNode
    {
        return match (true) {
            $node instanceof Subroutine && $node->group === 0 => new Subroutine(self::WHOLE, $node->returns),
            $node instanceof Alternation => self::alternation($node),
            $node instanceof Sequence => self::sequence($node),
            $node instanceof Group => new Group($node->kind, self::alternation($node->body), $node->number, $node->name, $node->on, $node->off, $node->reset, $node->groups),
            $node instanceof Quantified => new Quantified(self::node($node->node), $node->min, $node->max, $node->mode),
            $node instanceof Conditional => new Conditional($node->condition instanceof Group ? self::group($node->condition) : $node->condition, self::alternation($node->body), $node->callout),
            default => $node,
        };
    }

    private static function alternation(Alternation $alternation): Alternation
    {
        return new Alternation(...array_map(self::sequence(...), $alternation->branches));
    }

    private static function sequence(Sequence $sequence): Sequence
    {
        return new Sequence(...array_map(self::node(...), $sequence->items));
    }

    private static function group(Group $group): Group
    {
        $node = self::node($group);

        return $node instanceof Group ? $node : $group;
    }
}
