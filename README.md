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

**The documentation is at https://eugeneerg.github.io/regular-expression-docs/packages/regex-grammar**: how a pattern becomes a grammar, where the two part
ways and what a grammar cannot say. Try a pattern on the Grammar tab of [the playground](https://eugeneerg.github.io/regular-expression-docs/playground).

## License

MIT
