<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\PegParser\Parser;
use EugeneErg\RegexGrammar\ConversionException;
use EugeneErg\RegexGrammar\RegexGrammar;
use EugeneErg\RegularExpression\RegularExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function implode;

/**
 * @internal
 */
final class RegexGrammarTest extends TestCase
{
    private const ARITHMETIC = '/(?(DEFINE)(?<sum>(?&product)(?:\\s*[-+]\\s*(?&product))*)(?<product>(?&value)(?:\\s*[*\\/]\\s*(?&value))*)(?<value>\\d+|\\(\\s*(?&sum)\\s*\\)))\\s*(?&sum)\\s*/';

    private const JSON = '/(?(DEFINE)(?<value>\\s*(?:(?&string)|(?&number)|(?&array)|(?&object)|true|false|null)\\s*)(?<string>"(?:[^"\\\\]|\\\\.)*+")(?<number>-?\\d+(?:\\.\\d+)?)(?<array>\\[(?:(?&value)(?:,(?&value))*)?\\s*\\])(?<object>\\{(?:\\s*(?&string)\\s*:(?&value)(?:,\\s*(?&string)\\s*:(?&value))*)?\\s*\\}))(?&value)/';

    /**
     * The tree as name "text", children in brackets.
     */
    private static function outline(Node|Token $node): string
    {
        if ($node instanceof Token) {
            return $node->name;
        }

        $children = [];

        foreach ($node->children as $child) {
            $children[] = self::outline($child);
        }

        return $node->name . ' "' . $node->text . '"' . ($children === [] ? '' : ' [' . implode(', ', $children) . ']');
    }

    #[Test]
    public function namedGroupsAreTheNodesOfTheTree(): void
    {
        $tree = (new Parser(RegexGrammar::from(self::ARITHMETIC)))->parse('1 + 2 * (3 - 4)');

        $this->assertSame(
            'pattern "1 + 2 * (3 - 4)" [sum "1 + 2 * (3 - 4)" [product "1" [value "1"], product "2 * (3 - 4)" [value "2", '
            . 'value "(3 - 4)" [sum "3 - 4" [product "3" [value "3"], product "4" [value "4"]]]]]]',
            self::outline($tree),
        );
    }

    #[Test]
    public function recursionOfTheWholePatternIsTheStartRule(): void
    {
        $grammar = RegexGrammar::from('/\\((?:[^()]++|(?R))*\\)/');

        $this->assertTrue((new Parser($grammar))->matches('(a(b)(c(d))e)'));
        $this->assertFalse((new Parser($grammar))->matches('(a(b)'));
    }

    #[Test]
    public function numberedGroupsAreRulesWithoutNodes(): void
    {
        $grammar = RegexGrammar::from('/(\\[(?:\\d|(?1))*\\])/');
        $tree = (new Parser($grammar))->parse('[1[2]]');

        $this->assertSame(['(?1)', 'pattern'], array_keys($grammar->rules));
        $this->assertSame('pattern "[1[2]]"', self::outline($tree));
    }

    #[Test]
    public function aGroupNamedPatternLeavesTheStartRuleItsNumber(): void
    {
        $grammar = RegexGrammar::from('/(?<pattern>a+)b/');

        $this->assertSame('(?R)', $grammar->start);
        $this->assertSame('(?R) "aab" [pattern "aa"]', self::outline((new Parser($grammar))->parse('aab')));
    }

    #[Test]
    public function theModifiersReachTheParts(): void
    {
        $grammar = RegexGrammar::from("/(?<word> [a-z]+ ) \\s (?&word) # two words\n/ix");

        $this->assertSame('pattern "Ab cD" [word "Ab", word "cD"]', self::outline((new Parser($grammar))->parse('Ab cD')));
    }

    #[Test]
    public function aMistakeIsReportedWhereItIs(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('column 7');

        (new Parser(RegexGrammar::from(self::ARITHMETIC)))->parse('1 + (2');
    }

    #[Test]
    #[DataProvider('provideAgreesWithPcreCases')]
    public function agreesWithPcre(string $pattern): void
    {
        $this->assertSame([], RegexGrammar::mismatches($pattern, 100));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAgreesWithPcreCases(): iterable
    {
        yield 'arithmetic' => [self::ARITHMETIC];

        yield 'balanced parentheses' => ['/\\((?:[^()]++|(?R))*\\)/'];

        yield 'JSON' => [self::JSON];

        yield 'a repeat inside a part' => ['/(?<item>a*a)(?:,(?&item))*/'];
    }

    #[Test]
    public function findsWhereAChoiceDoesNotBacktrack(): void
    {
        // PCRE tries (?&a)y when (?&a) leaves y over; the grammar took (?&a) for good
        $this->assertSame(['xy'], RegexGrammar::mismatches('/(?(DEFINE)(?<a>x))(?:(?&a)|(?&a)y)/', 50));
    }

    #[Test]
    #[DataProvider('provideRefusesWhatAGrammarCannotSayCases')]
    public function refusesWhatAGrammarCannotSay(string $pattern, string $message): void
    {
        $this->expectException(ConversionException::class);
        $this->expectExceptionMessage($message);

        RegexGrammar::from($pattern);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRefusesWhatAGrammarCannotSayCases(): iterable
    {
        yield 'backreference' => ['/(a)\\1/', 'the backreference \\g{1}'];

        yield 'condition' => ['/(a)?(?(1)b|c)/', 'the condition'];

        yield 'lookbehind around a call' => ['/(?<a>x)(?<=(?&a))/', 'lookbehind'];

        yield 'lazy repeat of a call' => ['/(?<a>x)(?&a)*?/', 'the lazy repeat (?&a)*?'];

        yield 'option setting between calls' => ['/(?<a>x)(?i)(?&a)/', 'the option setting (?i)'];

        yield 'start option' => ['/(*UCP)(?<a>x)/', 'the start options (*UCP)'];
    }

    #[Test]
    public function aPatternWithoutCallsIsOnePart(): void
    {
        $grammar = RegexGrammar::from('/(a|b)+c?/i');

        $this->assertSame(['pattern'], array_keys($grammar->rules));
        $this->assertTrue((new Parser($grammar))->matches('ABac'));
        $this->assertFalse((new Parser($grammar))->matches('xab'));
    }

    #[Test]
    public function takesAPatternMadeAlready(): void
    {
        $regex = new RegularExpression('(?<list>\\[(?:(?&list)|\\d)*\\])', 'x');

        $this->assertTrue((new Parser(RegexGrammar::from($regex)))->matches('[1[2][]]'));
        $this->assertSame([], RegexGrammar::mismatches($regex, 50));
    }
}
