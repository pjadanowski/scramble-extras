<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer\Services\FileNameResolver;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitorAbstract;
use ReflectionMethod;

/**
 * Follows the variables of a method body while it is walked, so that an
 * expression in it can be read: which values a list has, whether it is
 * written inline or comes from a variable, a class constant, a property, a
 * method that returns it, or one of several branches.
 */
abstract class LocalValuesVisitor extends NodeVisitorAbstract
{
    use TracksVariables;

    /** The class whose method is being walked. */
    protected ?string $currentClass = null;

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
        $this->branches = [];
        $this->outerVariables = [];

        return null;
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
     * What `[...]` or array_merge() puts together.
     *
     * @param  array<string, mixed>  $scope
     * @return list<array{0: Node\Expr, 1: Node, 2: array<string, mixed>}>|null
     */
    protected function listParts(Node\Expr $expr, array $scope): ?array
    {
        $parts = match (true) {
            $expr instanceof Array_ => $expr->items,
            $expr instanceof FuncCall && $expr->name instanceof Node\Name && $expr->name->toLowerString() === 'array_merge' => array_filter($expr->args, fn (Node $arg) => $arg instanceof Arg),
            default => null,
        };

        return $parts === null ? null : array_map(fn (ArrayItem|Arg $part) => [$part->value, $part, $scope], array_values($parts));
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

    /**
     * The method a call on `$this` or a class means, as `Class::method`.
     */
    protected function callKey(MethodCall|StaticCall $call): ?string
    {
        $class = $this->targetClass($call);

        return $class !== null && $call->name instanceof Identifier ? "{$class}::{$call->name->name}" : null;
    }

    /**
     * Replaces a local variable, a class constant or a property with its
     * value.
     *
     * @param  array<string, mixed>  $scope
     * @return array{0: Node\Expr, 1: array<string, mixed>}
     */
    protected function resolve(Node\Expr $expr, array $scope): array
    {
        while ($expr instanceof Variable && is_string($expr->name) && isset($scope[$expr->name])) {
            [$expr, $scope] = $scope[$expr->name];
        }

        if ($expr instanceof ClassConstFetch || $expr instanceof PropertyFetch || $expr instanceof StaticPropertyFetch) {
            $value = $expr instanceof ClassConstFetch ? $this->constantValue($expr) : $this->propertyDefault($expr);

            if (is_string($value) || is_array($value)) {
                return [ClassMembers::literal($value), []];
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
        return $node->name instanceof Identifier && $node->name->name !== 'class'
            ? ClassMembers::constant($this->classOf($node->class), $node->name->name)
            : null;
    }

    /**
     * The value `$this->sorts` / `self::$sorts` is declared with.
     */
    protected function propertyDefault(PropertyFetch|StaticPropertyFetch $node): mixed
    {
        return $node->name instanceof Identifier
            ? ClassMembers::propertyDefault($this->targetClass($node), $node->name->name)
            : null;
    }

    /**
     * The class whose member `$this->x`, `$this->x()`, `self::$x` or
     * `User::x()` means.
     */
    protected function targetClass(MethodCall|StaticCall|PropertyFetch|StaticPropertyFetch $node): ?string
    {
        return match (true) {
            $node instanceof StaticCall, $node instanceof StaticPropertyFetch => $this->classOf($node->class),
            $node->var instanceof Variable && $node->var->name === 'this' => $this->currentClass,
            default => null,
        };
    }

    /**
     * The class a name in the walked code stands for.
     */
    protected function classOf(Node $class): ?string
    {
        if (! $class instanceof Node\Name) {
            return null;
        }

        return in_array($class->toLowerString(), ['self', 'static'], true)
            ? $this->currentClass
            : $this->resolveClassName($class);
    }

    protected function chainRoot(?Node $expr): ?Node
    {
        while ($expr instanceof MethodCall) {
            $expr = $expr->var;
        }

        return $expr;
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

        if ($class instanceof Node\Name\FullyQualified) {
            return $shortName;
        }

        if ($this->nameResolver) {
            return ($this->nameResolver)($shortName);
        }

        return $shortName;
    }
}
