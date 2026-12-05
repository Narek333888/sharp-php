<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Text\RegularExpressions;

use SharpPhp\Runtime\System\Collections\Generic\List_;

/**
 * System.Text.RegularExpressions.MatchCollection: all matches, a list of Match (Count, [i], foreach, LINQ).
 *
 * @extends List_<Match_>
 *
 * A List<Match> in PHP; .NET's MatchCollection is read-only, so List<T>'s other members are not its.
 *
 * @sharp-hidden Add, BinarySearch, Capacity, Clear, ConvertAll, EnsureCapacity, Exists, Find, FindAll, FindIndex, FindLast, FindLastIndex, ForEach, GetRange, IndexOf, Insert, InsertRange, LastIndexOf, Remove, RemoveAll, RemoveAt, RemoveRange, Reverse, Slice, Sort, TrimExcess, TrueForAll, AddRange
 */
final class MatchCollection extends List_ {}
