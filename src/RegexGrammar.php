<?php

declare(strict_types=1);

namespace EugeneErg\RegexGrammar;

use EugeneErg\PegParser\Grammar;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

/**
 * A recursive pattern as a parser. PCRE tells whether such a pattern matches, but keeps nothing of
 * what its recursions matched; the grammar made from it gives the tree:
 *
 *     $grammar = RegexGrammar::from('/(?(DEFINE)(?<sum>(?&value)(?:\+(?&value))*)(?<value>\d+|\((?&sum)\)))(?&sum)/');
 *     (new Parser($grammar))->parse('1+(2+3)');   // pattern > sum > [value "1", value "(2+3)" > sum > …]
 *
 * A named group is a rule that makes a node of the tree; a numbered group that is called is a rule
 * (?1) that makes none; (?&name), (?1) and (?R) are references to rules. The parts between the calls
 * stay patterns, which PCRE matches with its backtracking. The grammar reads the whole subject.
 *
 * Where calls meet a choice or a repeat the grammar does not backtrack, as no PEG does: a branch
 * that matches is taken for good, a repeat repeats as often as it can. mismatches() finds where
 * this parts it from the pattern.
 */
final class RegexGrammar
{
    /**
     * @param RegularExpression|string $pattern a pattern, or its text with delimiters and modifiers
     *
     * @throws ConversionException for what a grammar cannot say
     * @throws RegularExpressionException for a pattern PCRE does not compile
     */
    public static function from(RegularExpression|string $pattern): Grammar
    {
        return (new GrammarBuilder())->build(self::regex($pattern));
    }

    /**
     * The subjects the grammar and the pattern, matched whole, read differently: from strings the
     * pattern matches and near misses, shortest first. [] when none was found, which is a good sign
     * but not a proof.
     *
     * @param RegularExpression|string $pattern a pattern, or its text with delimiters and modifiers
     * @param int $samples how many strings of each kind are tried
     * @param int $seed the same seed tries the same strings
     *
     * @return list<string>
     *
     * @throws ConversionException
     * @throws RegularExpressionException
     */
    public static function mismatches(RegularExpression|string $pattern, int $samples = 200, int $seed = 1): array
    {
        $regex = self::regex($pattern);

        return GrammarCheck::mismatches($regex, (new GrammarBuilder())->build($regex), $samples, $seed);
    }

    /**
     * @throws RegularExpressionException
     */
    private static function regex(RegularExpression|string $pattern): RegularExpression
    {
        return $pattern instanceof RegularExpression ? $pattern : RegularExpression::fromPattern($pattern);
    }
}
