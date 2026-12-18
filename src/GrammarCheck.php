<?php

declare(strict_types=1);

namespace EugeneErg\RegexGrammar;

use EugeneErg\PegParser\Exceptions\GrammarException;
use EugeneErg\PegParser\Grammar;
use EugeneErg\PegParser\Parser;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Transformer;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_keys;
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
                    $subject = $near ? $generator->generateNonMatching($regex) : $generator->generate($regex);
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
     * The pattern matched whole: \A(?&whole)\z(?(DEFINE)(?<whole>…)), its group numbers kept, (?R)
     * calling the whole group.
     *
     * @throws RegularExpressionException
     */
    private static function whole(RegularExpression $regex): string
    {
        $tree = Transformer::transform(
            $regex->syntaxTree(),
            static fn (SyntaxNode $node): SyntaxNode => $node instanceof Subroutine && $node->group === 0 ? new Subroutine(self::WHOLE, $node->returns) : $node,
            $regex->modifiers,
        );
        $modifiers = str_replace(['x', 'A'], '', $regex->modifiers);
        $pattern = '\\A(?&' . self::WHOLE . ')\\z(?(DEFINE)(?<' . self::WHOLE . '>' . $tree->body . '))';

        return (string) new RegularExpression($pattern, $modifiers);
    }
}
