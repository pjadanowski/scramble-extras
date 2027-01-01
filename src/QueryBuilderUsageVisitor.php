<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use Spatie\QueryBuilder\AllowedInclude;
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
 * [...]`, `$filters[] = ...`), a class constant, a property's default, a
 * method that returns it, a spread or array_merge().
 */
class QueryBuilderUsageVisitor extends LocalValuesVisitor
{
    use FollowsQueryBuilders;
    use ReadsFilterEntries;
    use ReadsIncludes;
    use ReadsModelClass;
    use ReadsSorts;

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
     * includes (see IncludeNames).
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

    public function enterNode(Node $node)
    {
        $this->trackVariables($node);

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

        if ($node instanceof MethodCall && $node->name instanceof Identifier) {
            $this->readConfiguration($node, $node->name->name);
        }

        return null;
    }

    protected function readConfiguration(MethodCall $node, string $method): void
    {
        match ($method) {
            'allowedFilters' => $this->addFilters($node),
            'allowedSorts' => $this->addSorts($node),
            'allowedIncludes' => $this->addIncludes($node),
            'allowedFields' => $this->addFields($node),
            'defaultSort', 'defaultSorts' => $this->defaultSort = $this->defaultSortValue($node) ?? $this->defaultSort,
            'jsonPaginate' => $this->jsonPaginate = true,
            default => null,
        };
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

    /**
     * @param  array<int, string>  $list
     * @return array<int, string>
     */
    protected function append(array $list, string $value): array
    {
        return in_array($value, $list, true) ? $list : [...$list, $value];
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

    /**
     * The entries passed to a variadic-or-array method like
     * allowedSorts('a', 'b') / allowedSorts(['a', 'b']), each with the node
     * that carries its doc comment and the variables it can refer to. With
     * $branches, a condition (`$admin ? [...] : [...]`, match) gives the
     * entries of all its branches.
     *
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>
     */
    protected function listItems(MethodCall $node, bool $branches = true): array
    {
        $items = [];

        foreach ($node->args as $arg) {
            if ($arg instanceof Arg) {
                array_push($items, ...$this->expand($arg->value, $arg, $this->variables, $branches));
            }
        }

        return $items;
    }

    protected function isClass(Node $class, string $fqcn, string $shortName): bool
    {
        $resolved = $this->resolveClassName($class);

        return $resolved === $fqcn
            || $resolved === $shortName
            || ($resolved !== '' && class_exists($resolved) && is_a($resolved, $fqcn, true));
    }
}
