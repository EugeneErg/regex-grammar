<?php

declare(strict_types=1);

namespace EugeneErg\RegexGrammar;

use LogicException;

/**
 * A pattern that a parsing expression grammar cannot say: a backreference, a condition, a lazy
 * repeat or a lookbehind around calls of groups, modifiers that change inside it.
 */
final class ConversionException extends LogicException
{
}
