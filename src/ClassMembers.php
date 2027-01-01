<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Infer\Reflector\MethodReflector;
use Dedoc\Scramble\Infer\Services\FileNameResolver;
use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use ReflectionClass;
use Throwable;

/**
 * Reads the constants, property defaults and methods the walked code refers to.
 */
class ClassMembers
{
    /**
     * A private constant is only visible on the class that declares it, which
     * can be a parent of $class.
     */
    public static function constant(?string $class, string $name): mixed
    {
        for (; $class !== null && (class_exists($class) || interface_exists($class)); $class = get_parent_class($class) ?: null) {
            $reflection = new ReflectionClass($class);

            if ($reflection->hasConstant($name)) {
                return $reflection->getConstant($name);
            }
        }

        return null;
    }

    /**
     * The value a property is declared with, a private one of a parent
     * included.
     */
    public static function propertyDefault(?string $class, string $name): mixed
    {
        for (; $class !== null && class_exists($class); $class = get_parent_class($class) ?: null) {
            $defaults = (new ReflectionClass($class))->getDefaultProperties();

            if (array_key_exists($name, $defaults)) {
                return $defaults[$name];
            }
        }

        return null;
    }

    /**
     * The strings of a value as AST, so they are read like inline ones. Of
     * other values, only the keys are kept.
     *
     */
    public static function literal(mixed $value): Expr
    {
        if (is_string($value)) {
            return new String_($value);
        }

        if (! is_array($value)) {
            return new ConstFetch(new Name('null'));
        }

        return new Array_(array_map(
            fn (mixed $item, int|string $key) => new ArrayItem(self::literal($item), is_string($key) ? new String_($key) : null),
            $value,
            array_keys($value),
        ));
    }

    /**
     * The body of a method, or null for one that isn't the application's own.
     *
     * @return array<Node\Stmt>|null
     */
    public static function statements(string $declaringClass, string $method): ?array
    {
        if (str_starts_with($declaringClass, 'Spatie\\QueryBuilder\\') || str_starts_with($declaringClass, 'Illuminate\\')) {
            return null;
        }

        try {
            return MethodReflector::make($declaringClass, $method)->getAstNode()?->stmts;
        } catch (Throwable) {
            return null;
        }
    }

    public static function nameResolver(?string $class): ?FileNameResolver
    {
        $file = $class !== null && class_exists($class) ? (new ReflectionClass($class))->getFileName() : false;

        return $file ? FileNameResolver::createForFile($file) : null;
    }
}
