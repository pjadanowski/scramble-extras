<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer\Services\FileNameResolver;
use Illuminate\Database\Eloquent\Model;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeVisitorAbstract;
use ReflectionClass;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedInclude;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * AST visitor that collects spatie/laravel-query-builder configuration from a
 * controller method body: the model passed to `QueryBuilder::for()`, plus the
 * allowed filters/sorts/includes/fields, `defaultSort`, and `jsonPaginate`.
 *
 * Doc-comment attributes (`@example`, `@format`, free-text description) on an
 * individual filter entry are picked up and attached to that filter.
 *
 * One visitor can walk several methods (see QueryBuilderOperationExtension):
 * it collects the methods worth following next - `$this->x()` /
 * `self::x()` / `static::x()` calls and the code of QueryBuilder subclasses
 * the method instantiates - in $pendingMethods.
 *
 * A list can be written inline, or come from a local variable (`$filters =
 * [...]`, `$filters[] = ...`), a class constant, a spread or array_merge().
 */
class QueryBuilderUsageVisitor extends NodeVisitorAbstract
{
    public bool $found = false;

    public bool $jsonPaginate = false;

    public ?string $modelClass = null;

    public ?string $defaultSort = null;

    /** @var array<int, array{name: string, kind: string, column?: string, default?: string, description?: string, example?: mixed, format?: string}> */
    public array $filters = [];

    /** @var array<int, string> */
    public array $sorts = [];

    /** @var array<int, string> */
    public array $includes = [];

    /** @var array<int, string> */
    public array $fields = [];

    /**
     * Every include as declared, with how it was declared - the query
     * builder expands a string and AllowedInclude::relationship() into more
     * includes (see QueryBuilderOperationExtension::expandIncludes()).
     *
     * @var array<int, array{name: string, kind: 'string'|'relationship'|'builder'}>
     */
    public array $includeEntries = [];

    /**
     * Methods to walk next, as [class, method].
     *
     * @var array<int, array{0: class-string, 1: string}>
     */
    public array $pendingMethods = [];

    /** The class whose method is being walked. */
    protected ?string $currentClass = null;

    /**
     * Local variable => its last assigned value, and the variables as they
     * were before that assignment (which is what the value refers to, so
     * `$a = [...$a, 'x']` resolves instead of recursing).
     *
     * @var array<string, array{0: Node\Expr, 1: array<string, mixed>}>
     */
    protected array $variables = [];

    public function __construct(protected ?FileNameResolver $nameResolver) {}

    /**
     * Walk a method of $class next: names resolve against that class's file.
     */
    public function enterClass(?string $class, ?FileNameResolver $nameResolver): void
    {
        $this->currentClass = $class;
        $this->nameResolver = $nameResolver;
    }

    public function beforeTraverse(array $nodes)
    {
        $this->variables = [];

        return null;
    }

    public function enterNode(Node $node)
    {
        if ($node instanceof Assign) {
            $this->rememberVariable($node);
        }

        if ($node instanceof StaticCall && $this->isQueryBuilderFor($node)) {
            $this->found = true;
            $this->modelClass ??= $this->extractModelClass($this->argument($node, 0, 'subject'));
        }

        if ($node instanceof StaticCall || $node instanceof New_) {
            $this->collectFollowUp($node);
        }

        if ($node instanceof MethodCall && $node->var instanceof Variable && $node->var->name === 'this'
            && $node->name instanceof Identifier && $this->currentClass !== null) {
            $this->pendingMethods[] = [$this->currentClass, $node->name->name];
        }

        if (! $node instanceof MethodCall) {
            return null;
        }

        $methodName = $node->name instanceof Identifier ? $node->name->name : null;
        if ($methodName === null) {
            return null;
        }

        switch ($methodName) {
            case 'allowedFilters':
                $this->addFilters($node);
                break;
            case 'allowedSorts':
                $this->addSorts($node);
                break;
            case 'allowedIncludes':
                $this->addIncludes($node);
                break;
            case 'allowedFields':
                $this->addFields($node);
                break;
            case 'defaultSort':
            case 'defaultSorts':
                $this->defaultSort = $this->defaultSortValue($node) ?? $this->defaultSort;
                break;
            case 'jsonPaginate':
                $this->jsonPaginate = true;
                break;
        }

        return null;
    }

    /**
     * `self::x()` / `static::x()` / `new static` continue in the current
     * class; `new SomeQuery` / `SomeQuery::make()` on a QueryBuilder subclass mean that
     * subclass configures the query, so its constructor / that method are
     * walked. `parent::__construct(User::query())` in such a subclass names
     * the model.
     */
    protected function collectFollowUp(StaticCall|New_ $node): void
    {
        $method = $node instanceof New_
            ? '__construct'
            : ($node->name instanceof Identifier ? $node->name->name : null);

        if ($method === null || ! $node->class instanceof Node\Name) {
            return;
        }

        $keyword = strtolower($node->class->toString());

        if (in_array($keyword, ['self', 'static'], true)) {
            if ($this->currentClass !== null) {
                $this->pendingMethods[] = [$this->currentClass, $method];
            }

            return;
        }

        if ($keyword === 'parent') {
            if ($method === '__construct' && $this->currentClass !== null && is_a($this->currentClass, QueryBuilder::class, true)) {
                $this->found = true;
                $this->modelClass ??= $this->extractModelClass($this->argument($node, 0, 'subject'));
            }

            return;
        }

        $class = $this->resolveClassName($node->class);

        if ($method !== 'for') {
            $this->followQueryBuilder($class, $method);
        }
    }

    /**
     * Walk $method next if $class is a QueryBuilder subclass.
     */
    public function followQueryBuilder(string $class, string $method): void
    {
        if (class_exists($class) && is_subclass_of($class, QueryBuilder::class)) {
            $this->found = true;
            $this->pendingMethods[] = [$class, $method];
        }
    }

    protected function isQueryBuilderFor(StaticCall $node): bool
    {
        $method = $node->name instanceof Identifier ? $node->name->name : null;
        if ($method !== 'for') {
            return false;
        }

        return $this->isClass($node->class, QueryBuilder::class, 'QueryBuilder');
    }

    protected function addFilters(MethodCall $node): void
    {
        foreach ($this->listItems($node) as [$expr, $host, $scope]) {
            $entry = $this->buildFilterEntry($expr, $host, $scope);

            // The same filter can be allowed twice (in two branches of an
            // if), but a parameter can be documented only once.
            if ($entry !== null && ! in_array($entry['name'], array_column($this->filters, 'name'), true)) {
                $this->filters[] = $entry;
            }
        }
    }

    protected function addSorts(MethodCall $node): void
    {
        foreach ($this->listItems($node) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope)
                ?? $this->builderCall($expr, AllowedSort::class, 'AllowedSort', $scope)['name'] ?? null;

            if ($name !== null) {
                // The query builder ignores a leading "-" here.
                $this->sorts = $this->append($this->sorts, ltrim($name, '-'));
            }
        }
    }

    /**
     * Each include is also recorded in $includeEntries with how it was
     * declared.
     */
    protected function addIncludes(MethodCall $node): void
    {
        foreach ($this->listItems($node) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope);
            $kind = 'string';

            if ($name === null) {
                $builder = $this->builderCall($expr, AllowedInclude::class, 'AllowedInclude', $scope);
                $name = $builder['name'] ?? null;
                $kind = ($builder['method'] ?? null) === 'relationship' ? 'relationship' : 'builder';
            }

            if ($name !== null) {
                $this->includes = $this->append($this->includes, $name);
                $this->includeEntries[] = ['name' => $name, 'kind' => $kind];
            }
        }
    }

    protected function addFields(MethodCall $node): void
    {
        foreach ($this->listItems($node) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope);

            if ($name !== null) {
                $this->fields = $this->append($this->fields, $name);
            }
        }
    }

    /**
     * Every default sort, as the `sort` parameter would spell it: `-name,id`.
     */
    protected function defaultSortValue(MethodCall $node): ?string
    {
        $sorts = [];

        foreach ($this->listItems($node) as [$expr, , $scope]) {
            $name = $this->stringValue($expr, $scope);

            if ($name === null) {
                $name = $this->builderCall($expr, AllowedSort::class, 'AllowedSort', $scope)['name'] ?? null;

                if ($name !== null && $this->sortsDescending($expr)) {
                    $name = '-'.ltrim($name, '-');
                }
            }

            if ($name !== null) {
                $sorts[] = $name;
            }
        }

        return $sorts === [] ? null : implode(',', $sorts);
    }

    /**
     * Whether the chain has ->defaultDirection(SortDirection::Descending)
     * (DESCENDING in query builder 6).
     */
    protected function sortsDescending(Node $expr): bool
    {
        for (; $expr instanceof MethodCall; $expr = $expr->var) {
            $direction = $this->argument($expr, 0, 'defaultDirection');

            if ($expr->name instanceof Identifier && $expr->name->name === 'defaultDirection'
                && $direction instanceof ClassConstFetch && $direction->name instanceof Identifier) {
                return strtolower($direction->name->name) === 'descending';
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $list
     * @return array<int, string>
     */
    protected function append(array $list, string $value): array
    {
        return in_array($value, $list, true) ? $list : [...$list, $value];
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return array{name: string, kind: string, column?: string, default?: string, description?: string, example?: mixed, format?: string}|null
     */
    protected function buildFilterEntry(Node\Expr $expr, Node $hostForDoc, array $scope): ?array
    {
        $name = $this->stringValue($expr, $scope);
        if ($name !== null) {
            return $this->withDocAttributes(['name' => $name, 'kind' => 'partial'], $hostForDoc);
        }

        $builder = $this->builderCall($expr, AllowedFilter::class, 'AllowedFilter', $scope);
        if ($builder === null) {
            return null;
        }

        $entry = ['name' => $builder['name'], 'kind' => $builder['method']];

        // exact('name', 'internal_column'): the cast lives on the column.
        $column = $this->argument($builder['call'], 1, 'internalName');
        $column = $column === null ? null : $this->stringValue($column, $scope);
        if ($column !== null) {
            $entry['column'] = $column;
        }

        $default = $this->filterDefault($expr, $scope);
        if ($default !== null) {
            $entry['default'] = $default;
        }

        return $this->withDocAttributes($entry, $hostForDoc);
    }

    /**
     * The value given to ->default() in the chain, as the query string would
     * spell it.
     *
     * @param  array<string, mixed>  $scope
     */
    protected function filterDefault(Node\Expr $expr, array $scope): ?string
    {
        for (; $expr instanceof MethodCall; $expr = $expr->var) {
            if (! $expr->name instanceof Identifier || $expr->name->name !== 'default') {
                continue;
            }

            $value = $this->argument($expr, 0, 'value');
            if ($value === null) {
                return null;
            }

            [$value, $scope] = $this->resolve($value, $scope);

            if ($value instanceof ClassConstFetch) {
                $constant = $this->constantValue($value);
                $constant = $constant instanceof \BackedEnum ? $constant->value : $constant;

                return is_int($constant) || is_float($constant) ? (string) $constant : (is_string($constant) ? $constant : null);
            }

            if ($value instanceof Node\Expr\ConstFetch) {
                $name = $value->name->toLowerString();

                return in_array($name, ['true', 'false'], true) ? $name : null;
            }

            if ($value instanceof Node\Scalar\LNumber || $value instanceof Node\Scalar\DNumber) {
                return (string) $value->value;
            }

            return $this->stringValue($value, $scope);
        }

        return null;
    }

    /**
     * The `AllowedX::method('name', ...)` call an expression starts with,
     * whatever is chained on it (`->default(...)`, `->ignore(...)`).
     *
     * @param  array<string, mixed>  $scope
     * @return array{call: StaticCall, method: string, name: string}|null
     */
    protected function builderCall(Node $expr, string $builderClass, string $shortName, array $scope): ?array
    {
        $call = $this->chainRoot($expr);

        if (! $call instanceof StaticCall || ! $call->name instanceof Identifier || ! $this->isClass($call->class, $builderClass, $shortName)) {
            return null;
        }

        $method = $call->name->name;
        $argument = $this->argument($call, 0, 'name');

        $name = $argument !== null
            ? $this->stringValue($argument, $scope)
            : ($method === 'trashed' ? 'trashed' : null); // the only builder with a default name

        return $name === null ? null : ['call' => $call, 'method' => $method, 'name' => $name];
    }

    protected function argument(StaticCall|MethodCall|New_ $call, int $position, string $name): ?Node\Expr
    {
        foreach ($call->args as $index => $arg) {
            // `foo(...)` has a placeholder instead of arguments.
            if ($arg instanceof Arg && ($arg->name === null ? $index === $position : $arg->name->name === $name)) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * The entries passed to a variadic-or-array method like
     * allowedSorts('a', 'b') / allowedSorts(['a', 'b']), each with the node
     * that carries its doc comment and the variables it can refer to.
     *
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>
     */
    protected function listItems(MethodCall $node): array
    {
        $items = [];

        foreach ($node->args as $arg) {
            if ($arg instanceof Arg) {
                array_push($items, ...$this->expand($arg->value, $arg, $this->variables));
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>
     */
    protected function expand(Node\Expr $expr, Node $host, array $scope): array
    {
        [$expr, $scope] = $this->resolve($expr, $scope);
        $items = [];

        if ($expr instanceof Array_) {
            foreach ($expr->items as $item) {
                array_push($items, ...$this->expand($item->value, $item, $scope));
            }

            return $items;
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Node\Name && $expr->name->toLowerString() === 'array_merge') {
            foreach ($expr->args as $arg) {
                if ($arg instanceof Arg) {
                    array_push($items, ...$this->expand($arg->value, $arg, $scope));
                }
            }

            return $items;
        }

        return [[$expr, $host, $scope]];
    }

    protected function rememberVariable(Assign $node): void
    {
        $target = $node->var;
        $value = $node->expr;

        // $filters[] = 'x' adds to what the variable holds.
        if ($target instanceof ArrayDimFetch && $target->dim === null) {
            $target = $target->var;
            $value = new Array_([new ArrayItem($target, unpack: true), new ArrayItem($value, null, false, $node->getAttributes())]);
        }

        if ($target instanceof Variable && is_string($target->name)) {
            $this->variables[$target->name] = [$value, $this->variables];
        }
    }

    /**
     * Replaces a local variable or a class constant with its value.
     *
     * @param  array<string, mixed>  $scope
     * @return array{0: Node\Expr, 1: array<string, mixed>}
     */
    protected function resolve(Node\Expr $expr, array $scope): array
    {
        while ($expr instanceof Variable && is_string($expr->name) && isset($scope[$expr->name])) {
            [$expr, $scope] = $scope[$expr->name];
        }

        if ($expr instanceof ClassConstFetch) {
            $value = $this->constantValue($expr);

            if (is_string($value) || is_array($value)) {
                return [$this->literal($value), []];
            }
        }

        return [$expr, $scope];
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    protected function stringValue(Node\Expr $expr, array $scope): ?string
    {
        [$expr] = $this->resolve($expr, $scope);

        if ($expr instanceof String_) {
            return $expr->value;
        }

        // Column::Name->value
        if ($expr instanceof PropertyFetch && $expr->var instanceof ClassConstFetch
            && $expr->name instanceof Identifier && $expr->name->name === 'value') {
            $case = $this->constantValue($expr->var);

            return $case instanceof \BackedEnum ? (string) $case->value : null;
        }

        return null;
    }

    protected function constantValue(ClassConstFetch $node): mixed
    {
        if (! $node->class instanceof Node\Name || ! $node->name instanceof Identifier || $node->name->name === 'class') {
            return null;
        }

        $class = in_array($node->class->toLowerString(), ['self', 'static'], true)
            ? $this->currentClass
            : $this->resolveClassName($node->class);

        // A private constant is only visible on the class that declares it,
        // which can be a parent of the class being walked.
        for (; $class !== null && (class_exists($class) || interface_exists($class)); $class = get_parent_class($class) ?: null) {
            $reflection = new ReflectionClass($class);

            if ($reflection->hasConstant($node->name->name)) {
                return $reflection->getConstant($node->name->name);
            }
        }

        return null;
    }

    /**
     * The strings of a constant's value as AST, so they are read like
     * inline ones.
     *
     * @param  string|array<mixed>  $value
     */
    protected function literal(string|array $value): String_|Array_
    {
        if (is_string($value)) {
            return new String_($value);
        }

        $strings = array_filter($value, fn (mixed $item) => is_string($item) || is_array($item));

        return new Array_(array_map(fn (string|array $item) => new ArrayItem($this->literal($item)), array_values($strings)));
    }

    protected function chainRoot(?Node $expr): ?Node
    {
        while ($expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return $expr;
    }

    protected function isClass(Node $class, string $fqcn, string $shortName): bool
    {
        $resolved = $this->resolveClassName($class);

        return $resolved === $fqcn
            || $resolved === $shortName
            || ($resolved !== '' && class_exists($resolved) && is_a($resolved, $fqcn, true));
    }

    /**
     * @param  array{name: string, kind: string}  $entry
     * @return array{name: string, kind: string, description?: string, example?: mixed, format?: string}
     */
    protected function withDocAttributes(array $entry, Node $host): array
    {
        $doc = $host->getDocComment();
        if ($doc !== null) {
            $text = $doc->getText();
            foreach (['example', 'format'] as $tag) {
                $value = PhpDocTags::first($text, $tag);
                if ($value !== null) {
                    $entry[$tag] = $value;
                }
            }
            $description = $this->cleanDocText($text);
            if ($description !== '') {
                $entry['description'] = $description;
            }
        }

        return $entry;
    }

    /**
     * The model of `QueryBuilder::for(User::class)`, `for(User::query())`
     * or `for(User::where(...))`.
     */
    protected function extractModelClass(?Node $node): ?string
    {
        if ($node instanceof Variable) {
            [$node] = $this->resolve($node, $this->variables);
        }

        $class = $this->extractClassConst($node);
        if ($class !== null) {
            return $class;
        }

        // User::query() / User::where(...)->...: only a model is a model.
        $root = $this->chainRoot($node);
        if ($root instanceof StaticCall && $root->class instanceof Node\Name) {
            $class = $this->resolveClassName($root->class);

            return class_exists($class) && is_subclass_of($class, Model::class) ? $class : null;
        }

        return null;
    }

    protected function extractClassConst(?Node $node): ?string
    {
        if (! $node instanceof ClassConstFetch) {
            return null;
        }
        if (! ($node->name instanceof Identifier && $node->name->name === 'class')) {
            return null;
        }

        return $this->resolveClassName($node->class) ?: null;
    }

    protected function resolveClassName(Node|string|null $class): string
    {
        if ($class === null) {
            return '';
        }
        if (is_string($class)) {
            return ltrim($class, '\\');
        }
        if (! $class instanceof Node\Name) {
            return '';
        }

        $shortName = $class->toString();

        if ($this->nameResolver) {
            return ($this->nameResolver)($shortName);
        }

        return $shortName;
    }

    protected function cleanDocText(string $doc): string
    {
        $lines = preg_split('/\r?\n/', $doc) ?: [];
        $text = [];
        foreach ($lines as $line) {
            $line = trim($line, " \t/*");
            if ($line === '' || str_starts_with($line, '@')) {
                continue;
            }
            $text[] = $line;
        }

        return trim(implode(' ', $text));
    }
}
