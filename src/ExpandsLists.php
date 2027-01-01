<?php

namespace PawelJadanowski\ScrambleExtras;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use ReflectionMethod;

/**
 * Lists the entries an expression puts in a list, wherever they are written.
 */
trait ExpandsLists
{
    /**
     * How deep methods returning lists are read from each other.
     */
    private const MAX_CALL_DEPTH = 5;

    /**
     * The methods whose returned values are being read, outermost first. One
     * that calls itself isn't read again.
     *
     * @var list<string>
     */
    protected array $callStack = [];

    /**
     * The entries of a list, or the expression itself when it isn't one.
     *
     * @param  array<string, mixed>  $scope
     * @param  bool  $branches  whether the entries of every branch of a condition are wanted
     * @param  bool  $calls  whether methods are read for what they return
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>
     */
    protected function expand(Node\Expr $expr, Node $host, array $scope, bool $branches = true, bool $calls = true): array
    {
        [$expr, $scope] = $this->resolve($expr, $scope);

        $parts = $this->listParts($expr, $scope)
            ?? $this->mappedParts($expr, $scope, $branches, $calls)
            ?? ($branches ? $this->branchParts($expr, $host, $scope) : null);

        if ($parts === null && $calls && ($expr instanceof MethodCall || $expr instanceof StaticCall)) {
            return $this->expandCall($expr, $scope, $branches) ?? [[$expr, $host, $scope]];
        }

        return $parts === null ? [[$expr, $host, $scope]] : $this->expandAll($parts, $branches, $calls);
    }

    /**
     * @param  list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>  $parts
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>
     */
    protected function expandAll(array $parts, bool $branches, bool $calls): array
    {
        $items = [];
        foreach ($parts as [$expr, $host, $scope]) {
            array_push($items, ...$this->expand($expr, $host, $scope, $branches, $calls));
        }

        return $items;
    }

    /**
     * What `[...]` or a function that returns the entries it is given puts
     * together.
     *
     * @param  array<string, mixed>  $scope
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>|null
     */
    protected function listParts(Node\Expr $expr, array $scope): ?array
    {
        $parts = match (true) {
            $expr instanceof Array_ => $expr->items,
            $this->isCallTo($expr, 'array_merge') => array_filter($expr->args, fn (Node $arg) => $arg instanceof Arg),
            $this->isCallTo($expr, 'array_filter', 'array_values', 'array_unique', 'array_reverse') => array_slice($expr->args, 0, 1),
            $this->isCallTo($expr, 'array_keys') => $this->keysOf($expr, $scope),
            default => null,
        };

        return $parts === null ? null : array_map(fn (ArrayItem|Arg $part) => [$part->value, $part, $scope], array_values($parts));
    }

    protected function isCallTo(Node\Expr $expr, string ...$functions): bool
    {
        return $expr instanceof FuncCall && $expr->name instanceof Node\Name && in_array($expr->name->toLowerString(), $functions, true);
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return list<ArrayItem>|null
     */
    protected function keysOf(FuncCall $call, array $scope): ?array
    {
        $argument = $this->argument($call, 0, 'array');
        $list = $argument === null ? null : $this->resolve($argument, $scope)[0];

        if (! $list instanceof Array_) {
            return null;
        }

        $items = array_filter($list->items, fn (?ArrayItem $item) => $item?->key !== null);

        return array_map(fn (ArrayItem $item) => new ArrayItem($item->key, null, false, $item->getAttributes()), array_values($items));
    }

    /**
     * What array_map() makes of each entry: the code of its callback, read with
     * the parameter standing for the entry.
     *
     * @param  array<string, mixed>  $scope
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>|null
     */
    protected function mappedParts(Node\Expr $expr, array $scope, bool $branches, bool $calls): ?array
    {
        if (! $this->isCallTo($expr, 'array_map') || count($expr->args) !== 2) {
            return null;
        }

        $list = $this->argument($expr, 1, 'array');
        $callback = $this->argument($expr, 0, 'callback');
        [$parameter, $result] = $callback === null ? [null, null] : $this->callbackResult($callback);

        if ($list === null || $parameter === null || $result === null) {
            return null;
        }

        return array_map(
            fn (array $entry) => [$result, $entry[1], [$parameter => [$entry[0], $entry[2]]] + $scope],
            $this->expand($list, $list, $scope, $branches, $calls),
        );
    }

    /**
     * The first parameter of a callback that only returns something, and what
     * it returns.
     *
     * @return array{0: string|null, 1: Node\Expr|null}
     */
    protected function callbackResult(Node\Expr $callback): array
    {
        // AllowedFilter::exact(...)
        if ($callback instanceof StaticCall && $callback->isFirstClassCallable()) {
            return ['entry', new StaticCall($callback->class, $callback->name, [new Arg(new Variable('entry'))])];
        }

        if (! $callback instanceof ArrowFunction && ! $callback instanceof Closure) {
            return [null, null];
        }

        $only = $callback instanceof ArrowFunction ? null : ($callback->stmts[0] ?? null);
        $result = $callback instanceof ArrowFunction ? $callback->expr : ($only instanceof Return_ ? $only->expr : null);
        $parameter = ($callback->params[0] ?? null)?->var;

        return [$parameter instanceof Variable && is_string($parameter->name) ? $parameter->name : null, $result];
    }

    /**
     * The branches of `?:` and `match`, and what an `if` left in a variable.
     *
     * @param  array<string, mixed>  $scope
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>|null
     */
    protected function branchParts(Node\Expr $expr, Node $host, array $scope): ?array
    {
        return match (true) {
            $expr instanceof AlternativeValues => $expr->items,
            $expr instanceof Ternary => [[$expr->if ?? $expr->cond, $host, $scope], [$expr->else, $host, $scope]],
            $expr instanceof Match_ => array_map(fn (MatchArm $arm) => [$arm->body, $host, $scope], array_values($expr->arms)),
            default => null,
        };
    }

    /**
     * The entries of what `$this->filters()`, `self::filters()` or
     * `User::filters()` returns; null when that can't be read.
     *
     * @param  array<string, mixed>  $scope
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>|null
     */
    protected function expandCall(MethodCall|StaticCall $call, array $scope, bool $branches): ?array
    {
        $key = $this->callKey($call);

        if ($key === null || in_array($key, $this->callStack, true) || count($this->callStack) >= self::MAX_CALL_DEPTH) {
            return null;
        }

        [$class, $method] = explode('::', $key);
        $returned = method_exists($class, $method) ? $this->returnedValues($class, new ReflectionMethod($class, $method), $call, $scope) : [];

        if ($returned === [] || (! $branches && count($returned) > 1)) {
            return null;
        }

        $this->callStack[] = $key;
        $items = $this->expandAll($returned, $branches, calls: true);
        array_pop($this->callStack);

        return $items;
    }

    /**
     * One value per return statement.
     *
     * @param  array<string, mixed>  $scope
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>
     */
    protected function returnedValues(string $class, ReflectionMethod $method, MethodCall|StaticCall $call, array $scope): array
    {
        $declaring = $method->getDeclaringClass()->getName();
        $stmts = ClassMembers::statements($declaring, $method->getName());

        if ($stmts === null) {
            return [];
        }

        $arguments = [];
        foreach ($method->getParameters() as $position => $parameter) {
            $argument = $parameter->isVariadic() ? null : $this->argument($call, $position, $parameter->getName());

            if ($argument !== null) {
                $arguments[$parameter->getName()] = [$argument, $scope];
            }
        }

        $reader = new ReturnedValuesVisitor($arguments);
        $reader->enterClass($class, ClassMembers::nameResolver($declaring));

        // Cloned, since the values are changed to be read by this visitor.
        $stmts = (new NodeTraverser(new CloningVisitor, new SelfResolvingVisitor($class)))->traverse($stmts);
        (new NodeTraverser($reader))->traverse($stmts);

        return $reader->returned;
    }
}
