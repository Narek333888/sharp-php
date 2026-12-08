<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SharpPhp\Compiler\CompilationFailed;
use SharpPhp\Compiler\Compiler;
use SharpPhp\Compiler\SourceFile;

final class DiagnosticsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, int, int}> */
    public static function errors(): iterable
    {
        $main = static fn(string $body): string => "using System;\nclass P\n{\n    static void Main()\n    {\n        $body\n    }\n}\n";
        $collections = static fn(string $body): string => "using System;\nusing System.Collections.Generic;\nusing System.Linq;\nclass P\n{\n    static void Main()\n    {\n        $body\n    }\n}\n";

        yield 'unknown name' => [$main('Console.WriteLine(x);'), 'SP0103', "The name 'x' does not exist in the current context", 6, 27];
        yield 'unknown root name' => [$main('Consol.WriteLine(1);'), 'SP0103', "The name 'Consol' does not exist in the current context", 6, 9];
        yield 'unknown type' => [$main('Foo f = null;'), 'SP0246', "The type or namespace name 'Foo' could not be found (are you missing a using directive or an assembly reference?)", 6, 9];
        yield 'missing semicolon' => [$main('var x = 1'), 'SP1002', '; expected', 6, 18];
        yield 'unknown member' => [$main('"text".Shout();'), 'SP1061', "'string' does not contain a definition for 'Shout' and no accessible extension method 'Shout' accepting a first argument of type 'string' could be found (are you missing a using directive or an assembly reference?)", 6, 16];
        yield 'static member via type' => [$main('Console.Nope();'), 'SP0117', "'Console' does not contain a definition for 'Nope'", 6, 17];
        $p = "\nclass P { static void Main() {} }";
        yield 'extension method outside a static class' => ['class Ext { public static string Shout(this string s) => s; }' . $p, 'SP1106', 'Extension method must be defined in a non-generic static class', 1, 7];
        yield 'extension method in a generic class' => ['static class G<T> { public static string Shout(this string s) => s; }' . $p, 'SP1106', 'Extension method must be defined in a non-generic static class', 1, 14];
        yield 'instance extension method' => ['static class Ext { public string Shout(this string s) => s; }' . $p, 'SP1105', 'Extension method must be static', 1, 34];
        yield "'this' on a later parameter" => ['static class Ext { public static string Join(string a, this string b) => a; }' . $p, 'SP1100', "Method 'Join' has a parameter modifier 'this' which is not on the first parameter", 1, 56];
        yield 'extension method not in scope' => ["namespace A { public static class E { public static string Shout(this string s) => s; } }\nnamespace B { class P { static void Main() { \"x\".Shout(); } } }", 'SP1061', "'string' does not contain a definition for 'Shout' and no accessible extension method 'Shout' accepting a first argument of type 'string' could be found (are you missing a using directive or an assembly reference?)", 2, 50];
        yield 'ambiguous extension methods' => ["static class E1 { public static string Shout(this string s) => s; }\nstatic class E2 { public static string Shout(this string s) => s; }\nclass P { static void Main() { \"x\".Shout(); } }", 'SP0121', "The call is ambiguous between the following methods or properties: 'E1.Shout(string)' and 'E2.Shout(string)'", 3, 36];
        yield 'operator a runtime type does not define' => [$main('var x = TimeSpan.FromDays(1) + DateTime.Now;'), 'SP0019', "Operator '+' cannot be applied to operands of type 'TimeSpan' and 'DateTime'", 6, 17];
        yield 'negation a runtime type does not define' => [$main('var x = -DateTime.Now;'), 'SP0023', "Operator '-' cannot be applied to operand of type 'DateTime'", 6, 17];
        yield 'implicit var without value' => [$main('var x;'), 'SP0818', 'Implicitly-typed variables must be initialized', 6, 13];
        yield 'duplicate local' => [$main('int a = 1; int a = 2;'), 'SP0128', "A local variable or function named 'a' is already defined in this scope", 6, 24];
        yield 'break outside loop' => [$main('break;'), 'SP0139', 'No enclosing loop out of which to break or continue', 6, 9];
        yield 'rethrow outside catch' => [$main('throw;'), 'SP0156', 'A throw statement with no arguments is not allowed outside of a catch clause', 6, 9];
        yield 'abstract instantiation' => ["abstract class A {}\nclass P { static void Main() { var a = new A(); } }", 'SP0144', "Cannot create an instance of the abstract type or interface 'A'", 2, 40];
        yield 'instance from static' => ["class P\n{\n    int count;\n    static void Main() { count = 1; }\n}", 'SP0120', "An object reference is required for the non-static field, method, or property 'P.count'", 4, 26];
        yield 'same signature' => ["class P\n{\n    void A(int y) {}\n    int A(int x) => x;\n    static void Main() {}\n}", 'SP0111', "Type 'P' already defines a member called 'A' with the same parameter types", 4, 9];
        yield 'bad override' => ["class P\n{\n    public override void Run() {}\n    static void Main() {}\n}", 'SP0115', "'P.Run()': no suitable method found to override", 3, 26];
        yield 'unterminated string' => [$main('var s = "abc;'), 'SP1001', 'Newline in constant', 6, 17];
        yield 'void return value' => ["class P { static void Main() { return 1; } }", 'SP0127', "Since 'P.Main()' returns void, a return keyword must not be followed by an object expression", 1, 32];
        yield 'too many arguments' => ["class P\n{\n    static int Sq(int x) => x * x;\n    static void Main() { Sq(1, 2); }\n}", 'SP1501', "No overload for method 'Sq' takes 2 arguments", 4, 26];
        yield 'missing argument' => ["class P\n{\n    static int Add(int a, int b) => a + b;\n    static void Main() { Add(1); }\n}", 'SP7036', "There is no argument given that corresponds to the required parameter 'b' of 'P.Add(int, int)'", 4, 26];
        yield 'unknown named argument' => ["class P\n{\n    static int Sq(int x) => x * x;\n    static void Main() { Sq(y: 1); }\n}", 'SP1739', "The best overload for 'Sq' does not have a parameter named 'y'", 4, 29];
        yield 'too many constructor arguments' => ["record R(int A);\nclass P { static void Main() { var r = new R(1, 2); } }", 'SP1729', "'R' does not contain a constructor that takes 2 arguments", 2, 44];
        yield 'missing base constructor argument' => ["class A { public A(int x) {} }\nclass B : A { public B() {} }\nclass P { static void Main() {} }", 'SP7036', "There is no argument given that corresponds to the required parameter 'x' of 'A.A(int)'", 2, 22];
        yield 'too many delegate arguments' => [$main('Func<int, int> f = x => x; f(1, 2);'), 'SP1593', "Delegate 'Func<int, int>' does not take 2 arguments", 6, 36];
        yield 'abstract member in concrete class' => ["class A { public abstract void M(int x); }\nclass P { static void Main() {} }", 'SP0513', "'A.M(int)' is abstract but it is contained in non-abstract type 'A'", 1, 32];
        yield 'abstract member not implemented' => ["abstract class A { public abstract int Size { get; } }\nclass B : A { }\nclass P { static void Main() {} }", 'SP0534', "'B' does not implement inherited abstract member 'A.Size.get'", 2, 7];
        yield 'interface member not implemented' => ["interface IRun { void Run(); }\nclass A : IRun { }\nclass P { static void Main() {} }", 'SP0535', "'A' does not implement interface member 'IRun.Run()'", 2, 11];
        yield 'inherited interface member not implemented' => ["interface IA { void A(); }\ninterface IB : IA { }\nabstract class Base : IB { public void A() {} }\nclass C : Base { }\nclass D : IB { }\nclass P { static void Main() {} }", 'SP0535', "'D' does not implement interface member 'IA.A()'", 5, 11];
        yield 'IComparable without CompareTo' => ["class A : IComparable<A> { }\nclass P { static void Main() {} }", 'SP0535', "'A' does not implement interface member 'IComparable<A>.CompareTo(A?)'", 1, 11];
        // The interface's members with the class's type arguments, as C# names them: T? of a value type is that type.
        yield 'IComparable<int> without CompareTo' => ["struct S : IComparable<int> { }\nclass P { static void Main() {} }", 'SP0535', "'S' does not implement interface member 'IComparable<int>.CompareTo(int)'", 1, 12];
        yield 'IComparer<string> without Compare' => ["class Len : IComparer<string> { }\nclass P { static void Main() {} }", 'SP0535', "'Len' does not implement interface member 'IComparer<string>.Compare(string?, string?)'", 1, 13];
        yield 'Comparer<int> without Compare' => ["class C : Comparer<int> { }\nclass P { static void Main() {} }", 'SP0534', "'C' does not implement inherited abstract member 'Comparer<int>.Compare(int, int)'", 1, 7];
        yield 'IReadOnlyDictionary without TryGetValue' => ["class D : IReadOnlyDictionary<string, int> { public int this[string key] => 0; public IEnumerable<string> Keys => null; public IEnumerable<int> Values => null; public int Count => 0; public bool ContainsKey(string key) => false; public IEnumerator<KeyValuePair<string, int>> GetEnumerator() => null; System.Collections.IEnumerator System.Collections.IEnumerable.GetEnumerator() => null; }\nclass P { static void Main() {} }", 'SP0535', "'D' does not implement interface member 'IReadOnlyDictionary<string, int>.TryGetValue(string, out int)'", 1, 11];
        yield 'tuple of one element' => [$main('var t = (a: 1);'), 'SP8124', 'Tuple must contain at least two elements.', 6, 22];
        yield 'string to int' => [$main('int a = "hello";'), 'SP0029', "Cannot implicitly convert type 'string' to 'int'", 6, 17];
        yield 'int condition' => [$main('int n = 1; if (n) { }'), 'SP0029', "Cannot implicitly convert type 'int' to 'bool'", 6, 24];
        yield 'double to int' => [$main('int a = 2.5;'), 'SP0266', "Cannot implicitly convert type 'double' to 'int'. An explicit conversion exists (are you missing a cast?)", 6, 17];
        yield 'null to int' => [$main('int a = null;'), 'SP0037', "Cannot convert null to 'int' because it is a non-nullable value type", 6, 17];
        yield 'argument type' => ["class P\n{\n    static int Sq(int x) => x * x;\n    static void Main() { Sq(\"a\"); }\n}", 'SP1503', "Argument 1: cannot convert from 'string' to 'int'", 4, 29];
        yield 'generic collection argument' => [$main('var l = new List<int>(); l.Add("s");'), 'SP1503', "Argument 1: cannot convert from 'string' to 'int'", 6, 40];
        yield 'return type' => ["class P\n{\n    static int F() { return \"x\"; }\n    static void Main() {}\n}", 'SP0029', "Cannot implicitly convert type 'string' to 'int'", 3, 29];
        yield 'missing return' => ["class P\n{\n    static int F(bool b) { if (b) return 1; }\n    static void Main() {}\n}", 'SP0161', "'P.F(bool)': not all code paths return a value", 3, 16];
        yield 'missing return in lambda' => [$main('Func<int, int> f = x => { if (x > 0) return 1; };'), 'SP1643', "Not all code paths return a value in lambda expression of type 'Func<int, int>'", 6, 30];
        yield 'private field' => ["class A { int _x; }\nclass P { static void Main() { var a = new A(); var y = a._x; } }", 'SP0122', "'A._x' is inaccessible due to its protection level", 2, 59];
        yield 'protected member through the base type' => ["class B { protected int X; }\nclass D : B { int Get(B other) => other.X; }\nclass P { static void Main() {} }", 'SP1540', "Cannot access protected member 'B.X' via a qualifier of type 'B'; the qualifier must be of type 'D' (or derived from it)", 2, 41];
        yield 'override that changes the access' => ["class B { public virtual void M() { } }\nclass D : B { protected override void M() { } }\nclass P { static void Main() {} }", 'SP0507', "'D.M()': cannot change access modifiers when overriding 'public' inherited member 'B.M()'", 2, 39];
        yield 'return type less accessible' => ["public class A { private class Hidden { } public Hidden Get() => new Hidden(); }\nclass P { static void Main() {} }", 'SP0050', "Inconsistent accessibility: return type 'A.Hidden' is less accessible than method 'A.Get()'", 1, 57];
        yield 'parameter type less accessible' => ["class Hidden { }\npublic class A { public void Take(Hidden h) { } }\nclass P { static void Main() {} }", 'SP0051', "Inconsistent accessibility: parameter type 'Hidden' is less accessible than method 'A.Take(Hidden)'", 2, 30];
        yield 'constructor parameter less accessible' => ["class Hidden { }\npublic record R(Hidden H);\nclass P { static void Main() {} }", 'SP0051', "Inconsistent accessibility: parameter type 'Hidden' is less accessible than method 'R.R(Hidden)'", 2, 15];
        yield 'property type less accessible' => ["class Hidden { }\npublic class A { public List<Hidden> All { get; } = new(); }\nclass P { static void Main() {} }", 'SP0053', "Inconsistent accessibility: property type 'List<Hidden>' is less accessible than property 'A.All'", 2, 38];
        yield 'base class less accessible' => ["class Hidden { }\npublic class A : Hidden { }\nclass P { static void Main() {} }", 'SP0060', "Inconsistent accessibility: base class 'Hidden' is less accessible than class 'A'", 2, 14];
        yield 'get-only property' => ["class A { public int X { get; } }\nclass P { static void Main() { var a = new A(); a.X = 1; } }", 'SP0200', "Property or indexer 'A.X' cannot be assigned to -- it is read only", 2, 49];
        yield 'private setter' => ["class A { public int X { get; private set; } }\nclass P { static void Main() { var a = new A(); a.X = 1; } }", 'SP0272', "The property or indexer 'A.X' cannot be used in this context because the set accessor is inaccessible", 2, 49];
        yield 'init-only property' => ["record R(int X);\nclass P { static void Main() { var r = new R(1); r.X = 2; } }", 'SP8852', "Init-only property or indexer 'R.X' can only be assigned in an object initializer, or on 'this' or 'base' in an instance constructor or an 'init' accessor.", 2, 50];
        yield 'readonly field' => ["class A { readonly int _n; void M() { _n = 1; } }\nclass P { static void Main() {} }", 'SP0191', 'A readonly field cannot be assigned to (except in a constructor or init-only setter of the type in which the field is defined or a variable initializer)', 1, 39];
        yield 'unassigned local' => [$main('int x; Console.WriteLine(x);'), 'SP0165', "Use of unassigned local variable 'x'", 6, 34];
        yield 'local assigned in one branch' => ["class P\n{\n    static int F(bool b) { int x; if (b) x = 1; return x; }\n    static void Main() {}\n}", 'SP0165', "Use of unassigned local variable 'x'", 3, 56];
        yield 'with on a class' => ["class A { public int X { get; set; } }\nclass P { static void Main() { var a = new A(); var b = a with { X = 1 }; } }", 'SP8858', "The receiver type 'A' is not a valid record type and is not a struct type.", 2, 57];
        yield 'with on a get-only member' => ["record R(int X) { public int Y { get; } }\nclass P { static void Main() { var r = new R(1); var s = r with { Y = 2 }; } }", 'SP0200', "Property or indexer 'R.Y' cannot be assigned to -- it is read only", 2, 67];
        yield 'with value type' => ["record R(int X);\nclass P { static void Main() { var r = new R(1); var s = r with { X = \"a\" }; } }", 'SP0029', "Cannot implicitly convert type 'string' to 'int'", 2, 71];
        yield 'unknown member in property pattern' => ["class A { public int X { get; set; } }\nclass P { static void Main() { object o = new A(); var b = o is A { Z: 1 }; } }", 'SP0117', "'A' does not contain a definition for 'Z'", 2, 69];
        yield 'static property passed by ref' => ["static class C { public static int X { get => 1; set { } } }\nclass P { static void F(ref int v) {} static void Main() { F(ref C.X); } }", 'SP0206', 'A non ref-returning property or indexer may not be used as an out or ref value', 2, 66];
        yield 'out parameter not assigned' => ["class P\n{\n    static void F(out int x) { }\n    static void Main() {}\n}", 'SP0177', "The out parameter 'x' must be assigned to before control leaves the current method", 3, 17];
        yield 'static interface implementation' => ["interface I { void F(); }\nclass C : I { public static void F() {} }\nclass P { static void Main() {} }", 'SP0736', "'C' does not implement instance interface member 'I.F()'. 'C.F()' cannot implement the interface member because it is static.", 2, 11];
        yield 'interface signature mismatch' => ["interface I { int F(int x); }\nclass C : I { public int F() => 1; }\nclass P { static void Main() {} }", 'SP0535', "'C' does not implement interface member 'I.F(int)'", 2, 11];
        yield 'switch section falls through' => [$main('switch (1) { case 1: Console.WriteLine(1); case 2: break; }'), 'SP0163', "Control cannot fall through from one case label ('case 1:') to another", 6, 22];
        yield 'assigned only before an unreachable break' => ["class P\n{\n    static int F(int i) { int x; while (true) { if (i > 2) break; else continue; x = 1; } return x; }\n    static void Main() {}\n}", 'SP0165', "Use of unassigned local variable 'x'", 3, 98];
        yield 'char to a user string parameter' => ["class P\n{\n    static void F(string s) {}\n    static void Main() { F('a'); }\n}", 'SP1503', "Argument 1: cannot convert from 'char' to 'string'", 4, 28];
        yield 'missing .NET overload in the runtime' => [$main('"x".PadLeft(1, \'a\', 2);'), 'SP1501', "No overload for method 'PadLeft' takes 3 arguments (the SharpPHP runtime library does not implement this .NET overload)", 6, 13];
        yield 'private nested type' => ["class Outer { class Inner { } }
class P { static void Main() { var x = new Outer.Inner(); } }", 'SP0122', "'Outer.Inner' is inaccessible due to its protection level", 2, 50];
        yield 'anonymous type property assigned' => [$main('var a = new { X = 1 }; a.X = 2;'), 'SP0200', "Property or indexer '<anonymous type: int X>.X' cannot be assigned to -- it is read only", 6, 32];
        yield 'anonymous type unknown property' => [$main('var a = new { X = 1 }; Console.WriteLine(a.Y);'), 'SP1061', "'<anonymous type: int X>' does not contain a definition for 'Y' and no accessible extension method 'Y' accepting a first argument of type '<anonymous type: int X>' could be found (are you missing a using directive or an assembly reference?)", 6, 52];
        yield 'anonymous type null property' => [$main('var a = new { X = null };'), 'SP0828', "Cannot assign '<null>' to anonymous type property", 6, 23];
        yield 'anonymous type lambda property' => [$main('var a = new { F = (int x) => x };'), 'SP0828', "Cannot assign 'lambda expression' to anonymous type property", 6, 23];
        yield 'anonymous type duplicate property' => [$main('var a = new { X = 1, X = 2 };'), 'SP0833', 'An anonymous type cannot have multiple properties with the same name', 6, 30];
        yield 'anonymous type unnamed property' => [$main('var a = new { 1 + 2 };'), 'SP0746', 'Invalid anonymous type member declarator. Anonymous type members must be declared with a member assignment, simple name or member access.', 6, 23];
        yield 'anonymous types of different shape' => [$main('var a = new { X = 1 }; a = new { X = "s" };'), 'SP0029', "Cannot implicitly convert type '<anonymous type: string X>' to '<anonymous type: int X>'", 6, 36];
        yield 'documented magic method arguments' => ["using Illuminate.Support.Facades;\nclass P { static void Main() { Config.set(); } }", 'SP7036', "There is no argument given that corresponds to the required parameter 'key' of 'Config.set(object, object)'", 2, 39];
        yield 'await outside an async method' => [$main('await Task.Delay(1);'), 'SP4033', "The 'await' operator can only be used within an async method. Consider marking this method with the 'async' modifier and changing its return type to 'Task'.", 6, 9];
        yield 'async method returning int' => ["class P\n{\n    static async int F() => 1;\n    static void Main() {}\n}", 'SP1983', 'The return type of an async method must be void, Task, Task<T>, a task-like type, IAsyncEnumerable<T>, or IAsyncEnumerator<T>', 3, 22];
        yield 'async method with ref parameter' => ["using System.Threading.Tasks;\nclass P\n{\n    static async Task F(ref int x) { await Task.Delay(1); }\n    static void Main() {}\n}", 'SP1988', 'Async methods cannot have ref, in or out parameters', 4, 33];
        yield 'awaiting an int' => ["using System.Threading.Tasks;\nclass P\n{\n    static async Task F() { await 5; }\n    static void Main() {}\n}", 'SP1061', "'int' does not contain a definition for 'GetAwaiter' and no accessible extension method 'GetAwaiter' accepting a first argument of type 'int' could be found (are you missing a using directive or an assembly reference?)", 4, 29];
        yield 'async Task returning a value' => ["using System.Threading.Tasks;\nclass P\n{\n    static async Task F() { await Task.Delay(1); return 1; }\n    static void Main() {}\n}", 'SP1997', "Since 'P.F()' is an async method that returns 'Task', a return keyword must not be followed by an object expression", 4, 50];
        yield 'async Task<T> result type' => ["using System.Threading.Tasks;\nclass P\n{\n    static async Task<int> F() { await Task.Delay(1); return \"x\"; }\n    static void Main() {}\n}", 'SP0029', "Cannot implicitly convert type 'string' to 'int'", 4, 62];
        yield 'await result type' => ["using System.Threading.Tasks;\nclass P\n{\n    static async Task<int> F() => 1;\n    static async Task G() { string s = await F(); }\n    static void Main() {}\n}", 'SP0029', "Cannot implicitly convert type 'int' to 'string'", 5, 40];
        yield 'route handler request is typed' => ["using System.Web;
class P { static void Main() { WebApp.Create().MapGet(\"/\", req => { int m = req.Method; return m; }); } }", 'SP0029', "Cannot implicitly convert type 'string' to 'int'", 2, 77];
        yield 'invariant generic class' => ['class Animal {}
class Dog : Animal {}
interface IBox<out T> { T Get(); }
class P { static void Main() { List<Animal> a = new List<Dog>(); } }', 'SP0029', "Cannot implicitly convert type 'System.Collections.Generic.List<Dog>' to 'System.Collections.Generic.List<Animal>'", 4, 49];
        yield 'variance in the wrong direction' => ['class Animal {}
class Dog : Animal {}
interface IBox<out T> { T Get(); }
class P { static void Main(IBox<Animal> b) { IBox<Dog> d = b; } }', 'SP0266', "Cannot implicitly convert type 'IBox<Animal>' to 'IBox<Dog>'. An explicit conversion exists (are you missing a cast?)", 4, 60];
        yield 'delegate variance' => ['class Animal {}
class Dog : Animal {}
interface IBox<out T> { T Get(); }
class P { static void Main() { Func<Animal> f = () => new Animal(); Func<Dog> g = f; } }', 'SP0266', "Cannot implicitly convert type 'System.Func<Animal>' to 'System.Func<Dog>'. An explicit conversion exists (are you missing a cast?)", 4, 83];
        yield 'variance on a class' => ['class Box<out T> {}
class P { static void Main() {} }', 'SP1960', 'Invalid variance modifier. Only interface and delegate type parameters can be specified as variant.', 1, 11];
        yield 'covariant parameter' => ['interface IBox<out T> { void Put(T item); }
class P { static void Main() {} }', 'SP1961', "Invalid variance: The type parameter 'T' must be contravariantly valid on 'IBox<T>.Put(T)'. 'T' is covariant.", 1, 34];
        yield 'using a non-disposable' => [$main('using (var s = "text") { }'), 'SP1674', "'string': type used in a using statement must implement 'System.IDisposable'.", 6, 16];
        yield 'finalizer name' => ['class A { ~B() {} }
class P { static void Main() {} }', 'SP0574', 'Name of destructor must match name of type', 1, 12];
        yield 'finalizer in a struct' => ['struct S { ~S() {} }
class P { static void Main() {} }', 'SP0575', 'Only class types can contain destructors', 1, 13];
        yield 'finalizer modifier' => ['class A { public ~A() {} }
class P { static void Main() {} }', 'SP0106', "The modifier 'public' is not valid for this item", 1, 19];
        yield 'finalizer in a static class' => ['static class A { ~A() {} }
class P { static void Main() {} }', 'SP0711', 'Static classes cannot contain destructors', 1, 19];
        yield 'object constructor arguments' => [$main('var o = new object(1);'), 'SP1729', "'object' does not contain a constructor that takes 1 arguments", 6, 21];
        yield 'extension block: instance member without a receiver name' => ['static class E { extension(string) { public int Size => 1; } }
class P { static void Main() {} }', 'SP9303', "'Size': cannot declare instance members in an extension block with an unnamed receiver parameter", 1, 49];
        yield 'extension block: auto-property' => ['static class E { extension(string s) { public int Size { get; } } }
class P { static void Main() {} }', 'SP9282', 'This member is not allowed in an extension block', 1, 51];
        yield 'extension block: setter' => ['static class E { extension(string s) { public int Size { get => 1; set { } } } }
class P { static void Main() {} }', 'SP1010', "Extension properties with a 'set' accessor are not supported; declare a method instead", 1, 68];
        yield 'extension block: field' => ['static class E { extension(string s) { int count; } }
class P { static void Main() {} }', 'SP9282', 'This member is not allowed in an extension block', 1, 44];
        yield 'extension block: modifier' => ['static class E { public extension(string s) { } }
class P { static void Main() {} }', 'SP0106', "The modifier 'public' is not valid for this item", 1, 25];
        yield 'extension block in a non-static class' => ['class E { extension(string) { public static int Zero => 0; } }
class P { static void Main() {} }', 'SP9283', 'Extensions must be declared in a top-level, non-generic, static class', 1, 11];
        yield 'assigning an extension property' => ['static class E { extension(string s) { public int Size => s.Length; } }
class P { static void Main() { "x".Size = 2; } }', 'SP0200', "Property or indexer 'E.extension(string).Size' cannot be assigned to -- it is read only", 2, 32];
        yield 'array initializer too long' => [$main('var a = new string[2] { "a", "b", "c" };'), 'SP0847', "An array initializer of length '2' is expected", 6, 31];
        yield 'negative constant array size' => [$main('var a = new int[-1];'), 'SP0248', 'Cannot create an array with a negative size', 6, 25];
        yield 'combining enum values' => [$main('var o = System.DayOfWeek.Monday | System.DayOfWeek.Friday;'), 'SP1010', "Combining values of an enum without [Flags] with '|' is not supported: SharpPHP compiles it to a PHP enum, which has no combined values; add [Flags] to the enum", 6, 17];
        yield 'string constructor arguments' => [$main('var s = new string(1.5);'), 'SP1729', "'string' does not contain a constructor that takes these arguments (use new string(char c, int count) or new string(char[] value))", 6, 17];
        yield 'static local function uses an outer variable' => [$main('int n = 1; Console.WriteLine(F()); static int F() => n;'), 'SP8421', "A static local function cannot contain a reference to 'n'.", 6, 62];
        yield 'two top-level local functions with one name' => ["System.Console.WriteLine(F());\nint F() => 1;\nint F() => 2;", 'SP0128', "A local variable or function named 'F' is already defined in this scope", 3, 5];
        yield 'nested initializer on a value' => ["class P { public int N { get; set; } static void Main() { var x = new P { N = { } }; } }", 'SP1918', "Members of property 'P.N' of type 'int' cannot be assigned with an object initializer because it is of a value type", 1, 75];
        yield 'unknown method of a library class' => [$main('new System.Collections.Generic.List<int>().Foo();'), 'SP1061', "'List<int>' does not contain a definition for 'Foo' and no accessible extension method 'Foo' accepting a first argument of type 'List<int>' could be found (are you missing a using directive or an assembly reference?)", 6, 52];
        yield 'unknown property of a library class' => [$main('var n = new System.Collections.Generic.List<int>().Lenght;'), 'SP1061', "'List<int>' does not contain a definition for 'Lenght' and no accessible extension method 'Lenght' accepting a first argument of type 'List<int>' could be found (are you missing a using directive or an assembly reference?)", 6, 60];
        yield 'event invoked from outside' => ["class B { public event System.Action? E; }\nclass P { static void Main() { new B().E?.Invoke(); } }", 'SP0070', "The event 'B.E' can only appear on the left hand side of += or -= (except when used from within the type 'B')", 2, 40];
        yield 'event of a non-delegate type' => ['class B { public event int E; }', 'SP0066', "'B.E': event must be of a delegate type", 1, 28];
        yield 'await in a lock' => ["class P\n{\n    static async System.Threading.Tasks.Task Main()\n    {\n        var o = new object(); lock (o) { await System.Threading.Tasks.Task.Delay(1); }\n    }\n}\n", 'SP1996', 'Cannot await in the body of a lock statement', 5, 42];
        yield 'lock on a value type' => [$main('int x = 1; lock (x) { }'), 'SP0185', "'int' is not a reference type as required by the lock statement", 6, 26];
        yield 'IEnumerable has no indexer' => [$collections('IEnumerable<int> e = new List<int>(); var x = e[0];'), 'SP0021', "Cannot apply indexing with [] to an expression of type 'IEnumerable<int>'", 8, 55];
        yield 'IEnumerable has Count() only' => [$collections('IEnumerable<int> e = new List<int>(); var n = e.Count;'), 'SP8917', 'The delegate type could not be inferred.', 8, 55];
        yield 'IReadOnlyList indexer is read-only' => [$collections('IReadOnlyList<int> r = new List<int>(); r[0] = 1;'), 'SP0200', "Property or indexer 'IReadOnlyList<int>.this[int]' cannot be assigned to -- it is read only", 8, 49];
        yield 'IReadOnlyList has no Add' => [$collections('IReadOnlyList<int> r = new List<int>(); r.Add(1);'), 'SP1061', "'IReadOnlyList<int>' does not contain a definition for 'Add' and no accessible extension method 'Add' accepting a first argument of type 'IReadOnlyList<int>' could be found (are you missing a using directive or an assembly reference?)", 8, 51];
        yield 'a query is not a List' => [$collections('List<int> l = new List<int>().Where(x => x > 1);'), 'SP0266', "Cannot implicitly convert type 'System.Collections.Generic.IEnumerable<int>' to 'System.Collections.Generic.List<int>'. An explicit conversion exists (are you missing a cast?)", 8, 23];
        yield 'a query is not an array' => [$collections('int[] a = new List<int>().Select(x => x);'), 'SP0266', "Cannot implicitly convert type 'System.Collections.Generic.IEnumerable<int>' to 'int[]'. An explicit conversion exists (are you missing a cast?)", 8, 19];
        yield 'a Queue is no ICollection<T>' => [$collections('ICollection<int> c = new Queue<int>();'), 'SP0266', "Cannot implicitly convert type 'System.Collections.Generic.Queue<int>' to 'System.Collections.Generic.ICollection<int>'. An explicit conversion exists (are you missing a cast?)", 8, 30];
        yield 'a method group in a concatenation' => [$collections('var s = "n" + new[] { 1 }.OrderBy(x => x).Count;'), 'SP0019', "Operator '+' cannot be applied to operands of type 'string' and 'method group'", 8, 17];
        yield 'iterator with a ref parameter' => [$collections('static IEnumerable<int> F(ref int x) { yield return x; }'), 'SP1623', 'Iterators cannot have ref, in or out parameters', 8, 43];
        yield 'constant out of a byte' => [$main('byte x = 10000;'), 'SP0031', "Constant value '10000' cannot be converted to a 'byte'", 6, 18];
        yield 'byte plus byte is an int' => [$main('byte x = 1; byte y = 2; byte z = x + y;'), 'SP0266', "Cannot implicitly convert type 'int' to 'byte'. An explicit conversion exists (are you missing a cast?)", 6, 42];
        yield 'long to int' => [$main('long l = 5; int i = l;'), 'SP0266', "Cannot implicitly convert type 'long' to 'int'. An explicit conversion exists (are you missing a cast?)", 6, 29];
        yield 'constant cast out of range' => [$main('var s = (short)70000;'), 'SP0221', "Constant value '70000' cannot be converted to a 'short' (use 'unchecked' syntax to override)", 6, 17];
        yield 'byte += an int' => [$main('byte b = 1; int i = 5; b += i;'), 'SP0266', "Cannot implicitly convert type 'int' to 'byte'. An explicit conversion exists (are you missing a cast?)", 6, 32];
        yield 'char += an int' => [$main("char c = 'a'; c += 1;"), 'SP0266', "Cannot implicitly convert type 'int' to 'char'. An explicit conversion exists (are you missing a cast?)", 6, 23];
        yield 'int += a double' => [$main('int i = 0; i += 1.5;'), 'SP0266', "Cannot implicitly convert type 'double' to 'int'. An explicit conversion exists (are you missing a cast?)", 6, 20];
        yield 'byte += a constant out of range' => [$main('byte b = 1; b += 1000;'), 'SP0031', "Constant value '1000' cannot be converted to a 'byte'", 6, 21];
        yield 'size in a rank specifier' => [$main('var a = new int[3][0];'), 'SP0178', "Invalid rank specifier: expected ',' or ']'", 6, 28];
        yield 'default interface method of a class' => ["interface I { void Hi() { } }
class C : I { static void Main() { new C().Hi(); } }", 'SP1061', "'C' does not contain a definition for 'Hi' and no accessible extension method 'Hi' accepting a first argument of type 'C' could be found (are you missing a using directive or an assembly reference?)", 2, 44];
    }

    #[DataProvider('errors')]
    public function testDiagnostic(string $source, string $code, string $message, int $line, int $column): void
    {
        $diagnostic = $this->compileError($source);

        $this->assertSame($code, $diagnostic->code);
        $this->assertSame($message, $diagnostic->message);
        $this->assertSame([$line, $column], [$diagnostic->line, $diagnostic->column]);
    }

    public function testErrorsFromSeveralFilesAreCollected(): void
    {
        try {
            (new Compiler())->compile([
                new SourceFile('A.sphp', 'class A { void M() { undefinedA(); } }'),
                new SourceFile('B.sphp', 'class B { void M() { int x = } }'),
            ]);
            $this->fail('Expected compile errors');
        } catch (CompilationFailed $e) {
            $this->assertCount(2, $e->diagnostics);
            $this->assertSame(['B.sphp', 'A.sphp'], array_map(static fn($d) => $d->file->path, $e->diagnostics));
        }
    }

    public function testDuplicateEntryPointsAreReported(): void
    {
        try {
            (new Compiler())->compileString("class A { static void Main() {} }\nclass B { static void Main() {} }");
            $this->fail('Expected a compile error');
        } catch (CompilationFailed $e) {
            $this->assertSame('SP0017', $e->diagnostics[0]->code);
            $this->assertStringContainsString('A.Main(), B.Main()', $e->diagnostics[0]->message);
        }
    }

    public function testRenderedReportShowsCodeFrame(): void
    {
        try {
            (new Compiler())->compile([new SourceFile('/project/src/Program.sphp', "class P {\n    static void Main() { Missing(); }\n}")]);
            $this->fail('Expected a compile error');
        } catch (CompilationFailed $e) {
            $this->assertSame(
                "src/Program.sphp(2,26): error SP0103: The name 'Missing' does not exist in the current context\n"
                . "    2 |     static void Main() { Missing(); }\n"
                . "      |                          ^\n"
                . "\n"
                . 'Build FAILED. 1 error(s).',
                self::lf($e->render('/project')),
            );
        }
    }
}
