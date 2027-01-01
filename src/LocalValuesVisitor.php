<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer\Services\FileNameResolver;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeVisitorAbstract;

/**
 * Follows the variables of a method body while it is walked, so that an
 * expression in it can be read: which values a list has, whether it is
 * written inline or comes from a variable, a class constant, a property, a
 * method that returns it, or one of several branches.
 */
abstract class LocalValuesVisitor extends NodeVisitorAbstract
{
    use ExpandsLists;
    use TracksLoops;
    use TracksVariables;

    /** The class whose method is being walked. */
    protected ?string $currentClass = null;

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
        $this->loops = [];

        return null;
    }

    protected function argument(StaticCall|MethodCall|New_|FuncCall $call, int $position, string $name): ?Node\Expr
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
