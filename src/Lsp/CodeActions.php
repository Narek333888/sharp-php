<?php

declare(strict_types=1);

namespace SharpPhp\Lsp;

use SharpPhp\Compiler\SemanticModel;
use SharpPhp\Compiler\SourceFile;
use SharpPhp\Lexer\Lexer;
use SharpPhp\Lexer\Token;
use SharpPhp\Lexer\TokenType;
use SharpPhp\Semantics\MemberSymbol;
use SharpPhp\Semantics\Names;
use SharpPhp\Semantics\ParameterSymbol;
use SharpPhp\Semantics\ResolutionContext;
use SharpPhp\Semantics\Type;
use SharpPhp\Semantics\TypeResolver;
use SharpPhp\Semantics\TypeSymbol;
use SharpPhp\Syntax\CompilationUnit;
use SharpPhp\Syntax\TypeDecl;

/**
 * Quick fixes, offered with Alt+Enter (the light bulb): "Implement interface" and "Implement abstract class" on the
 * declaration of a class that leaves members out, writing them as C# editors do (methods that throw
 * NotImplementedException, auto-properties), and "using X;" for a type or name of a namespace not imported.
 *
 * Positions in are 1-based lines; the actions out are LSP CodeActions with their edits.
 *
 * @phpstan-import-type Missing from \SharpPhp\Compiler\ImplementationVerifier
 */
final class CodeActions
{
    private const string NOT_IMPLEMENTED = 'throw new NotImplementedException();';

    /** @var list<Token>|null */
    private ?array $tokens = null;

    /** @var array<string, list<array{0: string, 1: string}>>|null short name => [namespace, PHP class], of the runtime library's types */
    private static ?array $runtimeTypes = null;

    public function __construct(private readonly SemanticModel $model, private readonly SourceFile $file) {}

    /**
     * @param list<array<string, mixed>> $diagnostics the LSP diagnostics the editor sends with the request
     * @return list<array<string, mixed>> LSP CodeActions
     */
    public function at(int $line, int $endLine, array $diagnostics): array
    {
        $actions = [];
        foreach ($this->model->types[$this->file->path] ?? [] as $type) {
            if ($type['missing'] !== [] && $this->onHeader($type['decl'], $line, $endLine)) {
                array_push($actions, ...$this->implement($type['decl'], $type['symbol'], $type['missing'], $diagnostics));
            }
        }
        foreach ($diagnostics as $diagnostic) {
            $code = $diagnostic['code'] ?? null;
            if (in_array($code, ['SP0246', 'SP0103'], true) && is_string($diagnostic['message'] ?? null) && preg_match("/'([A-Za-z_]\\w*)'/", $diagnostic['message'], $m) === 1) {
                array_push($actions, ...$this->addUsing($m[1], $diagnostic));
            } elseif (in_array($code, ['SP0305', 'SP0308'], true) && ($written = $this->writtenType($diagnostic)) !== null) {
                // IEnumerable without System.Collections finds only IEnumerable<T>: the type of that name and arity
                // is in a namespace the file does not import, as Visual Studio offers it.
                array_push($actions, ...$this->addUsing($written[0], $diagnostic, $written[1]));
            }
        }

        return $actions;
    }

    /**
     * The members that the class whose body has line $line (1-based) can override, as code to insert there ("override |"):
     * virtual and abstract members of its base classes it does not override yet, and object's ToString, Equals and
     * GetHashCode.
     *
     * @return list<array{label: string, detail: string, code: string}>
     */
    public function overrides(int $line, string $indent): array
    {
        $found = null;
        foreach ($this->model->types[$this->file->path] ?? [] as $type) {
            [$open, $close] = $this->body($type['decl']);
            if ($open !== null && $close !== null && $open->line < $line && $close->line >= $line && ($found === null || $open->line > $found[1])) {
                $found = [$type, $open->line];
            }
        }
        if ($found === null || $found[0]['symbol']->isInterface()) {
            return [];
        }
        [$type] = $found;
        $symbol = $type['symbol'];
        $text = $this->typeText($type['decl'], $symbol);
        $unit = $this->indentUnit();
        $taken = [];
        foreach ($symbol->members as $member) {
            $taken[strtolower($member->name)] = true;
        }
        $items = [];
        $symbols = $this->model->symbols;
        if ($symbols === null) {
            return [];
        }
        for ($base = $symbol->baseClass !== null ? $symbols->find($symbol->baseClass) : null; $base !== null; $base = $base->baseClass !== null ? $symbols->find($base->baseClass) : null) {
            $subst = $this->supertypeSubst($symbol, $base);
            foreach ($base->members as $member) {
                $key = strtolower($member->name);
                if (isset($taken[$key]) || $member->isStatic || !in_array($member->kind, ['method', 'property'], true) || !($member->isVirtual || $member->isAbstract || $member->isOverride) || $member->visibility === 'private') {
                    $taken[$key] = true;
                    continue;
                }
                $taken[$key] = true;
                $items[] = $this->overrideOf($member, $subst, $text, $indent, $unit);
            }
        }
        foreach ([['ToString', 'string', '', 'ToString()'], ['Equals', 'bool', 'object? obj', 'Equals(obj)'], ['GetHashCode', 'int', '', 'GetHashCode()']] as [$name, $returns, $params, $call]) {
            if (!isset($taken[strtolower($name)])) {
                $items[] = [
                    'label' => "$name(" . ($params === '' ? '' : 'object? obj') . ')',
                    'detail' => "$returns object.$name($params)",
                    'code' => "public override $returns $name($params)\n$indent{\n$indent{$unit}return base.$call;\n$indent}",
                ];
            }
        }

        return $items;
    }

    /**
     * @param array<string, Type> $subst
     * @return array{label: string, detail: string, code: string}
     */
    private function overrideOf(MemberSymbol $member, array $subst, TypeText $text, string $indent, string $unit): array
    {
        $access = match (true) {
            $member->visibility === 'protected' && $member->isInternal => 'protected internal',
            $member->visibility === 'protected' => 'protected',
            $member->isInternal => 'internal',
            default => 'public',
        };
        $type = $text->of($member->type->substitute($subst));
        $name = $member->csharpName ?? $member->name;
        if ($member->kind === 'property') {
            $get = $member->isAbstract ? 'throw new NotImplementedException()' : "base.$name";
            $code = $member->setter === null
                ? "$access override $type $name => $get;"
                : "$access override $type $name\n$indent{\n$indent{$unit}get => $get;\n$indent{$unit}" . ($member->setter === 'init' ? 'init' : 'set') . ' => ' . ($member->isAbstract ? 'throw new NotImplementedException()' : "base.$name = value") . ";\n$indent}";

            return ['label' => $name, 'detail' => "$type {$member->owner->shortName()}.$name", 'code' => $code];
        }
        $params = implode(', ', array_map(static fn(ParameterSymbol $p): string => ($p->modifier !== null ? $p->modifier . ' ' : '') . $text->of($p->type->substitute($subst)) . ' ' . $p->name, $member->params));
        $arguments = implode(', ', array_map(static fn(ParameterSymbol $p): string => (in_array($p->modifier, ['ref', 'out'], true) ? $p->modifier . ' ' : '') . $p->name, $member->params));
        $typeParams = $member->typeParams !== [] ? '<' . implode(', ', $member->typeParams) . '>' : '';
        $body = match (true) {
            $member->isAbstract => 'throw new NotImplementedException();',
            $type === 'void' => "base.$name$typeParams($arguments);",
            default => "return base.$name$typeParams($arguments);",
        };

        return [
            'label' => "$name($params)",
            'detail' => "$type {$member->owner->shortName()}.$name($params)",
            'code' => "$access override $type $name$typeParams($params)\n$indent{\n$indent$unit$body\n$indent}",
        ];
    }

    /** @return array<string, Type> the type arguments $symbol gives $base's type parameters */
    private function supertypeSubst(TypeSymbol $symbol, TypeSymbol $base): array
    {
        $arguments = $this->model->symbols?->supertypeArgs($symbol, array_map(static fn(string $p): Type => Type::typeParam($p), $symbol->typeParams), $base->fqn) ?? [];
        $subst = [];
        foreach ($base->typeParams as $i => $param) {
            $subst[$param] = $arguments[$i] ?? Type::mixed();
        }

        return $subst;
    }

    /** Whether the lines are those of the declaration's header: from its modifiers to the "{" of its body. */
    private function onHeader(TypeDecl $decl, int $line, int $endLine): bool
    {
        [$open] = $this->body($decl);

        return $endLine >= $decl->line && $line <= ($open !== null ? $open->line : $decl->line);
    }

    /**
     * @param list<Missing> $missing
     * @param list<array<string, mixed>> $diagnostics
     * @return list<array<string, mixed>>
     */
    private function implement(TypeDecl $decl, TypeSymbol $symbol, array $missing, array $diagnostics): array
    {
        // By what they come from: each interface, each abstract base class.
        $groups = [];
        $text = $this->typeText($decl, $symbol);
        foreach ($missing as $item) {
            [$key, $title] = $this->groupOf($item, $symbol, $text);
            $groups[$key]['title'] ??= $title;
            $groups[$key]['items'][] = $item;
        }
        $related = array_values(array_filter($diagnostics, static fn(array $d): bool => in_array($d['code'] ?? null, ['SP0535', 'SP0534'], true)));
        $actions = [];
        foreach ($groups as $group) {
            $actions[] = $this->action($group['title'], $decl, $symbol, $group['items'], $related, preferred: count($groups) === 1);
        }
        if (count($groups) > 1) {
            $actions[] = $this->action('Implement all missing members', $decl, $symbol, $missing, $related, preferred: true);
        }

        return $actions;
    }

    /**
     * The interface the class names that a missing member belongs to, so that "class C : IDictionary<string, int>" has
     * one action for the members of IDictionary<K, V>, ICollection<KeyValuePair<K, V>>, IEnumerable<T> and IEnumerable;
     * or the abstract class.
     *
     * @param Missing $item
     * @return array{0: string, 1: string} the group's key and the action's title
     */
    private function groupOf(array $item, TypeSymbol $symbol, TypeText $text): array
    {
        $symbols = $this->model->symbols;
        if ($item['abstract'] || $symbols === null) {
            $owner = $item['interface'] ?? $item['member']?->owner;
            $name = $owner === null ? '?' : $text->of(Type::class($owner->fqn, array_map(static fn(string $p): Type => $item['subst'][$p] ?? Type::typeParam($p), $owner->typeParams)));

            return $item['abstract'] ? ["abstract $name", "Implement abstract class '$name'"] : [$name, "Implement interface '$name'"];
        }
        $sequence = $item['sequence'];
        if ($sequence !== null) {
            foreach ($symbol->sequences as $declared) {
                if ($declared->describe() === $sequence->describe() || ($declared->isNonGeneric() === $sequence->isNonGeneric() && $declared->isCollection($sequence->collectionInterface()) && $declared->element()->equals($sequence->element()))) {
                    $name = $text->of($declared);

                    return [$name, "Implement interface '$name'"];
                }
            }
        }
        $owner = $item['interface'] ?? $item['member']?->owner;
        foreach ($symbol->interfaces as $fqn) {
            $declared = $symbols->find($fqn);
            if ($declared === null || !$declared->isInterface() || in_array($fqn, ['IteratorAggregate', 'Countable', 'ArrayAccess', 'Traversable'], true)) {
                continue;
            }
            // (IDictionary<K, V> is an ICollection<KeyValuePair<K, V>>: its sequence members are its own.)
            $covers = $owner !== null
                ? strcasecmp($fqn, $owner->fqn) === 0 || $symbols->isSubtypeOf($fqn, $owner->fqn)
                : $sequence !== null && array_filter([$declared, ...$symbols->interfacesOf($declared)], static fn(TypeSymbol $i): bool => $i->collections !== []) !== [];
            if ($covers) {
                $name = $text->of($this->written($symbol, $declared));

                return [$name, "Implement interface '$name'"];
            }
        }
        $name = $sequence !== null ? $text->of($sequence) : ($owner === null ? '?' : $text->of($this->written($symbol, $owner)));

        return [$name, "Implement interface '$name'"];
    }

    /** An interface of the class with the type arguments the class gives it: IComparable<Bag>, or IComparable without any. */
    private function written(TypeSymbol $symbol, TypeSymbol $interface): Type
    {
        $arguments = $this->model->symbols?->supertypeArgs($symbol, array_map(static fn(string $p): Type => Type::typeParam($p), $symbol->typeParams), $interface->fqn) ?? [];

        return Type::class($interface->fqn, count($arguments) === count($interface->typeParams) ? $arguments : []);
    }

    /**
     * @param list<Missing> $items
     * @param list<array<string, mixed>> $related
     * @return array<string, mixed>
     */
    private function action(string $title, TypeDecl $decl, TypeSymbol $symbol, array $items, array $related, bool $preferred): array
    {
        $text = $this->typeText($decl, $symbol);
        [$open, $close, $semicolon] = $this->body($decl);
        $indent = $this->indentOf($decl->line);
        $unit = $this->indentUnit();
        // The members, set apart by empty lines.
        $code = implode("\n\n", $this->stubs($items, $text, $indent . $unit, $unit)) . "\n";
        $edits = [];
        if ($semicolon !== null) {
            // record Point(int X, int Y);  =>  a body
            $edits[] = self::edit($semicolon->line, $semicolon->column, $semicolon->line, $semicolon->column + 1, "\n$indent{\n$code$indent}");
        } elseif ($open !== null && $close !== null) {
            $between = substr($this->file->text, $open->offset + 1, $close->offset - $open->offset - 1);
            if (trim($between) === '') {
                $edits[] = self::edit($open->line, $open->column + 1, $close->line, $close->column + 1, "\n$code$indent}");
            } elseif ($this->onlyWhitespaceBefore($close)) {
                // At the start of the line of the closing brace, after an empty line.
                $edits[] = self::edit($close->line, 1, $close->line, 1, "\n$code");
            } else {
                // { int x; }  =>  the brace on a line of its own
                $before = mb_substr($this->file->line($close->line), 0, $close->column - 1);
                $from = mb_strlen(rtrim($before)) + 1;
                $edits[] = self::edit($close->line, $from, $close->line, $close->column, "\n$code$indent");
            }
        }
        array_push($edits, ...$this->usingEdits(array_keys($text->needed)));

        $action = [
            'title' => $title,
            'kind' => 'quickfix',
            'edit' => ['changes' => [Workspace::pathToUri($this->file->path) => $edits]],
        ];
        if ($related !== []) {
            $action['diagnostics'] = $related;
        }
        if ($preferred) {
            $action['isPreferred'] = true;
        }

        return $action;
    }

    /**
     * The members' code, each a block of lines without the last newline.
     *
     * @param list<Missing> $items
     * @return list<string>
     */
    private function stubs(array $items, TypeText $text, string $indent, string $unit): array
    {
        $stubs = [];
        $seen = [];
        $indexers = [];
        // ISet<T>.Add gives a bool, ICollection<T>.Add nothing: the latter is implemented explicitly, as C# needs.
        $adds = array_filter($items, static fn(array $i): bool => $i['member'] !== null && $i['sequence'] === null && $i['required'] === null && strcasecmp($i['member']->name, 'Add') === 0 && count($i['member']->params) === 1);
        foreach ($items as $item) {
            $member = $item['member'];
            // An indexer: of a class of the program (get_Item, set_Item) or of IDictionary<K, V> (offsetGet, offsetSet).
            $accessor = $member !== null && in_array($member->name, ['get_Item', 'set_Item'], true) ? $member->name : (in_array($item['required'], ['get_Item', 'set_Item'], true) && $member !== null ? $item['required'] : null);
            if ($accessor !== null) {
                $indexers[$accessor] = $item;
                continue;
            }
            if ($item['required'] === 'Add' && $item['sequence'] !== null && !$item['sequence']->isNonGeneric() && $adds !== []) {
                $item['required'] = 'ICollection.Add';
            }
            $code = $item['sequence'] !== null || $member === null
                ? $this->required($item, $text, $indent, $unit)
                : $this->memberStub($member, $item, $text, $indent, $unit);
            if ($code !== null && !isset($seen[$code])) {
                $seen[$code] = true;
                $stubs[] = $code;
            }
        }
        if ($indexers !== []) {
            $stubs[] = $this->indexer($indexers, $text, $indent);
        }

        return $stubs;
    }

    /** @param Missing $item */
    private function memberStub(MemberSymbol $member, array $item, TypeText $text, string $indent, string $unit): string
    {
        $subst = $item['subst'];
        $modifiers = $item['abstract']
            ? ($member->visibility === 'protected' ? 'protected' : 'public') . ' override'
            : 'public' . ($member->isStatic ? ' static' : '');
        $type = $text->of($this->stubType($member->type, $subst));
        $name = $member->csharpName ?? $member->name;
        $signature = $this->runtimeSignature($member, $subst, $text);
        if ($signature !== null) {
            return "{$indent}public $signature\n$indent{\n$indent$unit" . self::NOT_IMPLEMENTED . "\n$indent}";
        }
        if ($member->isEvent) {
            // As the interface names its type (EventHandler<T>, which is a delegate type to the compiler).
            return "{$indent}public event " . ($this->declaredType($member, $subst, $text) ?? $type) . " $name;";
        }
        if ($member->kind === 'property') {
            $accessors = match ($member->setter) {
                null => '{ get; }',
                'init' => '{ get; init; }',
                default => '{ get; set; }',
            };

            return "$indent$modifiers $type $name $accessors";
        }
        $typeParams = $member->typeParams !== [] ? '<' . implode(', ', $member->typeParams) . '>' : '';
        // IEqualityComparer's Equals(object? x, object? y) hides the static object.Equals(object?, object?): "new", as
        // Visual Studio writes it (C# warns CS0108 without it).
        if ($name === 'Equals' && !$item['abstract'] && count($member->params) === 2 && array_filter($member->params, static fn(ParameterSymbol $p): bool => !$p->type->substitute($subst)->isObject()) === []) {
            $modifiers .= ' new';
        }
        $params = implode(', ', array_map(
            fn(ParameterSymbol $p): string => ($p->modifier !== null ? $p->modifier . ' ' : '') . $text->of($this->stubType($p->type, $subst)) . ' ' . $p->name,
            $member->params,
        ));

        return "$indent$modifiers $type $name$typeParams($params)\n$indent{\n$indent$unit" . self::NOT_IMPLEMENTED . "\n$indent}";
    }

    /**
     * A type of an interface member with the class's type arguments put in: the T? of an unconstrained T is a T when T
     * is a value type (Compare(int x, int y) of an IComparer<int>), as Type::substitute() does.
     *
     * @param array<string, Type> $subst
     */
    private function stubType(Type $type, array $subst): Type
    {
        return $type->substitute($subst);
    }

    /**
     * Members of runtime interfaces whose C# signature PHP does not state: ValueTask results (PHP code has Tasks), the
     * CancellationToken of GetAsyncEnumerator.
     *
     * @param array<string, Type> $subst
     */
    private function runtimeSignature(MemberSymbol $member, array $subst, TypeText $text): ?string
    {
        $runtime = \SharpPhp\Semantics\Names::RUNTIME_NAMESPACE . '\\System\\';
        $of = fn(string $interface): bool => $this->model->symbols?->isSubtypeOf($member->owner->fqn, $runtime . $interface) ?? false;

        return match (true) {
            strcasecmp($member->name, 'DisposeAsync') === 0 && $of('IAsyncDisposable') => 'ValueTask DisposeAsync()',
            strcasecmp($member->name, 'MoveNextAsync') === 0 && $of('Collections\\Generic\\IAsyncEnumerator') => 'ValueTask<bool> MoveNextAsync()',
            strcasecmp($member->name, 'GetAsyncEnumerator') === 0 && $of('Collections\\Generic\\IAsyncEnumerable') => $text->of(Type::class($runtime . 'Collections\\Generic\\IAsyncEnumerator', [$subst['T'] ?? Type::mixed()]))
                . ' GetAsyncEnumerator(' . $text->of(Type::class($runtime . 'Threading\\CancellationToken')) . ' cancellationToken = default)',
            default => null,
        };
    }

    /**
     * The type of an event as its declaration writes it, with the type arguments put in.
     *
     * @param array<string, Type> $subst
     */
    private function declaredType(MemberSymbol $member, array $subst, TypeText $text): ?string
    {
        [$path, $line] = $member->location ?? [null, 0];
        $source = $path !== null ? ($this->model->units[$path] ?? null)?->file->line($line) : null;
        if ($source === null || preg_match('/\bevent\s+(.+?)\s+' . preg_quote($member->name, '/') . '\s*[;{]/', $source, $m) !== 1) {
            return null;
        }
        $type = $m[1];
        foreach ($subst as $param => $argument) {
            $type = (string) preg_replace('/\b' . preg_quote($param, '/') . '\b/', $text->of($argument), $type);
        }

        return $type;
    }

    /**
     * T? of the interface's T, as C# writes it for the type argument: Bag? of a class, int of a number.
     *
     * @param Missing $item
     */
    private function maybeNull(array $item, TypeText $text): string
    {
        $argument = $item['subst']['T'] ?? null;

        return $text->of(Type::typeParam('T')->withNullable()->substitute(['T' => $argument instanceof Type ? $argument : Type::mixed()]));
    }

    /**
     * The members of the collection interfaces (System.Collections' non-generic ones too), CompareTo of IComparable<T>
     * (and of IComparable) and Equals of IEquatable<T>. An IEnumerable<T> implements IEnumerable.GetEnumerator(), and an
     * IEnumerator<T> IEnumerator.Current, explicitly: they give what the generic member does.
     *
     * @param Missing $item
     */
    private function required(array $item, TypeText $text, string $indent, string $unit): ?string
    {
        $sequence = $item['sequence'];
        $nonGeneric = $sequence !== null && $sequence->isNonGeneric();
        $element = $sequence !== null ? ($nonGeneric ? 'object?' : $text->of($sequence->element())) : $text->of($item['subst']['T'] ?? Type::mixed());
        $method = static fn(string $signature): string => "{$indent}public $signature\n$indent{\n$indent$unit" . self::NOT_IMPLEMENTED . "\n$indent}";
        $enumerator = $text->of(Type::class(Type::NONGENERIC_ENUMERATOR_CLASS));
        if ($nonGeneric) {
            return match ($item['required']) {
                'GetEnumerator' => $method("$enumerator GetEnumerator()"),
                'Count' => "{$indent}public int Count { get; }",
                'IsSynchronized' => "{$indent}public bool IsSynchronized { get; }",
                'SyncRoot' => "{$indent}public object SyncRoot { get; }",
                'IsFixedSize' => "{$indent}public bool IsFixedSize { get; }",
                'IsReadOnly' => "{$indent}public bool IsReadOnly { get; }",
                'CopyTo' => $method('void CopyTo(Array array, int index)'),
                'Add' => $method('int Add(object? value)'),
                'Clear' => $method('void Clear()'),
                'Contains' => $method('bool Contains(object? value)'),
                'IndexOf' => $method('int IndexOf(object? value)'),
                'Insert' => $method('void Insert(int index, object? value)'),
                'Remove' => $method('void Remove(object? value)'),
                'RemoveAt' => $method('void RemoveAt(int index)'),
                'get_Item' => "{$indent}public object? this[int index]\n$indent{\n$indent{$unit}get => throw new NotImplementedException();\n$indent{$unit}set => throw new NotImplementedException();\n$indent}",
                default => null,
            };
        }

        return match ($item['required']) {
            'GetEnumerator' => $method("IEnumerator<$element> GetEnumerator()"),
            'IEnumerable.GetEnumerator' => "$indent$enumerator {$text->of(Type::nonGeneric())}.GetEnumerator() => GetEnumerator();",
            'IEnumerator.Current' => "{$indent}object $enumerator.Current => Current;",
            'Count' => "{$indent}public int Count { get; }",
            'IsReadOnly' => "{$indent}public bool IsReadOnly { get; }",
            'Add' => $method("void Add($element item)"),
            'ICollection.Add' => "{$indent}void ICollection<$element>.Add($element item)\n$indent{\n$indent$unit" . self::NOT_IMPLEMENTED . "\n$indent}",
            'Clear' => $method('void Clear()'),
            'Contains' => $method("bool Contains($element item)"),
            'CopyTo' => $method("void CopyTo({$element}[] array, int arrayIndex)"),
            'Remove' => $method("bool Remove($element item)"),
            'IndexOf' => $method("int IndexOf($element item)"),
            'Insert' => $method("void Insert(int index, $element item)"),
            'RemoveAt' => $method('void RemoveAt(int index)'),
            'get_Item' => "{$indent}public $element this[int index]\n$indent{\n$indent{$unit}get => throw new NotImplementedException();" . ($this->hasSetter($item) ? "\n$indent{$unit}set => throw new NotImplementedException();" : '') . "\n$indent}",
            'set_Item' => null, // with get_Item
            // CompareTo(T? other), Equals(T? other): T? is T itself for a struct, an enum or a number (IComparable<int>
            // has CompareTo(int other)). The non-generic IComparable: CompareTo(object? obj).
            'CompareTo' => $method(isset($item['subst']['T']) ? "int CompareTo({$this->maybeNull($item, $text)} other)" : 'int CompareTo(object? obj)'),
            'Equals' => $method("bool Equals({$this->maybeNull($item, $text)} other)"),
            default => null,
        };
    }

    /** @param Missing $item */
    private function hasSetter(array $item): bool
    {
        $sequence = $item['sequence'];

        return $sequence !== null && in_array($sequence->collectionInterface(), ['IList'], true);
    }

    /** @param array<string, Missing> $accessors get_Item and set_Item of an interface's indexer */
    private function indexer(array $accessors, TypeText $text, string $indent): string
    {
        $get = $accessors['get_Item'] ?? null;
        $set = $accessors['set_Item'] ?? null;
        $any = $get ?? $set ?? throw new \LogicException('An indexer has an accessor');
        $member = $any['member'];
        assert($member instanceof MemberSymbol);
        $subst = $any['subst'];
        $params = $get !== null ? $member->params : array_slice($member->params, 0, -1);
        $value = end($member->params);
        $type = $get !== null ? $member->type : ($value !== false ? $value->type : Type::mixed());
        $list = implode(', ', array_map(fn(ParameterSymbol $p): string => $text->of($this->stubType($p->type, $subst)) . ' ' . ($p->name === 'offset' ? 'key' : $p->name), $params));
        $unit = $this->indentUnit();
        $lines = ["{$indent}public {$text->of($type->substitute($subst))} this[$list]", "$indent{"];
        if ($get !== null) {
            $lines[] = "$indent{$unit}get => " . self::NOT_IMPLEMENTED;
        }
        if ($set !== null) {
            $lines[] = "$indent{$unit}set => " . self::NOT_IMPLEMENTED;
        }
        $lines[] = "$indent}";

        return implode("\n", $lines);
    }

    /**
     * using X; for a name that a namespace not imported has.
     *
     * @param array<string, mixed> $diagnostic
     * @return list<array<string, mixed>>
     */
    private function addUsing(string $name, array $diagnostic, ?int $arity = null): array
    {
        $candidates = [];
        foreach (self::runtimeTypes()[$name] ?? [] as [$namespace, $class]) {
            $candidates[] = [$namespace, $this->model->symbols?->find($class)?->typeParams];
        }
        if (in_array($name, TypeResolver::NON_GENERIC_SEQUENCES, true)) {
            $candidates[] = ['System.Collections', []];
        }
        foreach ($this->model->types as $types) {
            foreach ($types as $type) {
                if ($type['symbol']->shortName() === $name && $type['symbol']->container === null) {
                    $candidates[] = [$type['symbol']->csharpNamespace(), $type['symbol']->typeParams];
                }
            }
        }
        $namespaces = [];
        foreach ($candidates as [$namespace, $typeParams]) {
            if ($arity === null || $typeParams === null || count($typeParams) === $arity) {
                $namespaces[] = $namespace;
            }
        }
        $namespaces = array_values(array_unique($namespaces));
        $actions = [];
        $have = $this->usingsOf($this->model->units[$this->file->path] ?? null);
        foreach ($namespaces as $namespace) {
            if ($namespace === '' || in_array($namespace, $have, true)) {
                continue;
            }
            $actions[] = [
                'title' => "using $namespace;",
                'kind' => 'quickfix',
                'diagnostics' => [$diagnostic],
                'isPreferred' => count($namespaces) === 1,
                'edit' => ['changes' => [Workspace::pathToUri($this->file->path) => $this->usingEdits([$namespace])]],
            ];
        }

        return $actions;
    }

    /**
     * The simple name a diagnostic marks and the number of type arguments written after it: ['IEnumerable', 0],
     * ['Dictionary', 2] for Dictionary<int, List<T>>; null for a qualified name (a using does not change it).
     *
     * @param array<string, mixed> $diagnostic
     * @return array{0: string, 1: int}|null
     */
    private function writtenType(array $diagnostic): ?array
    {
        $range = $diagnostic['range'] ?? null;
        $start = is_array($range) ? $range['start'] ?? null : null;
        if (!is_array($start) || !is_int($start['line'] ?? null) || !is_int($start['character'] ?? null)) {
            return null;
        }
        $lines = preg_split('/\R/', $this->file->text) ?: [];
        $text = substr(implode("\n", array_slice($lines, $start['line'])), $start['character']);
        if (preg_match('/^([A-Za-z_]\w*)(?![\w.])(\s*<)?/', $text, $m) !== 1) {
            return null;
        }
        if (!isset($m[2])) {
            return [$m[1], 0];
        }
        [$depth, $count] = [0, 1];
        for ($i = strlen($m[0]) - 1, $n = strlen($text); $i < $n; $i++) {
            if ($text[$i] === '<') {
                $depth++;
            } elseif ($text[$i] === '>' && --$depth === 0) {
                break;
            } elseif ($text[$i] === ',' && $depth === 1) {
                $count++;
            }
        }

        return [$m[1], $count];
    }

    /**
     * Edits that add using directives, after the last one of the file (after a file-scoped namespace too:
     * "namespace App; using System;"), or at its top.
     *
     * @param list<string> $namespaces
     * @return list<array<string, mixed>>
     */
    private function usingEdits(array $namespaces): array
    {
        if ($namespaces === []) {
            return [];
        }
        sort($namespaces);
        $lines = implode('', array_map(static fn(string $ns): string => "using $ns;\n", $namespaces));
        $last = 0;
        foreach (preg_split('/\R/', $this->file->text) ?: [] as $i => $text) {
            if (preg_match('/^\s*using\s+(?!static\b)[\w.]+\s*;/', $text) === 1) {
                $last = $i + 1;
            } elseif (preg_match('/^\s*(class|public|internal|static|abstract|sealed|record|struct|interface|enum)\b/', $text) === 1) {
                break;
            }
        }

        return [self::edit($last + 1, 1, $last + 1, 1, $last === 0 ? $lines . "\n" : $lines)];
    }

    /** @return list<string> the namespaces the file imports */
    private function usingsOf(?CompilationUnit $unit): array
    {
        if ($unit === null) {
            return [];
        }
        $usings = array_map(static fn($u): string => $u->name, $unit->usings);
        foreach ($unit->namespaces as $ns) {
            foreach ($ns->usings as $u) {
                $usings[] = $u->name;
            }
        }

        return $usings;
    }

    private function typeText(TypeDecl $decl, TypeSymbol $symbol): TypeText
    {
        $namespace = $symbol->csharpNamespace();
        $parts = $namespace === '' ? [] : explode('.', $namespace);
        $enclosing = [];
        for ($length = count($parts); $length > 0; $length--) {
            $enclosing[] = implode('.', array_slice($parts, 0, $length));
        }

        return new TypeText($this->model->symbols, [
            ...$enclosing,
            ...$this->usingsOf($this->model->units[$this->file->path] ?? null),
            ...ResolutionContext::IMPLICIT_USINGS,
            ...ResolutionContext::FALLBACK_USINGS,
        ]);
    }

    /**
     * The braces of a type's body, or the ";" that ends a declaration without one.
     *
     * @return array{0: ?Token, 1: ?Token, 2: ?Token}
     */
    private function body(TypeDecl $decl): array
    {
        $tokens = $this->tokens ??= self::tokensOf($this->file);
        $parens = 0;
        $open = null;
        foreach ($tokens as $i => $token) {
            if ($token->line < $decl->line || ($token->line === $decl->line && $token->column < $decl->column)) {
                continue;
            }
            if ($token->type !== TokenType::Punct) {
                continue;
            }
            if ($open === null) {
                $value = $token->value;
                if ($value === '(') {
                    $parens++;
                } elseif ($value === ')') {
                    $parens--;
                } elseif ($parens === 0 && $value === ';') {
                    return [null, null, $token];
                } elseif ($parens === 0 && $value === '{') {
                    $open = $i;
                }
                continue;
            }
            break;
        }
        if ($open === null) {
            return [null, null, null];
        }
        $depth = 0;
        for ($i = $open; $i < count($tokens); $i++) {
            if ($tokens[$i]->type !== TokenType::Punct) {
                continue;
            }
            $depth += match ($tokens[$i]->value) {
                '{' => 1,
                '}' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return [$tokens[$open], $tokens[$i], null];
            }
        }

        return [$tokens[$open], null, null];
    }

    /** @return list<Token> */
    private static function tokensOf(SourceFile $file): array
    {
        try {
            return Lexer::tokenize($file);
        } catch (\Throwable) {
            return [];
        }
    }

    private function onlyWhitespaceBefore(Token $token): bool
    {
        return trim(mb_substr($this->file->line($token->line), 0, $token->column - 1)) === '';
    }

    private function indentOf(int $line): string
    {
        return preg_match('/^[ \t]*/', $this->file->line($line), $m) === 1 ? $m[0] : '';
    }

    /** Four spaces, or what the file indents with. */
    private function indentUnit(): string
    {
        return preg_match('/^\t+\S/m', $this->file->text) === 1 && preg_match('/^ {2,}\S/m', $this->file->text) !== 1 ? "\t" : '    ';
    }

    /**
     * Short name => the namespaces and PHP classes of the runtime library's types of that name (StringBuilder =>
     * [System.Text, SharpPhp\Runtime\System\Text\StringBuilder]).
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private static function runtimeTypes(): array
    {
        if (self::$runtimeTypes !== null) {
            return self::$runtimeTypes;
        }
        $root = dirname(__DIR__) . '/Runtime/System';
        $types = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr(str_replace('\\', '/', $file->getPath()), strlen(str_replace('\\', '/', $root)));
            $namespace = 'System' . str_replace('/', '.', $relative);
            $class = Names::RUNTIME_NAMESPACE . '\\' . str_replace('.', '\\', $namespace) . '\\' . $file->getBasename('.php');
            $types[rtrim($file->getBasename('.php'), '_')][] = [$namespace, $class];
        }

        return self::$runtimeTypes = $types;
    }

    /** @return array<string, mixed> an LSP TextEdit, from 1-based positions */
    private static function edit(int $line, int $column, int $endLine, int $endColumn, string $text): array
    {
        return [
            'range' => ['start' => ['line' => $line - 1, 'character' => $column - 1], 'end' => ['line' => $endLine - 1, 'character' => $endColumn - 1]],
            'newText' => $text,
        ];
    }
}
