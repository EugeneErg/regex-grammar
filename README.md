# regex-grammar

Recursive PCRE patterns as parsers. PCRE tells whether a pattern with `(?(DEFINE)…)`, `(?&name)` or `(?R)`
matches, but keeps nothing of what its recursions matched. This package turns such a pattern into a grammar of
[eugene-erg/peg-parser](https://github.com/EugeneErg/peg-parser), whose named groups are the nodes of a tree, and
checks the grammar against PCRE. Patterns are read by
[eugene-erg/regular-expression](https://github.com/EugeneErg/RegularExpression).

```bash
composer require eugene-erg/regex-grammar
```

```php
use EugeneErg\PegParser\Parser;
use EugeneErg\RegexGrammar\RegexGrammar;

$pattern = '/
    (?(DEFINE)
        (?<sum>     (?&product) (?: \s*[-+]\s* (?&product) )* )
        (?<product> (?&value)   (?: \s*[*\/]\s* (?&value) )* )
        (?<value>   \d+ | \( \s* (?&sum) \s* \) )
    )
    \s* (?&sum) \s*
/x';
$arithmetic = RegexGrammar::from($pattern);

$tree = (new Parser($arithmetic))->parse('1 + 2 * (3 - 4)');
// pattern > sum > [product > value "1", product "2 * (3 - 4)" > [value "2", value "(3 - 4)" > sum > …]]

$tree->get('sum')->all('product')[1]->text;   // "2 * (3 - 4)"

(new Parser($arithmetic))->parse('1 + (2');
// ParseException: Unexpected end of input at line 1, column 7, expected /\s*[*/]\s*/, /\s*[\-+]\s*/ or /\s*\)/.
```

`RegexGrammar::from()` takes the pattern with its delimiters and modifiers, or a `RegularExpression`.

## How a pattern becomes a grammar

| In the pattern | In the grammar |
|---|---|
| the whole pattern | the start rule `pattern`, the root of the tree (`(?R)` if a group is named `pattern`) |
| a named group `(?<sum>…)` | a rule `sum` that makes a node `sum` |
| a numbered group that is called, `(…)` with `(?1)` | a rule `(?1)`, which makes no node |
| `(?&sum)`, `(?1)`, `(?R)` | references to these rules |
| `(?(DEFINE)…)` | its groups are rules; it matches nothing |
| everything between the calls | PCRE patterns, matched by PCRE with its own backtracking |

The grammar reads the whole subject, from its start to its end. The modifiers `i`, `m`, `s`, `D`, `U` and `n`
reach every part; `x` is read before.

## Where a grammar and the pattern part ways

Where calls meet a choice or a repeat, the grammar does not backtrack, as no PEG does: a branch that matches is
taken for good, and a repeat repeats as often as it can. `(?&a)|(?&a)y` never matches `xy` as a grammar, where
PCRE tries the second branch.

```php
RegexGrammar::mismatches('/(?(DEFINE)(?<a>x))(?:(?&a)|(?&a)y)/');   // ["xy"]
RegexGrammar::mismatches($pattern);                                 // []
```

`mismatches()` reads strings the pattern matches, and near misses, with the grammar and with the pattern matched
whole, and returns the subjects they read differently, shortest first. Put the longer branch first when it finds
some. An empty list is a good sign, not a proof; `$samples` and `$seed` say how many strings are tried and which.

## What a grammar cannot say

`ConversionException` is thrown for:

- a backreference, `\1` or `\k<name>`: it matches text found before;
- a condition other than `DEFINE`, `(?(1)…|…)`;
- a call that gives back groups, `(?1(2))`;
- a lazy repeat or a lookbehind around calls;
- modifiers that change between calls, `(?i)` or `(?i:…)`, and start options such as `(*UCP)`.

Backreferences and conditions are refused anywhere in the pattern. A lazy repeat, a lookbehind or a modifier
inside a part between calls is PCRE's and works as usual.

## License

MIT
