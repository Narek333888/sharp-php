# Changelog

## 0.27.0

Closer to .NET in the C# that a .NET project and a PHP project share; more than 200 cases checked against .NET 10.
Properties of interfaces (`string Name { get; set; }`) and generic hierarchies (`class DogRepo : IRepo<Dog>` of
`IRepo<T> where T : Entity`) were PHP fatal errors. New: `string.Format`, `string.Join`, `string.Concat`,
`StringBuilder` and `TextWriter` with .NET's overloads (fixtures `net_format_family` and `net_format_family_intl`),
records' `PrintMembers`, enums that hold any number, `System.Enum` as a type, `JsonSerializerOptions.IncludeFields`,
top-level statements with `partial class Program`, `params Span<T>`, and delegates with `ref`, `out` and `in`
parameters. Breaking for code that relied on the old behaviour: tuples in JSON, and SP0117 for a member that a class
of the runtime library does not have in an object initializer.

- Properties of interfaces and abstract properties take null where C# does, as a class's property does: a class's
  `public string Name { get; set; }` for `interface INamed { string Name { get; set; } }` was a PHP fatal error
  ("Type of Nm::$Name must be string"), and so were a property of a class type, `T Item { get; set; }` of
  `IHas<T> where T : Entity` in a class of `IHas<Dog>`, and a property with `get` and `set` bodies; a property that
  implements or overrides another has its PHP type
- A `T` of `where T : Entity` (a class or an interface) takes null in PHP, as in C#: `T Get()` of
  `interface IRepo<T> where T : Entity` in `class DogRepo : IRepo<Dog>`, `abstract T Make()` in `class D : Base<Dog>`
  and `static abstract T Create()` in `class Cat : IMake<Cat>` were PHP fatal errors ("Declaration of
  DogRepo::get(): ?Dog must be compatible with IRepo::get(): Entity"), and `Describe<Animal>(null)` a TypeError
- An array passed as one object is one argument, as in .NET: `string.Format("{0}", numbers)` of an `int[]`,
  `string.Concat((object)numbers)`, `string.Join(",", (object)numbers)` and `sb.AppendJoin(",", (object)numbers)` write
  `System.Int32[]`, and `string.Format("{0}", (object)names)` of an `object[]` writes `System.Object[]` (all wrote the
  elements); `string.Join(",", items)` of a `System.Collections.IEnumerable` writes its `ToString()`
- `string.Format(provider, ...)` and `sb.AppendFormat(provider, ...)` with a `null` provider (threw
  `ArgumentNullException` for `format`), with an `ICustomFormatter` (new: a provider whose `GetFormat` gives one writes
  the arguments) and with a provider of your own (its `NumberFormatInfo`); an `IFormattable` argument gets the provider
- `IFormatProvider.GetFormat`, also of `CultureInfo`, `NumberFormatInfo` and `DateTimeFormatInfo`; a provider of your
  own works where a culture does: `1.5.ToString(provider)`, `double.Parse(text, provider)` (threw `InvalidCastException`
  or did not compile)
- `TextWriter.Write` and `WriteLine` (a `StringWriter`, a `StreamWriter`, `Console.Out`) take .NET's overloads:
  `writer.Write(chars)` writes the chars (wrote `System.Char[]`), `writer.Write(chars, index, count)`,
  `writer.Write("{0}", numbers)` writes `System.Int32[]`; `new StringWriter(culture)` and `writer.FormatProvider`
  (numbers and `IFormattable` values in the writer's culture)
- `sb.Append((object)chars)` and `sb.Insert(0, (object)chars)` write `System.Char[]` (wrote the chars)
- An `IFormattable` gets the current culture from `Console.WriteLine(value)` and `writer.Write(value)`, and none from
  `Console.WriteLine("{0}", value)`, as in .NET (got none, and the culture from a `StringWriter`'s format)
- `Console.WriteLine(culture)` and `sb.Append(culture)` write the culture's name (wrote nothing)
- `Func<string, object[], string> f = string.Format` and other delegates of a method whose overloads are several PHP
  methods call the overload the delegate's parameters fit
- A null array in `writer.Write("{0}", (object[])null)` throws `ArgumentNullException` for `args` (`arg` for a
  `StreamWriter` and the console), as .NET's
- Records have C#'s `PrintMembers(StringBuilder)`, which `ToString()` calls: a record can override it
  (`protected override bool PrintMembers(StringBuilder builder)` was SP0115), declare it (it was not called), call it
  and call `base.PrintMembers(builder)`; a derived record keeps a base record's `sealed override ToString()` (PHP's
  `Cannot override final method`). Fixture `net_record_print_members`
- A field or auto-property of an enum type without a value holds the enum's member of value 0, as in C#
  (`public OrderStatus Status { get; set; }` was null: it wrote nothing, and `(int)order.Status` threw
  `NullReferenceException`); also in a struct, a static field, and of a `[Flags]` enum and `HttpStatusCode` (`0`).
  Fixture `net_enum_defaults`
- An enum of the program holds any number, as in C#: `(Color)7`, `Color.Blue + 1`, `c += 3`, `c++` past the last
  member (`for (var c = Color.Red; c <= Color.Blue; c++)` threw `ArgumentException` at its end), `~c`, `a | b` of
  an enum without `[Flags]` (was SP1010), `Enum.Parse<Color>("7")`, `Enum.TryParse`, `Enum.ToObject`, and the field,
  array item and `default` of an enum without a member of value 0 (were null) are values that no member has: they
  write their number, compare, sort, format (`"D"`, `"X"`), hash, box (`o is Color`, `(Color)o`), serialize to JSON
  and are `Color` to `GetType()`, as in .NET. The members stay PHP enum cases (`Color::Red`); such a value is an
  `EnumNumber`, and where the program makes them, the enum's type in PHP declarations is `Color|EnumNumber`, so that
  PHP code passes `Color::Red` as before. Fixture `net_enum_numbers`
- `Enum.Parse` and `TryParse` read a number only as the whole text, as .NET: `"Read, 4"` is no value (was 5)
- `System.Enum` as a type, as in C#: `Enum e = Color.Red`, `static string Describe(Enum e)`, `List<Enum>`,
  `Dictionary<Enum, int>`, `o is Enum`, `(Color)e`, `e switch { Color c => ... }`, `e.HasFlag(...)`,
  `e.CompareTo(...)`, `$"{e:D}"`, and generic methods with `where T : Enum` or `where T : struct, Enum` (were SP0029,
  SP1503 and SP0315); `typeof(Enum).Name` is `Enum` (was `Enum_`)
- `params ReadOnlySpan<T>` and `params Span<T>` (C# 13): `Sum(1, 2, 3)`, `Sum()`, `Sum(array)` (was SP0225), and
  in the expanded form a span is better than an array or an `IEnumerable<T>`, as C# 13 picks it (was SP0121)
- Delegates with `ref`, `out` and `in` parameters: `TryParse parse = (string s, out int n) => ...` or
  `(s, out n) => ...` (C# 14) or `int.TryParse`, then `parse("42", out var n)` (was SP1615 and SP0123); a lambda's
  modifiers must be the delegate's (SP1676, SP1677), and a method group's too
- `nameof(List<>)` and `nameof(Dictionary<,>)` (C# 14; was SP1525), and `nameof` of a name that is nothing is SP0103,
  as C#'s CS0103 (`nameof(Nope)` compiled)
- Top-level statements with `partial class Program { ... }`, as in C#: its methods, fields, properties and
  constructors are members of the class whose `Main` the statements are, in any file (was SP8802). `class Program`
  without `partial` is SP0260, and a struct, record or interface SP0261, as C#'s CS0260 and CS0261; a `Main` of
  another class is no entry point next to top-level statements, as in C# (was SP0017)
- The text of SP0101 is C#'s: "The namespace '<global namespace>' already contains a definition for 'A'" (was "The the
  global namespace ..."); `Box` and `Box<T>` say that they would be one PHP class
- `JsonSerializer.Deserialize` reads a number that no member of an enum has, as .NET: `{"Color":7}` is `(Color)7`
  (was a JsonException), in properties, fields, lists, dictionaries and nested classes
- `JsonSerializerOptions.IncludeFields`: public fields are written and read too, after the properties
- Tuples in JSON as .NET writes them: `(1, "a")` is `{}`, and `{"Item1":1,"Item2":"a"}` with `IncludeFields` (was
  `[1,"a"]`); `Deserialize<(int, string)>` reads them (was an error); `Tuple.Create(1, "a")` is
  `{"Item1":1,"Item2":"a"}` (was Item1 to Item7, the others null). Breaking for code that relied on the old
  behaviour: a tuple written with `JsonSerializer` is no longer a JSON array
- `new StringBuilder { Foo = 1 }` of a member that a class of the runtime library does not have is SP0117, as C#'s
  CS0117 (compiled, and PHP made a dynamic property; breaking for such code). Fixture `net_json_fields_enums`
- A number and an enum are an `IFormattable`, as in .NET: `IFormattable f = 5; f.ToString("D3", null)`, and
  `(object)color is IFormattable` and `is IComparable` are true (were SP0029, and false). Fixture `net_system_enum`
- `color == 0` and `0 != flags` compare with the enum's value 0, as in C# (compared with the int: `color == 0` was
  false for the member of value 0, and `flags != 0` always true)
- `x == default` and `default != x` compare with the default value of x's type: `color == default` is true for the
  member of value 0, `count == default` for 0 (compared with null: false)
- `o as int? ?? -1`, `o as Color? == null`: a nullable type after `as` before `??`, `==`, `!=`, `&&`, `||` (was
  SP1525). Fixture `net_as_nullable`

## 0.26.2

Windows, checked on Windows by CI from now on: the tests, and the README's commands in Command Prompt, PowerShell 5.1
and 7 and Git Bash, in a project folder with a space, with PHP without the zip extension.

- `sharp vscode` packages the extension with PHP alone: it failed on PHP for Windows, which comes without the zip
  extension (`Cannot package the VS Code extension: install the PHP zip extension or the zip command`)
- The PhpStorm template quotes the project path (`php "$PROJECT_DIR$/vendor/bin/sharp" lsp`): the server did not start
  in a folder with a space (`Could not open input file: C:/Users/Ann`). A server set up before needs the quotes added
  in **Command:**. On Windows it starts `php`, not `php.exe`, so that LSP4IJ also finds a `php.bat` (Laravel Herd)
- The VS Code extension starts a `php.bat` or `php.cmd`, on the `Path` or set as `sharpphp.php.path` (Laravel Herd has
  one): it said "PHP was not found" or failed with `spawn EINVAL`
- The language server writes PHP's warnings to stderr, and an error while it reports diagnostics (a source that an
  antivirus holds for a moment) is logged and tried again: on stdout a warning broke the connection, and the error
  ended the server
- `HttpClient` trusts Windows' certificate store when php.ini names no file of certificates, as .NET does: HTTPS failed
  with "unable to get local issuer certificate" on PHP for Windows
- On Windows: `DirectoryInfo.CreateSubdirectory` works (it always threw "is not a subdirectory"); `Path.ChangeExtension`
  takes `\` for a separator; `File.WriteAllLines` and `AppendAllLines` end lines with `\r\n`, as .NET and `Console` do;
  a failed `File.Move`, `File.Delete` or `Directory.Delete` throws .NET's exception (`UnauthorizedAccessException`,
  `DirectoryNotFoundException`, ...) instead of `IOException("5) : ...")`
- README: [Windows](README.md#windows), how to set up PHP 8.4, its extensions (PHP for Windows has `mbstring` off, so
  Composer stopped with `requires ext-mbstring`) and Composer, and that Command Prompt takes `vendor\bin\sharp`, not
  `vendor/bin/sharp` (`'vendor' is not recognized as an internal or external command`); `where php` next to
  `which php` in the extension's messages

## 0.26.1

Numbers as an `object`, a `dynamic` or a `T` written as .NET writes them, and `TimeSpan.Parse` as .NET's; each case
checked against .NET 10.

- A `double` or a `float` as an `object`, a `dynamic` or a `T` is written as .NET writes it: `object o = 0.1 + 0.2`
  writes `0.30000000000000004` (it wrote `0.3`) and `object o = 1.1f` writes `1.1` (it wrote `1.10000002384186`), in
  `Console.WriteLine`, `ToString()`, string concatenation, `string.Join` of a `List<object>`, tuples and JSON
  (`JsonSerializer.Serialize(0.1f)` is `0.1`); `o.GetType()` of a boxed `float` is `System.Single`. A PHP float holds
  both types: a value that a `float` holds exactly and that takes a `double` more than 9 digits is taken for a `float`
- `Convert.ToSingle` returns a `float`
- `TimeSpan.Parse` throws .NET's `OverflowException` for a part out of its range (`"24:00"`, `"1:60"`, more days than
  a TimeSpan holds: it was a `FormatException`, or PHP's type error), reads `d:hh:mm:ss` and leading zeros
  (`"1:02:03:04"`, `"0000001:02"`) and rounds a longer fraction that starts with zeros to a tick, as .NET does;
  `TimeSpan.MinValue` is written to its last tick
- `Math.Pow(0, -1)` is ∞ without PHP's deprecation notice
- `double.IsFinite`, `IsPositiveInfinity`, `IsNegativeInfinity`; `IsNegative` and `IsPositive` of a `double` and a `float` read the
  sign bit, as .NET does (`-0.0` and `NaN` are negative)

## 0.26.0

.NET's overloads for `Math` and `Console.Write`/`WriteLine`, picked as C# picks them, and delegates checked as C#
checks them; each case checked against .NET 10. 671 of 691 C# programs of the rules corpus get .NET's errors exactly.

- `Math.Abs`, `Max`, `Min`, `Clamp`, `Sign`, `Floor`, `Ceiling`, `Truncate` and `Round` have .NET's overloads, so a
  call has C#'s type and errors: `Math.Abs(5u)` is a `long`, `Math.Abs((byte)1)` a `short`, `Math.Max(1.1f, 0f)` a
  `float` that prints `1.1` (it printed `1.100000023841858`), `Math.Max(1L, 1ul)` a `ulong`; `Math.Round(5)`,
  `Math.Floor(5)` and `Math.Sign(5ul)` are ambiguous (SP0121, they compiled), naming the two methods C# names
- `Console.Write` and `WriteLine` have .NET's overloads: `Console.WriteLine(chars, 1, 2)` writes those chars (it
  wrote `System.Char[]`), with .NET's exceptions for a range outside the array; `Console.WriteLine(null)` is SP0121,
  `Console.WriteLine(1.5f, 1)` and `Console.WriteLine(1, 2, 3)` SP1503 with C#'s types (they compiled)
- Their parameters have .NET's names for named arguments: `Math.Max(val1: 1, val2: 2)`, `Console.WriteLine(format:
  "{0}", arg0: 1)` (they were SP1739); `Math.Max(a: 1, b: 2)` is SP1739, as in C# (the PHP names compiled)
- An array of a value type is one argument of `params object[]`, as in C#: `Console.WriteLine("{0}", new[] { 1, 2 })`
  writes `System.Int32[]` (it wrote `1`)
- A method group converts to a delegate as in C#: the overload the delegate's parameters pick
  (`list.ForEach(Console.Write)`, `Action<char[], int, int> w = Console.Write`), never by boxing or a numeric
  conversion: `Action<Guid> w = Console.WriteLine` and `Action<short> w = F` of `F(int)` are SP0123, naming the method
  C# names (`'Console.WriteLine(object?)'`, `'X.F(int)'`); delegates in these messages are named as C# names them
  (`'Action<List<int>>'`)
- A lambda has as many parameters as its delegate: `Func<int, int> f = (a, b) => 1`, `Action<int> a = () => { }` and
  `Action a = delegate (int x) { }` are SP1593 (they compiled); `delegate { }` without a parameter list fits any
- The value of an expression-bodied lambda converts to what the delegate returns, as a `return` does: `Func<int, int>
  f = x => "s"` is SP0029 (it compiled), and `Func<int, decimal> f = x => x` returns a decimal
- `Comparison<T>` is `(T, T) => int` (it was a delegate without parameters, so its lambda's parameters had no type)
- A `dynamic` argument binds a runtime method at run time, as in C#: `Math.Round(d)` of a `dynamic d`
- Constants convert as in C#: an argument out of its parameter's range is SP1503 (`F(1000)` of `F(byte b)`; a
  declaration stays SP0031), a `long` constant converts to `ulong` (`ulong u = 1L`), and `ulong` to `decimal`
- `int? n; decimal d = n;` is SP0266 (it compiled): a lifted conversion gives a nullable; `decimal? d = n` is fine
- `new object()` is an `object`, not `dynamic`: `throw new object()` is SP0266 and `using (var s = new object())`
  SP1674 (they failed at run time)
- A call reports every argument that does not convert, as C# does (`Math.Max("a", 1000)`: both), and an ambiguous
  call (SP0121) names the two candidates C# names
- A value of an unconstrained type parameter converts to `object` only: `Console.WriteLine(item)` of a `T item` is
  `WriteLine(object?)`
- Helper methods of the runtime library that are no .NET members (`@internal`) cannot be called from C# code
- Editor: parameter info shows .NET's overload for the arguments typed so far (`object? arg1` of
  `Console.WriteLine("{0} {1}", 1, `)
- Compiling nested calls of overloaded runtime methods (`Math.Max(a, Math.Max(b, ...))`) looks at each argument once

## 0.25.0

Compiler errors as Roslyn reports them, each checked against .NET 10: where C# puts them, its wording and names, and
checks that were missing. 670 of 691 C# programs of the rules corpus get .NET's errors exactly (667 before).

- Errors are where C# reports them: a declaration at its name (`F` of `int F()`, the `T` of `void Put(T item)` that
  breaks variance, a destructor's name after `~`, an operator at `operator +`, a conversion at its type), an
  expression where it starts (`a + b`, `x.Y = 1`, `"x".Size = 2`), a member access at the member's name (`?.` at its
  dot), `new T(...)` at `T`, a lambda that does not return a value at its `=>`, a missing `;` right after the token
  before it when a line break follows (`var x = 1` at the end of `1`), the implicit `base()` of a constructor at its
  name, an extension method outside a static class at the class, and more (CS0128, CS0136, CS0159, CS0516, CS0768,
  CS0822, CS0847, CS1059, CS1061 of `Add`, CS1674, CS8127, CS8173, CS8980, ...)
- Messages name types as C# does: without their namespaces (`'List<int>' does not contain a definition for ...`,
  `'Dictionary<string, int>.KeyCollection'`), with the namespaces in conversion errors (`Cannot implicitly convert
  type 'System.Func<Animal>' to 'System.Func<Dog>'`), methods with their parameters' modifiers and without `this` of
  an extension method's receiver, the values of duplicate case labels as .NET prints them (`'a'`, `"a"`, `True`)
- C#'s wording: `; expected` (SP1002), `) expected` (SP1026), `} expected` (SP1513), `{ expected` (SP1514), `Syntax
  error, ',' expected` (SP1003), `Invalid expression term` (SP1525, it was SP1003); `'B' does not implement inherited
  abstract member 'A.Size.get'`; CS0736, CS1983, CS1997 (`Since 'P.F()' is an async method ...`), CS0127 (`Since
  'P.Main()' returns void ...`), CS0411 naming the method, CS1918, CS0200 of an extension property
  (`'E.extension(string).Size'`), CS0828 (`'lambda expression'`), CS0117 for a property pattern (`{ Z: 1 }`), the
  extension block errors CS9282, CS9283 and CS9303
- A method group (a method named without a call) is checked as C# does: `Action<int> a = F` of `int F()` is SP0123
  (it compiled), `Func<string> g = F` SP0407, `int n = F` SP0428 (it was SP0029 with a delegate type), `var f = F` of
  several methods `F` SP8917, `M(F)` names `'method group'` in SP1503; `s.Trim` and `items.Count` of a string or a
  sequence without a call get C#'s errors too (SP1010 where C# would make a delegate of them); `s.Length()` and
  `c.Name()` of a property or a field are SP1955 (they were SP1061)
- `(Func<Dog>)f` of a `Func<Animal>` is an explicit conversion, as in C#: SP0266 without the cast (it was SP0029)
- A `switch` whose last section falls out of it is SP8070, as C#'s CS8070 (it was SP0163); `goto case 5` without such
  a label names it: `No such label 'case 5:' ...`
- The members a class leaves out of a collection interface are reported in C#'s order, each with the interface that
  declares it (`ICollection.Count` of an `IList`, `ICollection<KeyValuePair<string, int>>.Clear()` of an
  `IDictionary<string, int>`), its parameters (`ICollection.CopyTo(Array, int)`, `IList.Add(object?)`) and an indexer
  once; all of them at the type of the base list
- More errors of one file are reported at once (statements, members, the cases of a `switch`)
- A library class that was loaded while another one's method was read made that method lose its type parameters:
  `ImmutableHashSet.Create(1, 2)` was an `ImmutableHashSet<TItem>` in messages

## 0.24.0

Classes that implement the interfaces of the library as C# has them, each checked against .NET 10 (the fixture
`net_implementations`, whose expected output is .NET's, and the positions and messages of Roslyn's errors): `T?` of
a value type, the nullability .NET declares in the editor's "Implement interface", `IFormattable` implementations,
and the errors of a class that does not implement its interfaces where C# reports them.

- Editor: `class Banana : IEnumerable` without `using System.Collections;` is SP0305, as C#'s CS0305 (only
  `IEnumerable<T>` is imported); the quick fix adds `using System.Collections;`, as Visual Studio's (for SP0305 and
  SP0308, the type of that name and number of type arguments: `IComparer`, `IList`; none for `List`)
- Editor: a using directive a quick fix adds goes after the file's others, also after a file-scoped namespace
  (`namespace App; using System;`); it went to the top of the file
- The errors of a class that does not implement its interfaces or base class are where C# reports them (they were
  at the start of the declaration, `class`): an interface member not implemented (SP0535, SP0738, SP0736, SP0737,
  SP0277, SP8854) at the type of the base list that brings the interface in, the whole of it (`IEnumerable<int>`;
  `IB` for a member of `IA`, `interface IB : IA`), an inherited abstract member (SP0534) and a less accessible base
  (SP0060, SP0061) at the class's name, SP0506 and SP0513 at the member's name; each checked against .NET 10
- `T?` of an unconstrained type parameter (or one constrained to a class, an interface or `notnull`) is `T` itself
  when `T` is a value type, as in C#: `new Box<int>().V` of `T? V` is an `int` (it was `int?`: `int x = box.V` was
  SP0266), and `int Compare(int x, int y)` implements `int Compare(T? x, T? y)` of an `IComparer<int>` (it was
  SP0535); `where T : struct` keeps `T?` as `Nullable<T>`
- The errors of a missing member name it with the class's type arguments, as C# does:
  `IComparer<string>.Compare(string?, string?)`, `Comparer<int>.Compare(int, int)`,
  `IReadOnlyDictionary<string, int>.TryGetValue(string, out int)`, `IComparable<A>.CompareTo(A?)`,
  `IComparable<int>.CompareTo(int)` (they were `IComparer.Compare(T, T)`, `IComparable<T>.CompareTo(T)`)
- Editor: "Implement interface" writes the nullability .NET declares (without it, C# warns CS8767):
  `Compare(object? x, object? y)` of `IComparer`, `Compare(string? x, string? y)` of an `IComparer<string>`,
  `Compare(int x, int y)` of an `IComparer<int>`, `CompareTo(int other)` of an `IComparable<int>`, `object? Value`
  of `IDictionaryEnumerator`, `ToString(string? format, IFormatProvider? formatProvider)` of `IFormattable`, and
  `public new bool Equals(object? x, object? y)` of `IEqualityComparer`, as Visual Studio writes them
- A class that implements `IFormattable` works (PHP stopped it: its `toString()` did not match the interface's);
  `$"{value:F}"`, `string.Format("{0:F}", value)`, `$"{value}"`, `Console.WriteLine(value)` and
  `TextWriter.Write(value)` call its `ToString(format, formatProvider)`, and `"" + value` its `ToString()`, as .NET
  does. A class that implements an interface of the runtime library takes what its PHP methods take (null, and
  their optional parameters)
- A class that implements `IReadOnlyDictionary<TKey, TValue>` with its get-only indexer compiles (it was SP0535,
  `this[object]`, for a setter that the interface does not have)
- The fixture `net_implementations`: classes that implement `IComparer<T>`, `IEqualityComparer<T>`, `IComparer`,
  `IEqualityComparer`, `IComparable<T>`, `IEquatable<T>`, `IFormattable`, `ISet<T>`, `IDictionaryEnumerator` and
  `IReadOnlyDictionary<TKey, TValue>`, subclasses of `Comparer<T>` and `EqualityComparer<T>`, and `T?` of value
  types, with .NET's output

## 0.23.0

More of C# as .NET 10 has it, each checked against .NET (the fixtures `net_object`, `net_typeparams`,
`net_negsign_intl` and `net_http`, whose expected output is .NET's, the C# rules of `csharp-rules.txt`, and
`tests/HttpClientTest.php`, whose expected output is .NET's on the same server): `object` and type parameters as C#
checks them (`object` was `dynamic`: its members and operators were bound when the program ran), the culture's
negative sign in integers joined to strings, and `HttpClient` as .NET's.

- A value of type `object` (`object?`, `System.Object`) has `object`'s members: `ToString()`, `Equals(x)`,
  `GetHashCode()` and `GetType()`, and the extension methods of `object`. Other members are SP1061 (`o.Length`,
  `o.Count()`; SP1929 for an extension method of another type, SP0117 in a property pattern `o is { Length: 3 }`),
  `object.Equals(a, b)` and `object.ReferenceEquals(a, b)` through a value SP0176, too many arguments SP1501
- Its operators are `==` and `!=` with a reference type (`o == 1` is SP0019) and `+` with a string (`o + "!"`); the
  others are SP0019 (`o + 1`, `o < 2`, `o && b`, `o += 1`) and SP0023 (`-o`, `!o`, `o++`). It cannot be indexed
  (SP0021), enumerated with `foreach` (SP1579), called (SP0149) or awaited (SP1061), and converts implicitly only to
  `object` and `dynamic`: `int i = o`, `string s = o`, `if (o)`, `throw o` and an `object` argument for another
  parameter type are SP0266 (SP1503), as in C#. A cast, `is`, `as` and patterns work as before
- `c ? o : 1` is an `object`, as `new[] { o, 1 }` is an `object[]`
- The runtime library's members that .NET types `object` are `object`s: an `ArrayList`'s and a `Hashtable`'s elements
  (and those of `foreach` over them), `DictionaryEntry.Key` and `Value`, `IEnumerator.Current`, `Array.GetValue()`,
  `Clone()`, `PropertyInfo.GetValue()`, `FieldInfo.GetValue()`, `MethodInfo.Invoke()`, `Activator.CreateInstance(Type)`,
  `Convert.ChangeType()`, `Enum.Parse(Type, string)` (`Color c = Enum.Parse(typeof(Color), "Red")` is SP0266),
  `Task.AsyncState`, `FormattableString.GetArgument()`, `ArgumentOutOfRangeException.ActualValue`, ...
- `Parallel.ForEach`, `Parallel.ForEachAsync` and `AggregateAsync` with a seed give their lambdas the element's type
  (and the seed's), as .NET's generic methods do
- A type parameter without a class or interface constraint (`T`, `where T : notnull`, `struct`, `class`, `new()`) has
  `object`'s members and operators too (`t.Length` is SP1061, `foreach (var x in t)` SP1579, `t[0]` SP0021), and
  converts implicitly only to `object`, `dynamic` and itself: `int i = t` and `U u = t` are SP0029 (SP0266 to an
  interface, SP1503 for an argument), `(int)t` and `(T)5` SP0030 (`(int)(object)t` is the way, as in C#), `return
  null` SP0403 without the `class` constraint (`T?` of `struct` T takes it), and `o as T` SP0413 without a class
  constraint; `o as int` is SP0077
- A number, a string or a bool given to a parameter (or returned, or stored in a field) of type `IComparable`,
  `IComparable<T>`, `IEquatable<T>`, `ICloneable` or `IFormattable` was a PHP `TypeError`, and `(IComparable)o` of
  one an `InvalidCastException`: they work, and `(IComparable<string>)o` of an int throws .NET's
  `InvalidCastException`, as in .NET; a `List<IComparable>` takes them
- `dynamic`, and the results of untyped PHP code (a Laravel model's magic calls), are bound when the program runs, as
  before
- An integer joined to a string by `+`, or put in an interpolated string, is written with the current culture's
  negative sign, as .NET writes it (sv-SE's `−`, U+2212; it was `-` whatever the culture): the compiled code calls
  `Op::intText()` for an integer that may be negative (not for a constant that is not, or an unsigned integer)
- `HttpClient` has .NET's shape: `Timeout` is a `TimeSpan` (it was seconds; `Timeout.InfiniteTimeSpan` too), the
  headers are `DefaultRequestHeaders` (`AddDefaultHeader` is gone: `DefaultRequestHeaders.Add(name, value)`), with
  `Authorization`, `Accept` and `UserAgent` as objects of `System.Net.Http.Headers`; `SendAsync` sends an
  `HttpRequestMessage` with an `HttpMethod`; `PatchAsync`, `GetByteArrayAsync`, `GetStreamAsync`, a
  `CancellationToken` for each request, `CancelPendingRequests`, `MaxResponseContentBufferSize`; its properties can
  change only before the first request (`InvalidOperationException`), as in .NET
- `HttpResponseMessage.StatusCode` is a `System.Net.HttpStatusCode` (it was an `int`: `$"{response.StatusCode}"` is
  `NotFound`, `(int)response.StatusCode` is 404, and a status .NET has no name for, 418, is a value too); the
  response's `Headers` are the response's alone, its body's are `Content.Headers` (`ContentType`,
  `ContentLength`), as .NET separates them (`response.Headers["Content-Type"]` was a lookup .NET does not have);
  `ReasonPhrase` is the server's; `RequestMessage` is the request, with the address the redirects ended at
- Headers are checked as .NET checks them: a request header in a body's headers (`Content-Type` in
  `DefaultRequestHeaders`) is an `InvalidOperationException`, an invalid name or a second `Authorization` a
  `FormatException`; requests are sent with only their headers (curl's `Accept: */*` and `Expect: 100-continue`
  are left out) and `Content-Length: 0` for a `POST`, `PUT` or `PATCH` without a body
- `HttpRequestException` has `HttpRequestError`, and its message and inner exception are .NET's when the server
  cannot be reached (`Connection refused (127.0.0.1:1)`, a `SocketException`, with `System.Net.Sockets`'
  `SocketError`, `System.ComponentModel.Win32Exception` and `System.Runtime.InteropServices.ExternalException`);
  the timeout is a `TaskCanceledException` ("... HttpClient.Timeout of 100 seconds elapsing.", a `TimeoutException`
  in it); `new HttpRequestException()`'s message is .NET's
- `StringContent(text, encoding, mediaType)`, `StringContent(text, MediaTypeHeaderValue)`, `ByteArrayContent` and
  `FormUrlEncodedContent`, with .NET's Content-Type; `ReadAsStringAsync` decodes the charset (`iso-8859-1`) and a
  byte order mark
- `default(RegexOptions)` (and of the library's other `[Flags]` enums, and `HttpStatusCode`) is the value 0 (it was
  null), and `RegexOptions o = default;` compiles (it was SP0266); `Enum.GetName(value)`, the generic form, compiles
- An enum of the library may hold a number it has no name for, as a C# enum does: `HttpStatusCode` is a class whose
  values are any numbers (the base of `[Flags]` enums, `EnumValue`); `Enum.GetValues` of such an enum is sorted by
  value, with a number that has two names twice, as .NET's
- Breaking for code that relied on the old behaviour: what C# rejects with an `object` or a `T` above is now an error
  (casts fix it, as in C#: `((string)o).Length`, `(int)list[0] + 1`); `dynamic` keeps the old behaviour. A parameter,
  result or field of type `IComparable`, `IComparable<T>`, `IEquatable<T>`, `ICloneable` or `IFormattable` is
  declared `mixed` in the PHP code; the runtime library has `Op::castInterface()` (internal) for compiled code.
  `HttpClient`'s members that .NET does not have are gone, as above: `http.AddDefaultHeader(n, v)` is
  `http.DefaultRequestHeaders.Add(n, v)`, `http.Timeout = 30` is `TimeSpan.FromSeconds(30)`, an `int` from
  `response.StatusCode` is `(int)response.StatusCode`, `response.Headers["X"]` is `response.Headers.GetValues("X")`
  (and `Content-Type` is `response.Content.Headers.ContentType`), and `HttpContent` is abstract (`StringContent`,
  `ByteArrayContent`)

## 0.22.0

More of C# as .NET 10 has it, each checked against .NET (the fixtures `net_smallgaps`, `net_smallgaps_intl` and
`net_apiextra`, whose expected output is .NET's, and the C# rules of `csharp-rules.txt`).

- `System.Collections`' non-generic `IComparer` and `IEqualityComparer`: classes of the program implement them, and
  `ArrayList.Sort` and `BinarySearch`, `Array.Sort` and `BinarySearch` and `new Hashtable(comparer)` take them, as
  .NET's do. `StringComparer` is both, `Comparer<T>.Default` an `IComparer` and `EqualityComparer<T>.Default` an
  `IEqualityComparer`
- A cast to a collection interface (`(IList<int>)o`, `(System.Collections.ICollection)o`) is checked at run time: an
  `InvalidCastException` where the value is not one (it passed anything)
- `IComparable`, `IComparable<T>`, `IEquatable<T>`: a number, a string, a char or an enum is `IComparable` and
  `IComparable<itself>` (`IComparable<string> c = 5` is SP0029); a class of the program is what it implements, and may
  implement both `IComparable<T>` and `IComparable` (it was SP1010); `CompareTo` and `Equals` through the interface
  call the object's. `DateTime`, `DateTimeOffset`, `DateOnly`, `TimeOnly`, `TimeSpan`, `decimal`, `Guid`, `Version`,
  `BigInteger` and `Rune` implement them, `Index` and `Range` `IEquatable<T>`
- A string is an `ICloneable` (`ICloneable c = "x"; c.Clone()`). `MemberwiseClone()` (also `this.` and `base.`) copies
  the object, and the structs in its fields, as .NET does (it was SP0103)
- `x is MyNaN` and `x is C.N` where the constant is `double.NaN` (also through other constants, `const double M = N`)
  match NaN (they never did)
- Delegates: the natural type of a method or a lambda with optional or params parameters keeps them, as C#'s anonymous
  delegate types do (`var f = Sum; f(1, 2, 3)` of `Sum(params int[] xs)` was SP1593; `var g = (int a = 3) => a;
  g()`); a lambda's parameter may be `params` (`(params int[] xs) => xs.Sum()`, SP1002 before); a declared delegate's
  default values are passed for the arguments left out (`delegate int D(int a, int b = 5)`: `d(1)` passes 5, whatever
  the lambda it holds) and its `params` parameter takes elements. A call with too few arguments is SP7036 (it was a PHP
  `ArgumentCountError` at run time), and the messages name the delegate as C# does (`'D'`, `'<anonymous delegate>'`,
  the parameter `obj` of `Action<T>`)
- `PriorityQueue.UnorderedItems`; `typeof(C).GetInterfaces()` of a class of the program lists the collection
  interfaces it (or a base class) implements; `new AggregateException((Exception[])null)` and `new
  AggregateException(message, (Exception)null)` throw .NET's `ArgumentNullException`; a LINQ method on a null
  `List<T>?` throws `ArgumentNullException` (`source`), as on an array
- `System.Collections.IDictionary` (it was SP0246): a `Hashtable` and the library's dictionaries (`Dictionary`,
  `SortedDictionary`, `SortedList`, `OrderedDictionary`, `ConcurrentDictionary`, `ReadOnlyDictionary`, the immutable
  and frozen ones) are `IDictionary`s, with .NET's members: `this[object]` (null for a missing key), `Add`, `Remove`,
  `Contains`, `Clear`, `CopyTo`, `Keys` and `Values` (`ICollection`s), `IsReadOnly`, `IsFixedSize`; `foreach` gives
  `DictionaryEntry` values, `GetEnumerator()` (also a `Hashtable`'s) an `IDictionaryEnumerator` (`Key`, `Value`,
  `Entry`); `x is IDictionary` and `GetInterfaces()` know them, and `new Hashtable(dictionary)` takes any of them. A
  class of the program implementing `IDictionary` is SP1010 (not supported)
- Pattern variables of a switch expression arm, and of the condition of a `while` or `do` loop, are visible only there,
  as in C#: `o switch { string q => q, _ => q }` and using `w` after `while (o is int w) ...` are SP0103 (they
  compiled); two arms may each declare their own `q`
- `Enum.Parse<TEnum>(text, ignoreCase: true)` ignores case (the named argument was not read), and `Enum.Parse` takes
  .NET's parameter names (`value:`, `enumType:`)
- Strings compared with a culture kind of `StringComparison` are equal as the culture's order sees them, as in .NET:
  `string.Equals("\u00e9", "e\u0301", StringComparison.InvariantCulture)` is true (it was false while `Compare` gave 0),
  and so are `StringComparer.InvariantCulture`, `CurrentCulture` and `Create(culture, ...)`'s `Equals`, `GetHashCode`
  and the `Dictionary` and `HashSet` that use them (needs `intl`, as every culture's order)
- `InvariantCulture` comparisons use the invariant culture's order whatever the current culture is (with sv-SE they
  put `"ä"` after `"z"`)
- An integer's `ToString()`, and `string.Format`, `Console.WriteLine`, `string.Join`, ... of one, write the current
  culture's negative sign (sv-SE's `−`, U+2212), as a double's did
- `encoding.ToString()` is the name of .NET's class (`System.Text.UTF8Encoding+UTF8EncodingSealed` for `Encoding.UTF8`;
  it was `System.Text.Unicode(UTF-8)Encoding`)
- The runtime library's classes have only .NET's members (SP1061/SP0117 for the others, as C#'s CS1061/CS0117): not
  PHP's own methods (an exception's `GetMessage()`, `GetCode()`, `GetTraceAsString()`; an enum's `Cases()`,
  `From()`), not the members .NET implements explicitly (`HashSet<T>.IsReadOnly`, `ExpandoObject`'s `Add`,
  `ContainsKey`, `Remove`, `TryGetValue` and `Count`), not those of a PHP base class that .NET's class lacks
  (`MatchCollection.Add`, `Find`, `Sort`, ...; the immutable builders' `Capacity`, `TrimExcess`, ...;
  `ConstructorInfo.ReturnType`; `ValueTask.Delay`), and not `Console.SetTitle(...)` and the other setters of
  properties as methods, `RandomNumberGenerator.FixedTimeEquals` (it is `CryptographicOperations`'),
  `Type.GetGenericTypeArguments()` (`GenericTypeArguments`), `string.WHITE_SPACE`; members by name of an
  `ExpandoObject` need `dynamic`, as in C#
- `ExpandoObject` is an `IDictionary<string, object>` (`Add` of a name it has is .NET's `ArgumentException`)
- Static properties without a setter cannot be assigned (`Console.Out = writer` is SP0200; `Console.SetOut(writer)`
  is the method); `Environment.CurrentDirectory` can (it compiled and failed when run), and so can the new
  `Environment.ExitCode` (the program's exit code when `Main` returns no number), `Regex.CacheSize` and
  `CultureInfo.DefaultThreadCurrentUICulture`; `CultureInfo.CurrentUICulture` keeps what is assigned (it ignored it),
  and `DefaultThreadCurrentCulture` is null until set and does not change the program's `CurrentCulture`, as in .NET
- `new ValueTask()` and `new ValueTask<int>()` (completed: `0` for the int)
- New errors where C# has them: a cast or `as` from a sealed class or a struct of the program to an interface it does
  not implement, or back (SP0030, SP0039; collection interfaces too); a pattern variable named as a local of an
  enclosing scope (SP0136); an anonymous delegate with a params parameter given where a `Func` is expected (SP0029)
- Breaking for code that relied on the old behaviour: a class of the program converts to `IComparable` or
  `IComparable<T>` only if it implements it; `new Hashtable(d)` takes an `IDictionary` (a `Dictionary<TKey, TValue>`
  is one; an `IDictionary<TKey, TValue>` variable needs a cast, as in C#); the comparer of `ArrayList.Sort`,
  `ArrayList.BinarySearch` and `new Hashtable(...)` is the non-generic `IComparer` or `IEqualityComparer` (a class of
  the program implements that one);
  and the errors above, among them the members of the runtime library's classes that .NET's classes do not have
  (above). The runtime library has the new interfaces `SharpPhp\Runtime\System\Collections\IComparer`
  and `IEqualityComparer`, and `Op::castSequence()`, `Op::cloneOf()` and `Op::memberwiseClone()` (internal) for
  compiled code; a class of the program that implements a collection interface has the tag `@sharp-interfaces` in its
  doc comment, which `GetInterfaces()` reads

## 0.21.0

`System.Collections`' non-generic interfaces as C# has them, each checked against .NET 10. "Implement interface" for
`class C : IEnumerable` wrote `public IEnumerator<object> GetEnumerator()`, which C# rejects (CS0738): `IEnumerable`
without type arguments was taken as `IEnumerable<object>`, and the generic and non-generic interfaces were one.

- `IEnumerable`, `ICollection` and `IList` without type arguments are `System.Collections`' (with
  `using System.Collections`, or written `System.Collections.IList`), `IEnumerator` the non-generic enumerator. Each
  has its own members: `GetEnumerator()` of an `IEnumerable` is an `IEnumerator` (`object Current`, `MoveNext`, `Reset`,
  no `Dispose`), of LINQ only `Cast<T>()` and `OfType<T>()` apply (`Count()` is SP1061); `ICollection` has `Count`,
  `CopyTo(Array, int)`, `IsSynchronized` and `SyncRoot`; `IList` `object this[int]`, `int Add(object)`, `void
  Remove(object)`, `Contains`, `IndexOf`, `Insert`, `RemoveAt`, `Clear`, `IsFixedSize` and `IsReadOnly`
- Conversions as .NET's: an `IEnumerable<T>` is an `IEnumerable`, a string and any collection too; an `ICollection` or an
  `IList` is what implements it in .NET (a `List<T>`, an array, an `ArrayList` an `IList`; a `Dictionary`, a `Queue`, a
  `SortedSet` an `ICollection`; a `HashSet<T>` neither). From a non-generic interface to a generic one takes a cast
  (SP0266). `x is IEnumerable`, `is ICollection` and `is IList` test the same at run time (a string is an
  `IEnumerable`), and `typeof(...).GetInterfaces()` names them
- `ArrayList`, `Hashtable` and `BitArray` are only non-generic collections: `list.Select(...)` is SP1061 (write
  `list.Cast<object>().Select(...)`), and they are no `IEnumerable<object>` (SP0266); `foreach` and `GetEnumerator()`
  give `object`s
- A class implementing a collection interface is checked as C# checks it: `IEnumerable<T>` also needs
  `IEnumerator IEnumerable.GetEnumerator()` (SP0535, or SP0738 when the public `GetEnumerator()` has another type),
  `IEnumerable` an `IEnumerator GetEnumerator()`, `IEnumerator<T>` `object IEnumerator.Current`, and the members of an
  `ICollection<T>`, `IList<T>`, `ICollection` or `IList` their types (`int Count`, `bool Remove(T)`, `int Add(object)`:
  SP0738). "Implement interface" writes those members, the explicit ones too, and adds `using System.Collections`
  when needed; its stubs of `IDictionary`, `ISet`, `IAsyncEnumerable`, `IAsyncEnumerator` and `IAsyncDisposable` are
  what C# accepts
- `IEnumerator` and `System.Collections.IEnumerator` are iterator return types; an iterator with only `yield break` is
  empty (its PHP was invalid)
- `ICloneable`: arrays, `ArrayList`, `Hashtable`, `BitArray`, `CultureInfo` and `NumberFormatInfo` implement it, and
  classes of the program can
- A string given to an extension method of the program that takes an `IEnumerable<char>` or an `IEnumerable` is a
  sequence of its chars (it was a PHP `TypeError`). `ToString()`, `Equals` and `GetHashCode` of an `IEnumerable<T>`
  compile (SP1061)
- Breaking for code that relied on the old behaviour: `IEnumerable` without type arguments needs
  `using System.Collections` (SP0305), a class implementing `IEnumerable<T>` needs `IEnumerator
  IEnumerable.GetEnumerator() => GetEnumerator();` and one implementing `IEnumerator<T>` `object IEnumerator.Current
  => Current;`, `array.GetEnumerator()` is the non-generic `IEnumerator`, and LINQ on an `ArrayList`, a `Hashtable` or
  a `BitArray` starts with `Cast<T>()`. `SharpPhp\Runtime\System\Collections\Generic\IEnumerator` extends the new
  `SharpPhp\Runtime\System\Collections\IEnumerator`
- `SharpPhp\Runtime\System\Collections\ListMethods`, `TypeCheck::isEnumerable()` and
  `CollectionTypes::nonGeneric()` (internal) for compiled code; a class or an interface of the program that implements
  `ICollection` or `IList` also implements the PHP marker interface `SharpPhp\Runtime\NonGenericCollection` or
  `NonGenericList` (internal), so that `x is ICollection` tells it from an `ICollection<T>`

## 0.20.0

Null arguments and NaN as .NET has them, each checked against .NET 10 (the fixtures `net_null_args` and `net_nan`,
whose expected output is .NET's). A null collection given to a constructor or to `string.Join` was taken as empty, and
a NaN was unequal to itself where .NET's `Equals` compares.

- A null sequence for a collection's constructor throws .NET's `ArgumentNullException`: `new List<T>(items)`,
  `new HashSet<T>(items)`, `new SortedSet<T>(items)` (`collection`), `new Dictionary<TKey, TValue>(other)`
  (`dictionary` or `collection`) and `new SortedDictionary<TKey, TValue>(other)` (`dictionary`). They made an empty
  collection (`new List<int>((int[])null)` threw `NullReferenceException`). A null comparer is still the default one
- `string.Join(separator, sequence)`, `string.Concat(sequence)` and `StringBuilder.AppendJoin(separator, sequence)` of
  a null `IEnumerable<T>` or `List<T>` throw `ArgumentNullException` (`values`): they gave `""`. `Task.WhenAll`,
  `WhenAny`, `WhenEach` and `WaitAll` of a null sequence throw `ArgumentNullException` (`tasks`), not
  `ArgumentException`
- `encoding.GetString(null)` throws `ArgumentNullException` (`bytes`) and `encoding.GetBytes((string)null)` (`s`), not
  `NullReferenceException`; `encoding.GetBytes(char[])` compiles (it was SP1503)
- `array.Contains(value)` and `array.SequenceEqual(otherArray)`, with or without a comparer, are the span methods of
  `MemoryExtensions` in C# 14, for which a null array is an empty span: `((int[])null).Contains(1)` is `False` and
  `((int[])null).SequenceEqual(null)` is `True`, as in .NET 10. They threw `ArgumentNullException` (`source`, `first`)
- A NaN equals a NaN where .NET compares with `Equals`, though `NaN == NaN` stays false: `double.NaN.Equals(double.NaN)`,
  `list.Contains(double.NaN)`, `IndexOf`, `Remove`, `EqualityComparer<double>.Default`, records, structs, anonymous
  objects, `KeyValuePair` and `t.Equals(u)` of tuples were false. `t == u` of tuples compares the elements with `==`,
  as C# does (a NaN element makes it false)
- `x is double.NaN`, `case double.NaN:` and a `double.NaN` arm of a switch expression match a NaN (also of `float`,
  `object` and `double?` values, and written `0.0 / 0.0`): they never matched. A constant division of doubles by zero
  folds to NaN or infinity, as C#'s
- `NaN.CompareTo(x)` is -1, `NaN.CompareTo(NaN)` 0 and `x.CompareTo(null)` 1, as .NET orders numbers; `CompareTo` of an
  object of another type throws .NET's `ArgumentException`
- `Equals` and `GetHashCode` of a nullable value without a value (`double? a = null`, `DateTime?`, a struct of the
  program) are `other == null` and 0, and `ToString()` of a nullable struct `""`, as `Nullable<T>`'s: they threw
  `NullReferenceException`. `CompareTo` of a nullable value is a compile error, as in C# (it compiled)
- `-0.0f` is written `-0`, as a double's `-0.0` (it was `0`)
- Breaking for code that relied on the old behaviour: a null collection given to these constructors and methods throws
  instead of being taken as empty, and `CompareTo` of a nullable value does not compile (write `a.Value.CompareTo(b)`)
- `SharpPhp\Runtime\Op::notNull()`, `Op::tupleEquals()`, `Op::isNaN()`, `Enumerable::spanContains()` and
  `Enumerable::spanSequenceEqual()` (internal) for compiled code. A null check of an argument is left out where the
  argument is never null (a new object, a literal, what a runtime method returns non-null, such as `list.Select(...)`
  or `dictionary.Keys`)

## 0.19.0

Text and params arrays as .NET has them, each checked against .NET 10 (the fixtures `net_text` and `net_params`,
whose expected output is .NET's), and the browser playground. Strings with surrogate escapes, char comparisons,
params arrays passed as they are and null params arrays behaved otherwise before; files that mention a culture
compile in linear time.

- The browser playground (`playground/`): C# compiled by SharpPHP and run by PHP 8.4 in WebAssembly, in a worker,
  with examples whose output is .NET 10's (`tests/PlaygroundExamplesTest.php`), compile errors marked in the editor,
  the generated PHP, links that hold the program, and Stop for programs that do not end
- `SharpPhp\Runtime\Host::useConsole()` (internal): programs write as on the command line under a SAPI that is not
  the command line's (the playground's PHP), not as a web response
- A UTF-16 surrogate pair written as escapes in a string, `"\uD83D\uDE00"`, is the one character it encodes, as
  `"\U0001F600"` is: it was left out (`"x\uD83D\uDE00y"` was `"xy"`). A surrogate escape without its other half is
  SP1010 (in a char literal, `'\uD83D'`, the compiler stopped with an internal error); a pair in a char literal is
  two characters, as in C#
- Compiling a file that mentions a culture (`CultureInfo`, `NumberStyles`, ...) no longer takes exponential time:
  every call with arguments emitted its receiver twice, so a chain of 21 calls (`sb.Append(1).Append(2)...`) took
  over two minutes and nested calls (`Math.Max(1, Math.Max(2, ...))`) 14 deep three; the receiver is now looked at
  only when an argument is a culture or styles, and each argument's type is found once
- `char`, `string` and `StringBuilder` as .NET has them: `char.MaxValue`/`MinValue` (typed `char`),
  `ConvertFromUtf32`/`ConvertToUtf32`, `GetUnicodeCategory`, the `(string s, int index)` overloads, surrogate checks,
  culture casing; `new string(span)`, `Clone`, `string.Copy`, `CopyTo`, `string.Create`, `EnumerateRunes`,
  `IndexOfAny`/`LastIndexOfAny`, `string.Intern`, `Normalize`, `ReplaceLineEndings`, the ranged `Compare`/`IndexOf`/
  `LastIndexOf` overloads, with .NET's argument checks and messages; `StringBuilder`'s chunks (`GetChunks`),
  `Capacity`, `MaxCapacity`, `EnsureCapacity`, `CopyTo` and the other overloads; `System.Text.Rune`,
  `UnicodeCategory`, `NormalizationForm`, `OperationStatus` (`Normalize` and `GetNumericValue` of characters other
  than ASCII digits need `ext-intl`, as the README's requirements say)
- `Convert` as .NET has it: `ToBase64String`/`ToBase64CharArray` with `Base64FormattingOptions` (lines of 76),
  `FromBase64CharArray`, `TryToBase64Chars`, `TryFromBase64String`/`TryFromBase64Chars`, `ToHexString`,
  `ToHexStringLower` and their `Try` forms, `FromHexString` (also into a span, with an `OperationStatus`),
  `ToString(value, toBase)`, `ToSByte`/`ToUInt16`/`ToUInt32`/`ToUInt64`, `ChangeType`, `DBNull` and `IsDBNull`
- `c.CompareTo(d)` of two chars is the difference of their codes, as in .NET (`'a'.CompareTo('c')` is -2,
  `'A'.CompareTo('a')` is -32): it was -1, 0 or 1 by culture; `c.GetHashCode()` is .NET's (`'a'` is 6357089),
  `c.Equals(...)` is typed `bool`
- `text.GetHashCode()` is an `int`: it could be above `int.MaxValue`
- `string.Compare(strA, indexA, strB, indexB, length, comparisonType)` with a negative index throws .NET's
  `ArgumentOutOfRangeException` message
- `rune.CompareTo(other)` is the difference of the values, as .NET
- A params array passed as it is, `Sum(numbers)` of `Sum(params int[] xs)`, is the caller's array, as in C#: the
  method got a copy, so what it changed (`xs[0] = 9`) the caller did not see, and an object that kept it did not see
  the caller's changes. `Sum(null)` passes a null array: it was SP1503 ("cannot convert from 'null' to 'int'")
- An array that does not convert to the params array is one element: `Show(new[] { 1, 2 })` of
  `Show(params object[] xs)` is one `int[]`, as in C#; it was two elements
- `Func<int[], int> f = Sum` of a params method passes the array: calling it threw `InvalidCastException`
- A null params array to the runtime library does what .NET's method does: `text.Split((char[])null)`,
  `text.Trim(null)` and `span.Trim(null)` split or trim at white space, `Console.WriteLine("{0}", null)` writes the
  format with null arguments, `Activator.CreateInstance(type, null)` uses the parameterless constructor,
  `ImmutableArray.Create(null)` and `FrozenSet.Create(null)` are empty, `span.IndexOfAny(null)` finds nothing;
  `string.Join`, `Concat`, `Format`, `StringBuilder.AppendFormat`/`AppendJoin`, `Path.Combine`/`Join`,
  `Task.WhenAll` and the others throw `ArgumentNullException` with .NET's parameter name (it was a
  `NullReferenceException`). A lone `null` is that array as in C# (`string.Format("{0}", null)` throws), where
  `string.Compare(a, null)` and the other runtime methods that only stand for overloads keep it one argument
- `text.IndexOfAny((char[])null)` and `LastIndexOfAny` throw `ArgumentNullException` ("anyOf"), as .NET

## 0.18.0

Shared C# code: business logic written once in C#, built by .NET for a .NET app and compiled by SharpPHP for a PHP
app, with the same results (the example `examples/shared-pricing`, whose PHP output the tests compare with .NET's).

- `.cs` files are sources, as `.sphp` files are
- `"source"` in `composer.json` may list several directories, relative to the project: `["src", "../Pricing"]`. In
  the directory of a .NET project (one with a `.csproj` file), `bin/`, `obj/` and hidden directories are left out, as
  .NET leaves them out; directories that are symbolic links are not entered. `sharp build`, `sharp run`, `sharp check`
  and the language server read every directory, and a change in any of them rebuilds the project
- `Project` has `sourceDirs` (every directory, `sourceDir` first) and `sources()`; `Compiler::compileDirectory()` and
  `findSources()` take a list of directories too
- PHP code may pass an int, a float or a numeric string where a public or protected method, constructor or positional
  record of the program takes a `decimal`, as the README said: `new LineItem('BOOK-1', '12.50', 2)` failed with a
  `TypeError`. The parameter's PHP type is `Decimal|int|float|string` and the value is converted on entry (a float as
  C#'s `(decimal)` of a double, an invalid string is a `FormatException`); private methods keep `Decimal`
- Breaking for a PHP class that extends a compiled class and overrides such a method: PHP requires its parameter to
  take `Decimal|int|float|string` too (or no type)
- A constructor takes PHP arrays for its `List`/`Dictionary`/`HashSet` parameters when PHP code can call it (public or
  protected), and only then: before, that depended on the member compiled before it
- The project's fingerprint names the sources relative to the project, so the first build after the update compiles
  everything again

## 0.17.5

Two kinds of invalid C# that compiled are errors now, as in .NET 10 (38 cases checked against it in
`tests/Fixtures/csharp-rules.txt`).

- `new int[3][0]` is SP0178 ("Invalid rank specifier: expected ',' or ']'"), not the element 0 of a new array: after an
  array's sizes C# takes only ranks (`new int[3][]`, `new int[3][,]`); `(new int[3])[0]` and `new int[] { 1 }[0]` are fine
- `char c; c += 1` is SP0266 (and `c += "x"` SP0029): the value of a compound assignment must convert to `char`
  implicitly, which no `int` does; `c += 'b'`, `c += (char)1`, `c <<= 1` and `c++` are fine
- A compound assignment whose value does not convert (`i += 1.5`, `b += 1000`, `c += 1`) is reported at the start of the
  assignment, where .NET reports it, not at the value
- Breaking for code that relied on them: write `(new T[n])[i]` and `c += (char)n` (or `c = (char)(c + n)`)

## 0.17.4

Assignments through a temporary object, as C# allows them (checked against .NET 10: the fixture `net_temporary_writes`).

- `new Box().V = 5` and its kin compile to PHP that runs: `+=`, `++`, `??=`, an event's `+=`, a chain
  (`new Holder().Inner.V = 3`), `(a ?? b).V = 1`, `(x ? a : b).V = 1`, `(t = new Box()).V = 1`, `new[] { ... }[0].V = 1`,
  `new List<int> { 1 }[0] = 5`; PHP stopped with "Cannot use temporary expression in write context" (it writes only
  through a variable or a call, so the temporary goes through `Op::writable()`)
- `(x switch { ... }).Member`, read or written, is no longer a PHP syntax error
- A compound assignment or `++`/`--` of a member of a call or of a temporary evaluates the object once, as C# does:
  `Make().B += 10`, `Make().C++`, `Make().Changed += h` called `Make()` twice (`new Box().Changed += h` made two
  boxes); an int or long there now wraps on overflow too (`Get().Count += 1` could pass `int.MaxValue`)

## 0.17.3

Files and directories as .NET works with them (checked against .NET 10: the fixture `net_io_files`).

- `Directory.CreateDirectory(...)` and the other `Directory` members compile without `using System.IO;`: PHP's own
  `\Directory` class no longer hides `System.IO.Directory` (it gave SP0117). A global class of the program or of a
  package (Laravel's `File`) still comes before `System.IO` and `System.Threading`
- Byte order marks: `File.WriteAllText`, `WriteAllLines`, `AppendAllText`, `AppendAllLines` and `StreamWriter` write the
  preamble of `Encoding.UTF8`, `Unicode`, `BigEndianUnicode` and `UTF32` (appending: into a new or empty file only);
  `File.ReadAllText`, `ReadAllLines`, `ReadLines` and `StreamReader` take the encoding from a byte order mark (UTF-8,
  UTF-16, UTF-32) whatever encoding is given, and skip it. Invalid UTF-8 reads as U+FFFD (also
  `Encoding.UTF8.GetString`; `Encoding.ASCII.GetString` gives "?" above 127), not PHP's "?"
- `new StreamWriter(path, append, encoding)` (it did not compile), `new StreamReader(path, detectEncodingFromByteOrderMarks)`,
  `File.ReadLines(path, encoding)`
- Patterns of `Directory.GetFiles` and the like are matched as .NET matches them (its algorithm, ported): `*.*` matches
  names without an extension too, `*.` names without one, `?.txt` also `.txt`; case-insensitive on macOS and Windows,
  case-sensitive on Linux, as .NET
- The exceptions .NET throws: `UnauthorizedAccessException` (new) for a directory used as a file and for a file that
  may not be read or written (was `IOException`), `DirectoryNotFoundException` when a directory on the way is missing or
  is a file (also from `File.Delete`, which ignored it), .NET's messages for `File.Move` and `Directory.CreateDirectory`
  onto an existing file, `File.Copy` and `File.Move` onto a directory, `Directory.Move` to itself (a file can be moved
  with `Directory.Move` too); messages name the full path (`Could not find file '/app/data.txt'.` for `data.txt`);
  `FileNotFoundException.FileName`; `ArgumentException` for an empty path
- `FileInfo.IsReadOnly` can be set (it did not compile); read from the permission bits as .NET reads them (the owner's,
  the group's or everyone's, whichever applies; root too), true for a missing file
- `File.GetLastWriteTime` of a missing file is 1601-01-01 UTC, as `Directory.GetLastWriteTime`, not an exception;
  `File.ReadLines` of a missing file throws when it is called, not in the loop; `FileStream.Name` is the full path,
  without resolving symbolic links
- Breaking for code that relied on the old behaviour: `catch (IOException)` no longer catches access errors, which are
  `UnauthorizedAccessException` as in .NET

## 0.17.2

Inside only: the same generated PHP and behaviour as 0.17.1 (checked byte for byte on 2,791 programs: the tests and
the cases checked against .NET), in code that is easier to read and review.

- The parser is one class in parts by concern (declarations, members, local functions, statements, expressions,
  primary expressions, types, patterns, queries), as Roslyn's; the code generator's three largest files are 28 parts
  by concern (operators, assignments, casts, invocations, arguments, lambdas, object creation, element access,
  declarations, constructors, methods, metadata, ...); no function of the compiler is longer than 100 lines
- The code style is PER Coding Style 2.0, checked by PHP-CS-Fixer in CI (`composer cs`, `composer cs-fix`)
- More tests checked against .NET 10: memory, spans, delegates, reflection and access modifiers (908 tests)

## 0.17.1

**Access modifiers, checked against .NET 10** (36 cases of access and 26 of the rules below):

- `other.X` of a `protected` member through a variable of the base type, in a derived class, is an error (CS1540),
  as in C#; through the derived type it works
- An `override` that changes the access of what it overrides is an error (CS0507), for methods and properties
- Inconsistent accessibility is an error, as in C#: a public method that returns or takes a less accessible type
  (CS0050, CS0051, also inside `List<Hidden>`), such a field (CS0052) or property (CS0053), a public class with a less
  accessible base class (CS0060), an interface with a less accessible base interface (CS0061)
- Fixed: a derived class's own `private` member named as a `private` member of its base class was reported as
  inaccessible (SP0122)
- Fixed: reflection lists only public members, not `internal` ones (`GetProperties`, `GetFields`, `GetMethods`), and
  `JsonSerializer` leaves `internal` properties out unless they have `[JsonInclude]`, as .NET
- Fixed: `typeof(P).GetProperties().Select(...)` and LINQ on the other arrays that reflection returns compiled, but
  failed when run (the library's C# names with a dot, `Reflection.PropertyInfo[]`, were not read)

## 0.17.0

**The editor** (PhpStorm with LSP4IJ, and other LSP clients) shows code as Visual Studio does:

- Hover and completion write signatures in C#'s words: `string Person.Name { get; set; }`, `void List<int>.Add(int
  item)` (with the receiver's type arguments), `string string.PadLeft(int totalWidth, char paddingChar = ' ')` (default
  values), `(extension) ...`, `(+ 2 overloads)`, and .NET's own description of each member of its library (from .NET's
  documentation, CC BY 4.0, shortened)
- Colors by meaning (semantic highlighting): classes, interfaces, structs, enums, methods, properties, events,
  parameters and local variables, .NET's names apart from the project's

**More of .NET's library, each member checked against .NET 10:**

- `Console` has all of .NET's members on Linux and macOS: colors, the cursor, the window's size, `ReadKey` and
  `KeyAvailable`, `Read`, `Clear`, `Beep`, `Out`/`Error`/`In` and `SetOut`/`SetError`/`SetIn`, the standard streams,
  encodings, `TreatControlCAsInput` and `CancelKeyPress` (Ctrl+C, with PHP's `pcntl`, on the command line only); what
  .NET has only on Windows throws `PlatformNotSupportedException`
- Memory: `Memory<T>`, `ReadOnlyMemory<T>`, `ArrayPool<T>`, `SearchValues`, `Buffer` for every primitive array, the
  methods of `MemoryExtensions` on spans (searching, `*InRange`, counting, trimming, comparing, `Overlaps`,
  `Split`/`SplitAny` into a `Span<Range>`, `EnumerateLines`, `ReplaceAny`, `Sort` of keys and items) and on the class
  itself, `(ReadOnlySpan<int>)span` casts
- Arrays of several dimensions: `Array` methods check the rank as .NET (`RankException`), `x[^1]` of any expression,
  `StructuralComparisons`
- The integer types: `PopCount`, `LeadingZeroCount`, `TrailingZeroCount`, `Log2`, `IsPow2`, `RotateLeft`,
  `RotateRight` on the type's own bits, `CopySign`, `MaxMagnitude`, `MinMagnitude`, `BigMul`, `TryFormat`,
  `GetTypeCode` (and `TypeCode`), `Parse`/`TryParse` with styles and providers; their results are of the type itself
  (`long.Max(a, b)` is a `long`, so it wraps as one); `Abs(int.MinValue)` throws `OverflowException`; the `X` format of
  an `sbyte`, `short` or `long` is of its own bits (`((sbyte)-1).ToString("X")` is `FF`)
- `BitConverter` in full (a `long` gives 8 bytes; it gave 4), but for `Half`, `Int128`, `UInt128`
- Reflection: `MethodInfo.ReturnType` and `GetParameters()` with their C# types, `out`/`ref` and default values,
  `GetConstructors`/`GetConstructor(...).Invoke`, `GetMembers`, `MemberType`, property accessors as methods
  (`get_Name`), `typeof(List<int>)` and `typeof(Dictionary<,>)` with `GetGenericArguments`,
  `GetGenericTypeDefinition`, `MakeGenericType`, `Type.GetType("System.Int32")`, the enum members of `Type`,
  `Type.GetTypeCode`, `IsNested`, `DeclaringType`; `GetInterfaces()` of a `List<T>` lists .NET's collection interfaces
- Delegates: `Method`, `Target`, `HasSingleTarget`, `DynamicInvoke`, `Clone`, `Delegate.RemoveAll`
- `Task`: `new Task(action)` with `Start` and `RunSynchronously`, `Status`, `Id`, `ContinueWith` with options,
  `WaitAll`/`WaitAny` with timeouts, `WaitAsync`, `Task.Factory`, `WhenEach`, `FromCanceled`; `ValueTask.AsTask`;
  `TaskCompletionSource.SetFromTask`; `CancellationTokenSource(TimeSpan)`, `CancelAsync`, `TryReset`
- `ArgumentOutOfRangeException.ThrowIfNegative`, `ThrowIfZero`, `ThrowIfGreaterThan`, ... and
  `ArgumentException.ThrowIfNullOrEmpty`/`ThrowIfNullOrWhiteSpace`, with .NET's messages; `Enum.Format`, `ToObject`,
  `GetUnderlyingType`, `GetValuesAsUnderlyingType`

**May change what code does** (to behave as C#):

- `typeof(List<int>).FullName` and `ToString()` are `System.Collections.Generic.List`1[System.Int32]` (they had no
  type arguments), and `typeof(Box<int>) == typeof(Box<string>)` is false. An object's `GetType()` does not know its
  type arguments (PHP erases them), so `list.GetType() == typeof(List<int>)` stays true
- Results of integer methods have the integer's type, so `int.Parse("2147483647") + 1` wraps
- `BitConverter.GetBytes(someLong)` gives 8 bytes

## 0.16.1

Documentation only: the README's features list names the editor's quick fixes, structure, find usages and rename,
the exact `decimal`, wrapping integers and cultures, and says that VS Code's extension does not have the new editor
features of 0.16.0 yet (they are PhpStorm's and other LSP clients'); *Upgrading* shows 0.16 and says that a 0.x minor version may
change what code does; the package's description on Packagist says what it is. No code changes.

## 0.16.0

**The editor** (PhpStorm with LSP4IJ, and any other LSP client; not yet VS Code's extension) does more of what C#
editors do:

- **Quick fixes with Alt+Enter** (⌥⏎) on a class that leaves members out: *Implement interface 'IShape'*,
  *Implement abstract class 'Base'*, *Implement all missing members*. They write methods that throw
  `NotImplementedException`, auto-properties, events and indexers, with the interface's type arguments put in
  (`IRepository<Person>` gives `Person Find(int id)`), the members of .NET's collection interfaces (`IList<int>`,
  `IEnumerable<string>`), `CompareTo` of `IComparable<T>`, `Equals` of `IEquatable<T>`, and the `using` directives
  the code needs. On a type of a namespace not imported (`StringBuilder`, `JsonSerializer`): *using System.Text;*
- **Structure** (⌘F12, the Structure tool window): the file's namespaces, types and members
- **Find usages** (⌥F7) and the highlighting of the name under the cursor, in every file
- **Rename** (⇧F6) everywhere, a member together with the members that implement or override it, a type with its
  constructors; .NET's names cannot be renamed
- **Completion** in more places: after `override` (the base classes' virtual and abstract members, written out
  whole), in object initializers (`new Person { ` gives the members to set, without those set already), the names of
  parameters in a call (`greeting:`), and in the holes of interpolated strings (`$"{user.`)
- Find usages and rename see constants and enum members named through their type (`Person.Max`, `Color.Red`), methods
  used as values (`list.ForEach(Print)`) and members set in object initializers

**Conversions, checked against .NET 10 again:**

- `checked((int)d)` of a double out of range throws `OverflowException` (it gave `int.MaxValue`)
- `(int)decimal.MaxValue` and other constant decimals that do not fit are compile errors (CS0031); `decimal.MaxValue`,
  `MinValue`, `Zero`, `One` and `MinusOne` are constants, as in C# (`const decimal Limit = decimal.MaxValue;`)
- A string, a number or a bool is `IComparable`, `IEquatable<T>` (of its own type) and, a number, `IFormattable` and
  the interfaces of generic math, as in .NET: `object o = "x"; o is IComparable` is true. A string is an
  `IEnumerable<char>` in `is` too

## 0.15.0

The three things that still made SharpPHP compute differently from C#: integer overflow, `decimal` and cultures.
Each was checked against .NET 10 (the decimal arithmetic on 56,000 random operations, to the last digit).

**Breaking: `int` and `long` arithmetic wraps, as in C#.** `int.MaxValue + 1` was `2147483648` and is
`int.MinValue` now; a `long` that overflows wraps at 64 bits (it became a double); `1 << 33` is `2` (the shift count
is masked, as in C#). `checked` still throws `OverflowException`. A constant expression that overflows is a compile
error (SP0220), as CS0220 in C#: `const int x = int.MaxValue + 1;`. The cost: arithmetic that builds up `int` or
`long` values in a tight loop is about 1.4 to 2.5 times slower than in 0.14 (counted `for` loops and array indexes
are not wrapped and cost nothing).

**Breaking: `decimal` is exact.** It was a PHP float. It is now `System.Decimal` of the runtime library, as .NET's:
a 96-bit integer and a scale of 0 to 28 decimal places, with .NET's rules for the scale of every result.

- `0.1m + 0.2m == 0.3m` is true; `1.50m` prints `1.50`, `10m / 3` is `3.3333333333333333333333333333`,
  `decimal.MaxValue` is `79228162514264337593543950335` and `OverflowException` beyond it
- Formats (`N2`, `C`, `0.00`, ...), `Math.Round` and `decimal.Round` (with every `MidpointRounding`), `Floor`,
  `Ceiling`, `Truncate`, `Abs`, `Max`, `Min`, `Clamp`, `Sum` and `Average` of decimals, `Parse`, `TryParse`,
  `Convert.ToDecimal`, casts from and to every number, `const decimal`, default parameter values, patterns
  (`case 1.5m:`, `> 2`), `INumber<decimal>`
- JSON writes every digit (`19.90`) and reads every digit of the text
- PHP code gets a `SharpPhp\Runtime\System\Decimal` object instead of a float (`(string) $d` is `"12.50"`,
  `Decimal::toDouble($d)` a float), and may pass an int, a float or a numeric string where the program takes a
  decimal
- It is slower than a float: adding 200,000 decimals takes about 90 ms on PHP 8.4. `ext-bcmath` is used for large
  numbers when it is there; it is not required

**Cultures other than the invariant culture and en-US**, with PHP's `intl` extension (suggested, not required):
`new CultureInfo("de-DE")`, `ru-RU`, `ja-JP` and every other culture that ICU knows, as .NET on macOS and Linux reads
them from ICU: number, currency, percent and date formats, month and day names (also the genitive month of
`d MMMM` in Russian), `Parse` and `TryParse` of numbers and dates in the culture, `NativeName`, `CompareInfo`,
`StringComparer.Create(culture, ignoreCase)`. Without `intl` such a culture is a `CultureNotFoundException`, as before.
A name that ICU does not know (`"xx-unknown"`) is a culture with the invariant culture's data, as in .NET.

**Different results, now as .NET's:**

- With `intl`, strings sort in ICU's order, as .NET's default comparison does: `"_"` before `"1"`, `"ä"` next to
  `"a"` (`Sort()`, `OrderBy`, `string.Compare`, `CompareTo`, `SortedSet<string>`). Without `intl` they sort as
  before
- `x.ToString(CultureInfo.InvariantCulture)` and the other calls with a culture argument use that culture also when
  `CurrentCulture` is set to another one (the invariant culture was skipped as the same as en-US)
- `TimeSpan`'s `g` format writes the culture's decimal separator

## 0.14.0

Most of C# that SharpPHP left out now compiles, and the runtime library has most of .NET's base library. 616 programs
and 93 compile errors checked against .NET 10 are new in `tests/Fixtures`.

**Breaking: arrays are objects, as in C#.** `int[]` was a PHP array, copied on assignment and when passed. It is a
reference now: a method that changes an element changes the caller's array, `var b = a;` is the same array, and
`object[] o = new string[1]; o[0] = 5;` is an `ArrayTypeMismatchException`. Arrays of several dimensions (`int[,]`)
are new. PHP code still gets and gives PHP arrays (arguments, results, Laravel's `$fillable`); the generated PHP
reads elements as `$a->items[$i]`.

**Breaking: code that C# rejects** and that compiled before:

- Operators of a type parameter without a constraint that gives them (`T Add<T>(T a, T b) => a + b;`, SP0019); use
  `where T : INumber<T>`
- An attribute that is neither .NET's nor a class of the program or of PHP (SP0246): `[HttpGet]` did nothing
- `a[i + 1..]` (SP0019): a range binds tighter than `+`, as in C#; write `a[(i + 1)..]`
- A nullable value used as its value without `.Value` or a cast; `(int)null` (SP0037)
- `HttpClient.BaseAddress = "https://..."`: it is a `Uri`, as in .NET (`new Uri("https://...")`)
- `required` members left out of an object initializer (SP9035)

**Different results, now as .NET's:**

- `JsonSerializer.Serialize` leaves out public fields (`[JsonInclude]` puts one in), as System.Text.Json does
- `Math.Round(2.345, 2)` is 2.35: a double is multiplied by 10^digits and rounded, as in .NET (a decimal rounds its
  decimal digits)
- A type of the program in the global namespace wins over one of an imported namespace of the same name
- `EventHandler<T>` is `(object sender, T e) => void` (it was taken for a `Func<T>`)
- `System.IO` and `System.Threading` are imported implicitly, as in .NET; a type of the program or of a namespace it
  imports wins over theirs (Laravel's `File`)

**The language:**

- Method and constructor overloading; operators, conversion operators and indexers of your own types
- Nested and partial types; record structs; primary constructors; `field`; `required`; `init`
- Tuples, deconstruction, positional and list patterns
- `IEnumerable<T>` and `IEnumerator<T>` of your own classes, explicit interface members, default and static abstract
  interface members; generic math (`INumber<T>` and the other interfaces of `System.Numerics`)
- `new T()`, `typeof(T)`, `is T` and `T.Member` of type parameters; generic local functions
- Local functions that use the variables around them; two local functions of one name in different methods
- LINQ query syntax; async streams (`IAsyncEnumerable<T>`, `await foreach`, `await using`, `ValueTask`); LINQ of
  async sequences
- `Index` and `Range` values (`^1`, `1..^1`) on arrays, strings, lists, spans and classes with `Length` and `Slice`
- `[Flags]` enums, also the runtime library's (`RegexOptions.IgnoreCase | RegexOptions.Multiline`); `enum.ToString("D")`
- Attributes, which become PHP attributes (Laravel's `[ObservedBy]`, `[Config]`), reflection of them; `[Obsolete]`
- Raw strings, `>>>`, `checked`/`unchecked`, `goto`, `ref` locals and returns, `sizeof`, discards (`_ = Work();`),
  anonymous methods, `with` of anonymous types, `stackalloc`, event accessors, `using static`, `global using`,
  type aliases, `params` collections, defaults of lambda parameters, named arguments of `params` parameters
- XML documentation comments: hover, parameter info with each overload and the parameter's text, `///` completion,
  PHPDoc in the generated PHP

**The runtime library:** every collection of .NET (sorted, linked, priority, ordered, concurrent, observable,
immutable, frozen and non-generic ones, comparers) and all of LINQ; `Span`, `ReadOnlySpan`, `ArraySegment`;
`DateOnly`, `TimeOnly`, `DateTimeOffset`; `Uri`, `UriBuilder`, `BigInteger`, `Version`, `Lazy`, `Tuple`, `HashCode`,
`BitConverter`, `Buffer`, `BitOperations`; `CultureInfo`, `NumberFormatInfo`, `NumberStyles` (the invariant culture and
en-US); `JsonSerializer.Deserialize` and the JSON attributes; reflection (`GetProperties`, `GetMethod().Invoke`,
`Activator`); hashes, HMAC, `RandomNumberGenerator`, PBKDF2; `Stream`, `MemoryStream`, `FileStream`; `SemaphoreSlim`,
`TaskCompletionSource`, channels, `PeriodicTimer`; `ExpandoObject`, `FormattableString`; more members of `Math`,
`Random`, `Environment`, `char`, `Convert` (base64, hexadecimal, bases), the number types and `Exception`.

## 0.13.0

**Breaking: the generated PHP follows PSR-1, PSR-4 and PSR-12.** Methods are camelCase (`GetTotal()` compiles to
`getTotal()`), constants are upper case (`MaxItems` is `MAX_ITEMS`), static properties with accessors are `getTitle()` and
`setTitle()` (they were `get_Title()`), and every class has a file of its own: `classes/App/Shop/Order.php`. The runtime
library's methods are camelCase too (`Console::writeLine()`, `$list->where()`).

- C# code does not change, and stack traces keep the C# names
- PHP code goes on calling methods by either name (PHP's method names are case-insensitive); PHP code that reads a
  constant (`Config::MaxItems`) or an accessor (`Config::get_Title()`) must use the new name
- Properties, parameters and enum cases keep their names

**Breaking: structs are values.** They were classes with reference semantics. A struct is copied when it is assigned,
passed, returned, stored in a collection or boxed, as in C#:

- `var b = a; b.X = 5;` leaves `a` alone; the elements of `new Point[3]` are separate; `list[0].X = 5` and
  `order.Position.X = 5` (a property) are CS1612 (SP1612), a foreach variable's members CS1654
- `new P()` of a struct with constructors, `this = value`, and fields of struct types that start at their default
  (`DateTime` at 0001-01-01), not at null
- A struct that cannot change (`readonly` fields, get-only properties) is not copied: it costs nothing

**Breaking: code that C# rejects** and that compiled before:

- Circular bases (SP0146, SP0529; the compiler did not finish), `class A : IEquatable<A>` without `Equals` (SP0535),
  `R` for `R<T>` (SP0305), type arguments of a type without type parameters (SP0308), constraints in nested type
  arguments (`List<Box<int>>`, SP0452)
- Casts between `bool` and numbers and from `string` to numbers (SP0030), `int n = array.LongLength` (SP0266), a static
  event assigned from outside (SP0070), leaving a `finally` block (SP0157), explicit and implicit lambda parameters mixed
  (SP0748), a name declared in two sections of a switch (SP0128)
- Number and character literals: `0x`, integers out of range (SP1013, SP1021), `\U` with other than 8 digits (SP1009)
- `foreach (int x in values)` converts every element to the declared type, as C#'s cast does: text in a PHP array is an
  `InvalidCastException` where it went on as text

C# that compiles now: `#if`/`#elif`/`#else`/`#define`/`#error` (every branch was compiled; `SHARPPHP` is defined),
`await` inside `$"{...}"`, `x is int ? a : b`, enum members computed from others (`All = Read | Write`) and second names
of a value, properties initialized with `typeof`, an enum's default or text with constants, `string s = $"{n}";`,
`(a?.B).C`, locals of a switch section used in the next one, `TimeSpan * 2`, `/ 2` and `span / span`, `==` of
`CancellationToken`, `Aggregate` with a result selector, `text.Split(',', ';')` (failed at run time), `text.Trim('a', 'b')`,
`array.Clone()` and `GetLength(0)`, `JsonException`, `ObjectDisposedException.ThrowIf`.

Different results, now as .NET's:

- `default(T)`, a field or a property of type `T` in a generic class used as a value type is 0, false or the struct's
  default, not null; `public string Name = "x";` may be assigned null
- `match` arms that assign variables around a switch expression; `case 'a':` for an int; `c ? 1.5f : n` is a float
- `text[i]` out of range is an `IndexOutOfRangeException`; `Trim` and `IsNullOrWhiteSpace` use .NET's white space;
  `PadLeft(-1)`, `Insert` and `Remove` out of range throw
- `Math.Abs(int.MinValue)`, `Math.Cbrt`, `Math.Log` with a base; `DateTime.AddSeconds` and `TimeSpan.FromSeconds` cut to
  ticks; `object.Equals(1, 1.0)` and `ReferenceEquals(1, 1)` are false; `Convert` of chars and objects
- `Exception.ToString()` has the inner exceptions; readers, writers, `HttpClient` and `CancellationTokenSource` throw
  `ObjectDisposedException` after `Dispose()`; `Regex` numbers unnamed groups first, and a failed match has group 0;
  equal anonymous objects have equal hash codes; `Path.ChangeExtension`, `Directory.GetParent` and `GetLastWriteTime`

126 programs and 36 compile errors checked against .NET 10 are in `tests/Fixtures`.

## 0.12.1

Doc comments; nothing else changes (the generated PHP, and the compiler's view of the runtime library, which reads
the doc comments of its classes, are the same as in 0.12.0):

- The 211 public methods of the runtime library that had none (`string`, `Math`, `DateTime`, `TimeSpan`, `List<T>`,
  `Dictionary`, the IO classes, `Regex`, `StringBuilder`, ...) say which .NET member they are and how they behave,
  also where that differs from .NET (`Math.Cbrt(64)` is 3.9999999999999996, `string.Trim()` trims PHP's set of white
  space, `StartsWith` compares ordinally); editors show them on hover
- The 88 long methods of the lexer, parser, declarator and code generator say what they do and which errors they report
- Three comments that stood above the wrong method are back in place

## 0.12.0

**Breaking: an interface member is implemented as C# requires.** Only the name and the number of parameters were
compared, so code that .NET 10 rejects compiled, and PHP failed when it loaded the class ("Declaration of
Bad::GetAll() must be compatible", "Access level to Bad::Add() must be public") or did not notice at all:

- The parameter types, with the interface's type arguments put in, and `ref`/`out`/`in`: `Delete(long item)` does
  not implement `Delete(T item)` of a `BaseRepository<int>` (SP0535); nor does a non-generic method implement a
  generic one, or a field a property. A generic class (`R<U> : BaseRepository<U>`), a generic method (`U Get<U>(U x)`
  for `T Get<T>(T x)`), an inherited implementation (`B<int>.Add(int)`) and interfaces that inherit interfaces are
  compared as C# does
- The implementing member is public: SP0737 for a private, protected, `internal` or `protected internal` one (also
  for PHP's and the runtime library's interfaces, `IDisposable.Dispose()`)
- The same return type (property type): SP0738 for `IEnumerable<int> GetAll()` where the interface has
  `List<T> GetAll()`, `float` for `double`, `int` for `int?`, `string` for `object`, `Task<long>` for `Task<int>`;
  `string` for `string?` is the same type (nullable reference types are annotations)
- A property's `set` accessor is implemented by a public `set` (SP0535, SP0277), an `init` one by an `init` (SP8854)
- The messages name the members as C# does: `'BaseRepository<int>.Delete(int)'` (it was `BaseRepository.Delete(T)`)

64 programs with .NET 10's verdict in `tests/Fixtures/csharp-rules.txt`.

## 0.11.0

**Breaking: extension methods take their receiver as C# does.** Code that .NET 10 rejects, and that compiled
before, is now a compile error:

- Explicit type arguments apply to the receiver: `"x".Print<bool>()` for `Print<T>(this T arg)` is SP1929
  ("requires a receiver of type 'bool'"; it printed the string), as is `list.Count2<string>()` of a
  `List<int>`; a wrong number of type arguments (`"x".Print<int, int>()`) is SP1061
- The receiver converts to the `this` parameter only by an identity, reference or boxing conversion:
  `5.M()` does not call `M(this long x)`, `M(this double x)` or `M(this int? x)`, a `char` or an enum not
  `M(this int x)`, an `int?` not `M(this int x)` (SP1929); `M(this object x)` and an interface the value
  implements still take it. Under `?.` the receiver is not null, as in C#: `s?.Length.Twice()` and `x?.Twice()`
  of an `int? x` call `Twice(this int x)`
- When an extension method of that name is in scope but takes another receiver, the error is SP1929 naming
  it, as C#'s CS1929 (it was SP1061, or no error)
- A method that a number, a `bool` or a `char` does not have (`5.Foo()`) is SP1061; it compiled and threw
  `InvalidOperationException` at run time

**`?.` skips the rest of the chain, as in C#.** `a?.B.C()` is null when `a` is null, and the receiver is
evaluated once (fixture `net_null_conditional`, with .NET 10's output):

- Only chains of PHP objects worked (`n?.Self().Name`). Where the rest of the chain is a helper, an extension
  method or an indexer, null was passed on to it: `s?.Length.Twice()` threw (`Twice(null)`),
  `s?.Trim().ToUpper()` and `n?.Arr.Length` too, and `n?.Name.Length` was 0, not null
- Its type is lifted: `n?.Name.Length ?? -1` compiles (it was SP0019, the chain being typed `int`)
- C# 14's null-conditional assignment works through a chain and with an indexer: `n?.Next.Name = "x"`,
  `n?.Items[0] += 5`, `arr?[0] = 1` (PHP's "Can't use nullsafe operator in write context"); the value is
  evaluated only when the receiver is not null
- `n?.Count++` and `--n?.Items[0]` are SP1059, as C#'s CS1059 (the PHP was invalid: "Can't use nullsafe
  operator in write context")

## 0.10.0

Checked against .NET 10 itself: the same programs run in .NET and in SharpPHP, and their output is compared.
Fixtures `net_numbers`, `net_semantics` and `net_collections` have .NET 10's output as their expected output.

**Numbers**

- `double`, `float` and `decimal` are distinct types, with C#'s conversions (`double` to `float` or `decimal`
  needs a cast; `float f = 1.5;` is CS0664; `decimal + double` is CS0019); `float` is computed in single
  precision (`16777217f` is `16777216`)
- A double prints as .NET Core does, with the shortest digits that read back as it: `0.1 + 0.2` is
  `0.30000000000000004`, `1e16` is `10000000000000000` (it printed `0.3` and `1E+16`); a float with its single
  precision digits (`1f / 3` is `0.33333334`); a decimal as before (`0.1m + 0.2m` is `0.3`), but without an
  exponent (`0.0000000001m` printed `1E-10`)
- Numbers keep their C# type where they are written as text by `string.Format`, `Console.WriteLine("{0}", x)`,
  `string.Join`, `string.Concat`, `StringBuilder.Append`, `AppendFormat`, `AppendJoin`, `Insert`,
  `TextWriter.Write` and `Convert.ToString`, and in anonymous types' `ToString()`: `{0:F1}` of `2.25m` is `2.3`
  (it rounded as a double, `2.2`)
- `double.Epsilon` was the smallest normal double; `float.MaxValue`, `MinValue`, `Epsilon` were double's;
  `int.MaxValue` and friends are typed as their type
- Format strings as .NET's: standard formats round a double half to even (`2.5:F0` is `2`), a decimal half
  away from zero (`2.5m:F0` is `3`); custom formats in full (`#.##`, `0.0%`, `‰`, `"0.0;(0.0);zero"`,
  `'literal'`, `\#`, `E+0`, scaling commas `#,##0,,`, `(###) ###-####`); `P` is `25.6%` (was `25.6 %`);
  `NaN` and `∞` in every format; a float's custom formats start from 7 digits; the `B` (binary) format;
  `string.Format("{0,5}")` pads by characters (it counted bytes). Checked against .NET 10 with about
  4,000 values and formats
- `double.Parse` reads `"1,234.5"`, `"NaN"`, `"∞"`; `(int)3e10` saturates to `int.MaxValue` (as .NET 9+), a
  constant out of range is CS0221 (`(long)1e19`); `(int)3.9` is the constant 3
- `Math.Max`/`Min` with NaN are NaN, `Math.Min(-0.0, 0.0)` is -0; `Math.Sign(NaN)` throws; `Math.Clamp` checks
  min <= max; `1 / -0.0` is -Infinity in every expression
- `new Random(seed)` gives .NET's sequence (the same numbers as C#)

**Language**

- Nullable values have C#'s lifted operators: `null + 5` is null (it was 5), `null < 5` is false (it was
  true), `-null` is null, also in `+=` and `++`; `bool?` `&` and `|` are three-valued
- A method that hides a base method (`new`, or no `override`) is called by the static type (it was always the
  derived one); `override` of a non-virtual method is CS0506; a missing `override` of an abstract method CS0534
- A static constructor runs at the class's first use (it ran when the file was loaded, before `Main`)
- Exception filters: a `catch` whose `when` is false lets the next clauses try (the exception escaped)
- `obj?.Value = 5` (C# 14) assigns when `obj` is not null (it was a PHP fatal error)
- `[CallerMemberName]`, `[CallerLineNumber]`, `[CallerFilePath]`, `[CallerArgumentExpression]`
- Reference types accept null at run time, as in C# (a `record` or method with a `string` parameter threw
  when given null)
- `(string)x` is a reference conversion: null stays null (it became ""), a non-string is
  `InvalidCastException`, `(string)5` is CS0030
- `default(Point)` of a struct is a struct with default fields (it was null); `default(Guid)` and
  `default(TimeSpan)` are `Guid.Empty` and `TimeSpan.Zero` (`default(Guid)` threw)
- `GetType()` of a `long`, `char`, `double`, ... variable and of arrays is the C# type (`Int64`, `Double[]`)
- `new[] { 1, 2L }` is a `long[]`, C#'s best common type (it was a compile error, SP0266)
- `Console.WriteLine(chars)` writes a `char[]`'s characters; arrays print as `System.Int32[]`

**Collections, LINQ, tasks, JSON**

- `Dictionary` and `HashSet` enumerate in .NET's order after removals (a new entry takes the slot freed
  last); adding during `foreach` throws `InvalidOperationException` (also `Queue`, `Stack`), removing from a
  `Dictionary` does not, as in .NET
- `TryGetValue(key, out var v)`, `TryDequeue`, `list.Find(...)`, `GetValueOrDefault(key)` of value types
  give 0 / false, not null
- `Min`, `Max`, `Average` skip nulls (`int?[] { 1, null, 3 }.Average()` was 1.33, is 2); throw for no elements
  only for value types (`new string[0].Max()` is null); `Sum` of ints is checked (`OverflowException`)
- `AggregateException`: `Task.Wait()` and `.Result` throw it around the task's exceptions, `Task.WhenAll`
  gathers all of them, `Task.Exception` is one; `await` throws the exception itself
- JSON is written as System.Text.Json writes it: `\u0022`, `\u003C`, non-ASCII escaped, numbers as .NET
  (`0.30000000000000004`, `1E+21`); a null property was `""`
- Type names have .NET's arity (`List\`1`); `Queue<T>`/`Stack<T>` `ToString()`; `Enum.GetNames<T>()` works
- `StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries` (a [Flags] enum of the library)

**Strings**

- `ToUpper`/`ToLower` map one character to one character, as .NET (`"ß".ToUpper()` was `"SS"`)
- `Split(',', 2)` takes a count, as in C# (an int was read as options); `Split()` splits at any white space
- `string.Compare(a, b, StringComparison.Ordinal)` returns .NET's values (`31` for "a" and "B")
- `x % 0` and `x / 0` of integers: "Attempted to divide by zero."

**C#'s compile errors**

The compiler rejects what the C# compiler rejects, checked against .NET 10 with 215 programs
(`tests/Fixtures/csharp-rules.txt`, valid ones included):

- operators the operand types do not have (CS0019, CS0023: `true + 1`, `"a" < "b"`, `E1.A == E2.A`,
  `date == "x"`, `!5`, `5 ?? 0`), `?:` without a type (CS0173), `i += 1.5` (CS0266), `1 / 0` (CS0020)
- a local used before its declaration (CS0841, CS0844); a local hiding an outer one or a parameter (CS0136)
- `const`: values that are not constant (CS0133), `const int c;` (CS0145), `const var` (CS0822), assigning a
  constant (CS0131), a `foreach` or `using` variable (CS1656, CS1657, CS1510); `(int)double.NaN` (CS0221)
- duplicate `case` labels (CS0152), `yield` outside an iterator type (CS1624), `foreach` over an `int` or a
  class without `GetEnumerator` (CS1579), `throw "error"` (CS0029), unreachable `catch` (CS0160)
- `ref`/`out` missing or extra at a call (CS1620, CS1615); `Array.Sort(arr)` and `Array.Reverse(arr)` take
  the array by value, as in C# (signature help showed `ref`)
- deriving from `sealed`, struct and static classes (CS0509, CS0709), `new` and variables of a static
  class (CS0712, CS0723), invoking an event outside its class (CS0070), `where` constraints (CS0452,
  CS0453, CS0310, CS0311, CS0315)

**Also fixed**

- Arithmetic of enums: `e - E.A`, `e + 1`, `1 + e`, `e++` (PHP failed at run time)
- `throw null` throws a `NullReferenceException`
- `HttpClient`, `HttpResponseMessage`, `HttpContent` and `Task` are `IDisposable`: `using var response =
  await client.GetAsync(url);` compiles
- `Array.Resize(ref numbers, n)` fills an `int[]` with 0 (it was null)

**Breaking, for code that was not valid C#**

- Everything listed under "C#'s compile errors" above, for example a `foreach` variable named as a local of
  the enclosing block: `Student student = ...; foreach (Student student in students)` (CS0136)

- `float f = 1.5;`, `decimal m = 1.5;` (CS0664), `decimal + double` (CS0019), `(string)5` (CS0030),
  `override` without `virtual` (CS0506)
- `Split(',', (int)A | (int)B)` is now a count, as in C#: write
  `StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries`

## 0.9.0

**Integral types are checked as in C#** (they were all one type, so `byte b = 10000;` compiled and printed 10000):

- `byte`, `sbyte`, `short`, `ushort`, `int`, `uint`, `long`, `ulong` are distinct types: a constant must fit
  (`byte x = 10000;` is CS0031), narrowing needs a cast (`byte z = x + y;` is CS0266: `byte + byte` is an `int`),
  `(short)70000` is CS0221; arithmetic promotes as in C# (`int + long` is a `long`, `uint + int` a `long`, `-uint`
  a `long`); literals have C#'s types (`10L`, `10u`, `10UL`, `3000000000` is a `uint`); `char` converts to `ushort`
  and wider
- Casts cut the value as C# does without overflow checks (`(byte)x` of 300 is 44, `(int)` of a long keeps 32 bits),
  and `+=`, `++`, `--` on `byte`, `sbyte`, `short`, `ushort` and `uint` wrap (`byte` 255 + 1 is 0), also on list
  elements and properties
- `Convert.ToByte`, `ToSByte`, `ToInt16`, `ToUInt16`, `ToUInt32`, `ToInt64`, `ToUInt64`, `ToChar`, with
  `OverflowException` out of range (also `ToInt32`, which returned any number)
- Integers of PHP code and of the runtime library have no size the compiler knows, so they convert to every
  integral type (`byte b = byte.Parse(s)` compiles, as in C#)

**Delegates, events and threads:**

- Delegate types: `delegate int Transform(int x);` (generic, or declared in a class), `new Transform(Square)`,
  `Invoke`; multicast delegates: `a += b`, `a -= b`, `a + b`, `GetInvocationList()` (`a += b` threw at run time)
- Events: `public event Action? Changed;`, raised with `Changed?.Invoke()`; outside the class only `+=` and `-=`
  (CS0070); an event must have a delegate type (CS0066)
- `lock (gate) { ... }` (was a compile error), with C#'s rules (CS0185, CS1996)
- `CancellationTokenSource`, `CancellationToken`, `OperationCanceledException`, `TaskCanceledException`,
  `Task.Delay(ms, token)`, `Task.Run(func, token)`, `Task.IsCanceled`, `Timeout.Infinite` (`Task.Delay(-1)` ended at
  once)
- `Thread` (on fibers: threads take turns while the program waits), `Thread.Sleep`, `Interlocked`, `Parallel.For`,
  `ForEach`, `Invoke`, `ForEachAsync`

**System.IO, filled in:**

- `StreamReader`, `StreamWriter`, `StringReader`, `StringWriter` (`using var writer = new StreamWriter(path)`),
  `FileInfo`, `DirectoryInfo`, `SearchOption.AllDirectories`
- `File.ReadLines`, `ReadAllBytes`, `WriteAllBytes`, `OpenText`, `CreateText`, `AppendText`, `GetLastWriteTime`, and
  `ReadAllTextAsync`, `WriteAllTextAsync`, ... ; an `Encoding` for the text methods
- `Directory.GetFileSystemEntries`, `EnumerateFiles`, `EnumerateDirectories`, `Move`, `GetParent`,
  `SetCurrentDirectory`; `CreateDirectory` returns a `DirectoryInfo`
- `Path.Join`, `GetRelativePath`, `GetPathRoot`, `EndsInDirectorySeparator`, `TrimEndingDirectorySeparator`,
  `GetTempFileName`, `GetInvalidFileNameChars`
- `System.Text.Encoding` (`UTF8`, `ASCII`, `Unicode`, `UTF32`, `Latin1`: `GetBytes`, `GetString`)

**LINQ and iterators behave as in C#:**

- An iterator method (`yield return`) can be enumerated more than once (the second `foreach` threw "Cannot
  traverse an already closed generator"); its body runs on each enumeration, and nothing runs before the first
- LINQ is deferred: `Where`, `Select`, `SelectMany`, `Take`, `Skip`, `TakeWhile`, `SkipWhile`, `Distinct`,
  `DistinctBy`, `Concat`, `Zip`, `Chunk`, `Reverse`, `GroupBy`, `OrderBy`/`ThenBy`, `Enumerable.Range` and `Repeat`
  return an `IEnumerable<T>` that runs when it is enumerated. Endless sequences work (`Naturals().Take(5)` ran out
  of memory), `First`/`Any`/`Take` stop early, and chains build no lists in between (faster and smaller)
- **Breaking, for code that was not valid C#:** a query is an `IEnumerable<T>`, not a `List<T>`: `query.Count`
  (use `Count()`), `query[0]` (use `First()` or `ElementAt(0)`), `List<int> l = query;` (use `ToList()`) and
  `query.Add(...)` are compile errors now, as in C#
- `Distinct`, `DistinctBy` and `GroupBy` take linear time (they compared every pair: 300 000 elements took 45 s);
  `OrderBy` sorts 300 000 elements by two keys in about a quarter of the memory
- `Single` stops at a second match and has .NET's messages ("Sequence contains more than one matching element")
- `Sum`, `Min`, `Max` and `Aggregate` have the type of the elements (or of what the selector returns): `bool b =
  list.Sum();` was accepted
- LINQ on arrays infers the element type (`new[] { 1 }.Where(...)` was an `IEnumerable<TSource>`), and the runtime's
  `IEnumerable<T>` parameters are checked: `new HashSet<int>(new[] { "a" })` is CS1503

**Equality as in C#:**

- `HashSet` items and `Dictionary` keys use `Equals` and `GetHashCode`: records, structs, `DateTime`, `TimeSpan`,
  `Guid` and classes that override them are found by value (`dict[new Point(0, 0)]` threw `KeyNotFoundException`,
  a `HashSet<DateTime>` kept duplicates); `0.1 + 0.2` and `0.3` are different `double` keys
- Records compare every field exactly (`new R(null)` equaled `new R("")` and `new R(0)`, and `"1"` equaled `"01"`,
  by PHP's loose comparison) and have a matching `GetHashCode()`; structs are equal by their fields (as
  `ValueType.Equals`); `GetHashCode()` of numbers and strings is stable

**Collection interfaces:**

- `IList<T>`, `ICollection<T>`, `IReadOnlyList<T>`, `IReadOnlyCollection<T>` have their members: `Count`, an indexer,
  `Add`, `Remove`, `Clear`, `Insert`, `RemoveAt`, `IndexOf` (`ICollection<Order> Orders = new List<Order>();
  Orders.Add(o)` did not compile); `IEnumerable<T>` has no `Count` or indexer, as in C#
- Conversions follow .NET: a `List` is every one of them, `HashSet`/`Dictionary` an `ICollection`, `Queue`/`Stack` an
  `IReadOnlyCollection`, an array an `IList` (of a fixed size); `IList<T>` and `ICollection<T>` are invariant; an
  `IEnumerable<T>` becomes a class or an array only with a cast (checked: `InvalidCastException`)
- `x is IList<int>` (and other generic or array types without a variable) was parsed as a constant

Fixed:

- `new Num(0)` passed no argument when the constructor has one parameter (an `int?`): the argument `0` was dropped
- `"n = " + query.Count`, with `Count` a method, printed `System.Delegate`; it is CS0019, as in C#
- `using var x = ...;` in top-level statements after other statements was taken for a using directive
- A delegate declaration gave "Anonymous methods are not supported"

## 0.8.2

Laravel, checked in a Laravel 13 app (controllers, models, relationships, form requests, validation,
middleware, Blade, queued jobs, events, Artisan):

- Eloquent relationships: `this.hasMany(typeof(Comment))` (it was a compile error: `typeof` gave a
  `System.Type`, PHP takes the class name). `typeof(X)` goes to PHP code as `X::class` wherever it takes a
  class name: a `string` parameter, or an untyped one of PHP code
- `casts`, `hidden`, ... declared as a `Dictionary` or `List` (a field that redeclares a property of a PHP
  base class) are stored as the PHP array Laravel reads (loading any model with `casts` failed)
- `rules()`, `messages()`, `casts()` ... of a form request or model return their `Dictionary`/`List` to
  Laravel as a PHP array (validation failed); SharpPHP code calling them still gets the collection
- A `List` or `Dictionary` given to an untyped parameter of PHP code (`view("posts", data)`) or in a call on a
  `dynamic` value is a PHP array, nested collections included (Blade views got an object)
- Event listeners in `app/Listeners/*.sphp` are registered automatically (Laravel only discovers `.php`
  files); one the app registers itself is not added twice

## 0.8.1

- Faster collections (measured on PHP 8.4, 1M elements): `List.Add` 2.2× faster than 0.8.0 (and 0.7.1),
  `list[i]` 1.6×, `Dictionary` writes and reads 1.9×; LINQ on a `List` back to 0.7.1's speed (0.8.0 was
  1.7× slower). The element type check no longer builds a message for every element, and LINQ walks a
  list's array instead of its iterator
- `foreach` over a `List` checks for changes ("Collection was modified") with less work per element

## 0.8.0

New in the language:

- C# 14 extension blocks: `extension(string text) { public int WordCount => ...; public string Shout() => ...; }`,
  static extension members (`extension(string) { public static string Line(int n) => ...; }`, called as
  `string.Line(5)`) and generic blocks (`extension<T>(IEnumerable<T> items)`), with completion and hover
- Local functions, in methods and in top-level statements (`static int Square(int x) => x * x;`): callable
  before their declaration, recursive, generic, iterators or `async`. They are compiled to private methods,
  so they cannot use the variables around them (SP8421 says so)
- Nested object and collection initializers: `new Order { Items = { "a", "b" }, Address = { City = "Paris" } }`
- Alignment in interpolations and composite formats: `$"{name,-10}|{total,8:N2}"`, `string.Format("{0,5}", x)`
- A string is an `IEnumerable<char>`: `text.Reverse()`, `text.Count(char.IsDigit)`, `text.Distinct()`,
  `new HashSet<char>(text)`, `new List<char>("abc")`
- `ReferenceEquals(a, b)` and `Equals(a, b)` without `object.`

New in the library:

- `System.Enum`: `GetNames`, `GetValues<T>()`, `Parse<T>`, `TryParse<T>`, `IsDefined`, `GetName`
- `System.Text.RegularExpressions`: `Regex` (static and instance `IsMatch`, `Match`, `Matches`, `Replace`
  with `$1`/`${name}` or an evaluator, `Split`, `Escape`), `Match`, `Group`, `MatchCollection`, `RegexOptions`
- `System.IO`: `File`, `Path`, `Directory`, `IOException`, `FileNotFoundException`, `DirectoryNotFoundException`
- `Guid` (with `==` by value), `System.Diagnostics.Stopwatch`, `MidpointRounding` for `Math.Round`
- LINQ: `MinBy`, `MaxBy`, `DistinctBy`, `Chunk`
- `List<T>.Capacity`, `EnsureCapacity`, `TrimExcess` and `new List<T>(capacity)`, which grow as in .NET
  (the capacity is never a limit, as in C#; a negative one throws `ArgumentOutOfRangeException`)
- `new string('-', 5)`, `new string(chars)`, `new string(chars, start, length)`; `string.Concat(sequence)`;
  `StringSplitOptions` (`RemoveEmptyEntries`, `TrimEntries`) for `Split`
- `double.ToString("R")` (the shortest exact digits) and `"G5"`-style precision

Fixed:

- `Count(predicate)` on a `List`, `Dictionary`, `HashSet`, `Queue`, `Stack` or group ignored the predicate and
  returned the whole count (PHP method names ignore case, so `Countable::count()` replaced LINQ's `Count`)
- A lambda captured the value of a variable instead of the variable when only the code around it changed it:
  `Func<int> get = () => count; count = 10; get()` gave the old value (C# gives 10)
- `1.0 / 0` threw `DivideByZeroException`; it is `∞` (and `0.0 / 0` `NaN`), as in C#
- Changing a `List<T>` in a `foreach` over it now throws `InvalidOperationException` ("Collection was
  modified"), as in .NET, instead of going on with a copy
- `list.Foo()` and `list.Lenght` on the runtime library's types compiled and failed when run; they are
  compile errors now (SP1061)
- `double` and `decimal` print up to 15 significant digits (they printed 14: `1.0 / 3` is `0.333333333333333`
  now); `ToString("E3")` rounds a half away from zero, as .NET does
- `A | B` of enum values failed at run time; it is a compile error with what to do instead (SP1010)
- `new int[2] { 1, 2, 3 }` (SP0847) and `new int[-1]` (SP0248) are compile errors; a negative size computed
  at run time throws `OverflowException`
- A default interface method gave "does not implement interface member" on the class; the error is now on
  the method: default interface methods are not supported (SP8701)
- `static int F() => ...` in top-level statements gave "Invalid expression term 'static'"
- `sharp vscode` on Windows found no `code` command (it is `code.cmd`)
- README: exact PhpStorm (LSP4IJ 0.30) and VS Code steps, including PHP from Homebrew on macOS and
  restarting the language server after an upgrade; the differences from C# for structs, arrays, `decimal`,
  `[Flags]` enums and local functions

## 0.7.1

- Laravel models and Artisan commands written in SharpPHP work:
  - a field that redeclares a property of a PHP base class (`Model::$fillable`, `$table`, `$casts`,
    `Command::$signature`) keeps the PHP declaration; it was emitted with a type
    (`protected array $fillable`), which PHP refuses for Laravel's untyped properties, so loading the class
    failed. A redeclaration that is more private (SP0507) or static where PHP's is not (SP0108) is a compile
    error now instead of a PHP fatal error
  - a SharpPHP class derived from a PHP class with `__callStatic`, `__call`, `__get` or `__set` answers names
    it does not declare, as the PHP class does: `Post.create(...)`, `Post.where(...)`, `post.title`
    (SP0117/SP1061 before)
  - `List`, `Dictionary` and `HashSet` arguments of such magic calls go as PHP arrays
    (`Post.create(new Dictionary<string, object> { ... })`)
  - Artisan commands in `app/Console/Commands/*.sphp` are registered (Laravel only finds `.php` files there)

## 0.7.0

- `DateTime` and `TimeSpan`, as in .NET: `DateTime.Now`, `new DateTime(2024, 12, 31)`, the date parts,
  `AddDays`, `AddMonths`, ..., the standard and custom formats (`ToString("yyyy-MM-dd")`,
  `$"{date:dddd, MMMM d}"`), `Parse`, `TryParse`, `ParseExact`, UTC and local time; `TimeSpan.FromMinutes(90)`,
  `TotalHours`, `ToString(@"hh\:mm")`, `Parse`. With their operators: `end - start` is a `TimeSpan`,
  `date + span`, `-span`, and dates and spans compare with `<`, `>`, `==` by value. Also `DateTimeKind`
  and `DayOfWeek`
- **Changed:** `DateTime` now means `System.DateTime` (as `Exception` means `System.Exception`); for PHP's
  `\DateTime` use an alias: `using PhpDateTime = DateTime;`
- Nullable value types have `HasValue`, `Value` (`InvalidOperationException` when there is none) and
  `GetValueOrDefault()`: `int? n`, `DateTime? due`; `==` and `<` on a `DateTime?` work as C#'s lifted
  operators
- `default(T)`, new arrays and `FirstOrDefault()` give C#'s default of an enum (its member of value 0), of
  `DateTime` and `TimeSpan`, and `null` for `int?` (they gave `null`, `null` and `0`)
- Interpolated strings apply escapes in a format, as C# does: `$"{span:hh\\:mm}"` formats with `hh\:mm`
- New compile errors from C#: CS0019 for an operator a type does not define (`DateTime + DateTime`) and
  CS0023 for `-` on a type that cannot be negated (`-date`, `-person`)
- `System.Text.StringBuilder`: `Append`, `AppendLine`, `AppendFormat`, `AppendJoin`, `Insert`, `Remove`,
  `Replace`, `Clear`, `ToString`, `Length`, `Capacity` and `sb[i]`, chaining as in .NET
- `StringComparison` for `Equals`, `Compare`, `Contains`, `StartsWith`, `EndsWith`, `IndexOf`, `LastIndexOf`
  and `Replace` (`name.Equals("ann", StringComparison.OrdinalIgnoreCase)`)
- LINQ: `ThenBy` and `ThenByDescending` after `OrderBy`/`OrderByDescending` (which return an
  `IOrderedEnumerable<T>` now, as in .NET), and `Zip(second, (a, b) => ...)`
- README: on Windows, stop the language server before upgrading (it keeps `vendor/bin/sharp` open), and
  how to complete an upgrade that stopped half-way
- CI: `actions/checkout@v6` (v4 ran on the deprecated Node.js 20)

## 0.6.1

- A lambda that writes an element of a captured array (`() => names[0] = "Bob"`, `i => counts[i]++`)
  changes the array the method sees, as in C#; it changed a copy (PHP arrays are values)
- Windows:
  - unhandled exceptions show the `.sphp` lines again (`at App.Program.Main() in .../Program.sphp:line 9`)
  - sources with the same name in different folders (`src/A/Helper.sphp`, `src/B/Helper.sphp`) no longer
    overwrite each other in the build, which made one of the classes missing
  - compile errors name `src/Program.sphp` instead of the full path
  - the language server reports errors while typing: it waited for a pause in the editor's messages that
    it could not see, as `stream_select()` reports pipes as always readable on Windows
  - completion after `using System.` lists `Collections`, `Linq`, ...
- Development: the tests pass on Windows too (LF line ends in every checkout, `NUL` for `/dev/null`); the
  test of parallel `HttpClient` requests is skipped there, as PHP's built-in web server answers one request
  at a time on Windows

## 0.6.0

- Extension methods: a static method of a non-generic static class whose first parameter is declared `this`
  (`public static string Shout(this string text)`) is called as `text.Shout()`, compiled to
  `StringExtensions::Shout($text)`. Found in the file's namespace, the ones around it and the imported ones;
  instance methods win, then the most specific `this` type; generic ones (`this IEnumerable<T> items`)
  infer `T` from the receiver; `?.` and null receivers work as in C#. Errors SP1106, SP1105, SP1100 and
  SP0121 (ambiguous call). Completion after a dot lists them; hover shows `(extension)`
- Parameter info in PhpStorm (LSP4IJ), VS Code and other LSP editors: typing `(` or `,` in a call shows the
  signature of the method or constructor, e.g. `Random(int? seed = ...)`, with the argument being typed in
  bold, also for unfinished calls, named arguments, `params` and type arguments (`list.Add(` on a
  `List<int>` shows `int item`). VS Code: run `vendor/bin/sharp vscode` again to update the extension
- Writing to an array element outside the array throws `IndexOutOfRangeException`, as in C#: `arr[3] = x`
  on an array of three elements, and `arr[i] ??= x`, `arr[i] += x`, `arr[i]++`, `out arr[i]`, added the
  element instead (PHP grows arrays), so the array got longer. Reading outside an array already threw.
  PHP arrays (from PHP code) still take new keys
- Composer: `ext-ctype` is required (the compiler's lexer uses it), `ext-curl` is suggested for `HttpClient`;
  a link to the documentation and more keywords for Packagist

## 0.5.0

- Generic variance as in C#: the compiler compares generic arguments in conversions. `List<Dog>` is no
  longer accepted as a `List<Animal>` (or a `List<int>` as a `List<string>`), while covariant and
  contravariant conversions work: `IEnumerable<Dog>` and `Dog[]` to `IEnumerable<Animal>`, `Func<Dog>` to
  `Func<Animal>`, `Action<Animal>` to `Action<Dog>`, and interfaces declared `interface I<out T>` /
  `interface I<in T>`. Variance safety of interfaces is checked (SP1961), and `in`/`out` on a class or
  method type parameter is an error (SP1960). Casts between invariant generic classes with other
  arguments are errors too; delegate types are named `Func<...>` / `Action<...>` in messages
- `using` statements and declarations (`using (var r = ...) { }`, `using (expr) ...`, `using var r = ...;`),
  disposing in reverse order on every exit (SP1674 for a type that is not `IDisposable`)
- Finalizers `~Name()`, compiled to `__destruct` (the base finalizer runs after), with `GC.SuppressFinalize`
- `System.GC` (`Collect`, `GetTotalMemory`, `CollectionCount`, `SuppressFinalize`, `ReRegisterForFinalize`,
  `WaitForPendingFinalizers`, `KeepAlive`), `WeakReference<T>` / `WeakReference`, and
  `System.Runtime.CompilerServices.ConditionalWeakTable<TKey, TValue>`
- `new object()`, and the discard `out _`
- README: a **Memory** section on how PHP's memory management differs from .NET's

## 0.4.2

- Records and anonymous objects implement `JsonSerializable`: a Laravel controller that returns one sends
  JSON (an anonymous object failed with a TypeError, a record was sent as its `ToString()` text), and
  `json_encode()` writes their properties, computed ones too, positional properties first
- Completion lists a class's own members before inherited ones: a facade's methods (`Log.info`,
  `Log.error`) before `Facade`'s `spy()` and `shouldReceive()`

## 0.4.1

- Class lookup on case-sensitive file systems (Linux): looking up a name such as `date` no longer hides the
  class `Date` that a PSR-4 autoloader loads only under its exact name

## 0.4.0

- `async` / `await`: async methods and lambdas, `Task` / `Task<T>` (`Run`, `Delay`, `WhenAll`, `WhenAny`,
  `FromResult`, `CompletedTask`, `Result`, `Wait`), `static async Task Main()` and `await` in top-level
  statements, on PHP Fibers and an event loop; C#'s errors for misuse (SP4033, SP1983, SP1988, SP1997, ...)
- `System.Net.Http.HttpClient`: requests in the background (curl_multi), so several are in flight at once
- `System.Threading.Tasks` and `System.Net.Http` are imported implicitly, as in .NET
- Runtime static properties written as `get_Name()` methods: `Environment.TickCount` is a property, as in C#
- VS Code: the extension in `editors/sharpphp` now starts the language server (completion, errors while
  typing, hover, go to definition), with settings `sharpphp.php.path` / `sharpphp.server.path` and the command
  **SharpPHP: Restart Language Server**; `sharp vscode` installs it (or writes the `.vsix`)
- Laravel: the package registers itself (package discovery); `.sphp` files under `app/` are compiled and
  their classes used by routes, the container and PHP code; `php artisan sharp:build`; production uses
  the existing build; compile errors show on Laravel's error page while Artisan keeps working
- PHP classes' `@method` and `@property` docblocks (Laravel's facades, models) declare members; static calls
  to classes with `__callStatic` pass through to PHP
- A function wins over a class whose name differs only in case: `url("/")` with the `URL` facade imported
- PHPStan's refined scalar types (`int<0, max>`, `non-empty-string`, `class-string<T>`) in docblocks
- The build directory gets a `.gitignore`
- Mixing PHP and SharpPHP: `Project::autoload()` makes compiled classes loadable from PHP in one line;
  `List`, `Dictionary` and `HashSet` become PHP arrays where PHP code takes an `array` (and PHP arrays become
  them where SharpPHP expects one); compiled methods with collection parameters accept PHP arrays;
  collections implement `JsonSerializable`
- Docblock types with spaces and nesting (`array<string, List<int>>`) are read correctly

## 0.3.3

- README: a complete **PhpStorm setup** guide (highlighting, completion and errors through LSP4IJ, running
  programs, the generated PHP, troubleshooting); the LSP4IJ menu item is **Import template...**

## 0.3.2

- `editors/lsp4ij/sharpphp/README.md`, missing from 0.3.1 (the README links to it)

## 0.3.1

- README: how to upgrade (a plain `composer update` stays within a 0.x minor version:
  `composer require armdevstack/sharp-php:^0.3`)
- Step-by-step PhpStorm setup and troubleshooting for the language server in `editors/lsp4ij/sharpphp`

## 0.3.0

- Language server: `sharp lsp` gives editors completion (members after a dot, names in scope, namespaces
  after `using`), errors while typing, hover and go to definition; PhpStorm uses it through the LSP4IJ
  plugin with the template in `editors/lsp4ij/sharpphp`
- The compiler's analysis mode (`Compiler::analyze`) records what names mean and goes on after errors

## 0.2.1

- `sharp serve` (and `app.Run()` from the command line) always shows error details on the 500 page,
  also when `display_errors` is off in php.ini: it is a development server

## 0.2.0

- Web apps: `System.Web` with `WebApp` (routes with `MapGet`/`MapPost`/..., route constraints, optional and
  catch-all segments, fallback, 404/405), `HttpRequest`, `HttpResponse`, `Results` and `IResult`, in the
  style of ASP.NET Core minimal APIs; `app.Handle(request)` for tests
- `sharp serve`: serves a project with PHP's built-in web server (static files from `wwwroot/`);
  `app.Run()` from the command line does the same
- Programs work under a web server: compile errors and unhandled exceptions answer HTTP 500 with an error
  page (details while `display_errors` is on) instead of failing on the undefined `STDERR`; console output
  is sent as text/plain; `Console.ReadLine()` returns null
- Anonymous types: `new { Id = 1, user.Name }`
- `System.Text.Json.JsonSerializer.Serialize`, `System.Net.WebUtility`
- Runtime methods can type the parameters of lambdas passed to them (`@param \Closure(HttpRequest): mixed`)

## 0.1.4

- README: step-by-step quick start for an empty project (example program, `index.php`, `.gitignore`, editor setup)

## 0.1.3

- Syntax highlighting for `.sphp` files in PhpStorm (TextMate bundle) and VS Code: `editors/sharpphp`

## 0.1.2

- The package is now `armdevstack/sharp-php` (it was published as `narek/sharp-php` before):
  `composer require armdevstack/sharp-php`

## 0.1.1

- `sharp` command: read the command line from `$_SERVER['argv']`, which is set even when
  `register_argc_argv` is off
- CI runs PHP 8.4 and 8.5 independently

## 0.1.0

First release.

- C#-like language (`.sphp`) compiled to PHP 8.4+: classes, records, structs, interfaces, enums,
  generics, properties (including static ones with accessors), lambdas, LINQ, pattern matching
  (type, relational and property patterns), `switch` expressions, `with` expressions, exceptions
- C# semantics where PHP differs: integer division, `char` as an integral type, value equality for
  records, banker's rounding, `NullReferenceException`, IComparable-aware ordering
- Compile-time checks like the C# compiler: conversions, argument counts, definite assignment,
  missing returns, switch fall-through, access modifiers, read-only members, interface implementation
- Runtime library: `System`, `System.Collections.Generic`, `System.Linq`
- `sharp` command (`run`, `build`, `check`, `compile`, `clean`) and cached builds
