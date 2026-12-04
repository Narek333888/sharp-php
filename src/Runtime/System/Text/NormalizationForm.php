<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Text;

/**
 * System.Text.NormalizationForm: the Unicode normalization forms of string.Normalize and string.IsNormalized, with
 * .NET's values.
 */
enum NormalizationForm: int
{
    /** Composed: "é" is "é". */
    case FormC = 1;
    /** Decomposed: "é" is "é". */
    case FormD = 2;
    /** Composed, with compatibility characters replaced: "ﬁ" is "fi". */
    case FormKC = 5;
    /** Decomposed, with compatibility characters replaced. */
    case FormKD = 6;
}
