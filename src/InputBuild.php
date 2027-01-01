<?php

namespace PawelJadanowski\ScrambleExtras;

use Closure;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\ObjectType;

/**
 * The input (request) schema being built. Nested Data reach their own build
 * through Scramble's transformer, which can't pass anything on to them, so what
 * they need to know is kept here.
 */
class InputBuild
{
    /**
     * Attribute put on object types met while building an input schema. It
     * marks them for inlining as input, and makes Scramble's TypeTransformer
     * skip its cache for them.
     */
    public const ATTRIBUTE = 'scramble-extras:input';

    /**
     * Data classes being built, outermost first. While it isn't empty, nested
     * Data are inlined with their own input projection instead of referencing
     * their output component.
     *
     * @var list<string>
     */
    private static array $stack = [];

    private static ?RouteInfo $route = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public static function forRoute(RouteInfo $route, Closure $build): mixed
    {
        $previous = self::$route;
        self::$route = $route;

        try {
            return $build();
        } finally {
            self::$route = $previous;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public static function of(string $dataClass, Closure $build): mixed
    {
        return self::with([...self::$stack, $dataClass], $build);
    }

    /**
     * An output component can be built from inside an input schema (a
     * self-referencing Data falls back to its component). Its own nested Data
     * must reference output components.
     *
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T
     */
    public static function suspended(Closure $build): mixed
    {
        return self::with([], $build);
    }

    /**
     * The route the input is for, null when unknown.
     */
    public static function route(): ?RouteInfo
    {
        return self::$route;
    }

    public static function isActive(): bool
    {
        return self::$stack !== [];
    }

    /**
     * Whether the Data being built is the one the request is turned into.
     */
    public static function isOutermost(): bool
    {
        return count(self::$stack) === 1;
    }

    /**
     * Whether a nested Data type should be inlined with its input projection:
     * an input schema is being built, the type was met by that build (an
     * untagged type may be another component being built along the way, which
     * must stay output), and the class isn't already being built further up (a
     * self-referencing Data would recurse forever).
     */
    public static function shouldInline(ObjectType $type): bool
    {
        return self::isActive()
            && $type->getAttribute(self::ATTRIBUTE) === true
            && ! in_array($type->name, self::$stack, true)
            && ! self::isBuildingVariantOf($type->name);
    }

    /**
     * A PolymorphicData inside one of its own classes would recurse forever
     * too.
     */
    private static function isBuildingVariantOf(string $class): bool
    {
        return array_filter(self::$stack, fn (string $built) => is_subclass_of($built, $class)) !== []
            && PolymorphicData::variants($class) !== [];
    }

    /**
     * @template T
     *
     * @param  list<string>  $stack
     * @param  Closure(): T  $build
     * @return T
     */
    private static function with(array $stack, Closure $build): mixed
    {
        $previous = self::$stack;
        self::$stack = $stack;

        try {
            return $build();
        } finally {
            self::$stack = $previous;
        }
    }
}
