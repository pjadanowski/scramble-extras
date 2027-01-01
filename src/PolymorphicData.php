<?php

namespace PawelJadanowski\ScrambleExtras;

use BackedEnum;
use Illuminate\Support\Arr;
use PhpParser\Node;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use ReflectionClass;
use ReflectionMethod;
use Spatie\LaravelData\Contracts\PropertyMorphableData;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;
use Throwable;

/**
 * An abstract Data whose morph() method chooses the class by the properties
 * with #[PropertyForMorph]. The classes are found by asking it about every
 * value those properties can have.
 */
class PolymorphicData
{
    /**
     * Upper bound on the combinations of values morph() is asked about.
     */
    private const MAX_COMBINATIONS = 500;

    /**
     * The classes an abstract Data can be, each with the values that lead to
     * it, by property. A class without values is what morph() falls back to.
     *
     * @return array<class-string, array<string, list<int|string>>>
     */
    public static function variants(string $class): array
    {
        if (! is_a($class, PropertyMorphableData::class, true) || ! (new ReflectionClass($class))->isAbstract()) {
            return [];
        }

        $values = array_map(fn (DataProperty $property) => self::valuesOf($property, $class), self::discriminators($class));

        if ($values === [] || array_product(array_map('count', $values)) > self::MAX_COMBINATIONS) {
            return [];
        }

        $fallback = self::morph($class, array_map(fn () => '#scramble-extras', $values));
        $variants = [];

        foreach (Arr::crossJoin(...$values) as $combination) {
            $variant = self::morph($class, $combination);

            if ($variant !== null && $variant !== $fallback) {
                foreach ($combination as $name => $value) {
                    $variants[$variant][$name][] = $value instanceof BackedEnum ? $value->value : $value;
                }
            }
        }

        $variants = array_map(fn (array $properties) => array_map(fn (array $found) => array_values(array_unique($found)), $properties), $variants);

        return $fallback === null ? $variants : $variants + [$fallback => []];
    }

    /**
     * The properties that decide on the class.
     *
     * @return array<string, DataProperty>
     */
    public static function discriminators(string $class): array
    {
        return app(DataConfig::class)->getDataClass($class)->properties
            ->filter(fn (DataProperty $property) => $property->morphable)
            ->keyBy(fn (DataProperty $property) => $property->name)
            ->all();
    }

    /**
     * @return list<int|string|BackedEnum>
     */
    private static function valuesOf(DataProperty $property, string $class): array
    {
        $enum = $property->type->findAcceptedTypeForBaseType(BackedEnum::class);

        return $enum !== null ? $enum::cases() : self::literals($class);
    }

    /**
     * The strings and numbers written in morph() and in the constants of its
     * class: a value it looks for is one of them.
     *
     * @return list<int|string>
     */
    private static function literals(string $class): array
    {
        $declaring = (new ReflectionMethod($class, 'morph'))->getDeclaringClass();

        $nodes = (new NodeFinder)->find(
            ClassMembers::statements($declaring->getName(), 'morph') ?? [],
            fn (Node $node) => $node instanceof String_ || $node instanceof Int_ || $node instanceof LNumber,
        );

        $constants = $declaring->getConstants();
        $keys = array_merge(...array_map(array_keys(...), array_values(array_filter($constants, is_array(...)))));

        $literals = [...array_map(fn (Node $node) => $node->value, $nodes), ...$keys, ...Arr::flatten($constants)];

        return array_values(array_unique(array_filter($literals, fn (mixed $value) => is_string($value) || is_int($value)), SORT_REGULAR));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return class-string|null
     */
    private static function morph(string $class, array $properties): ?string
    {
        try {
            $variant = $class::morph($properties);
        } catch (Throwable) {
            // A value it doesn't expect.
            return null;
        }

        return is_string($variant) && is_subclass_of($variant, $class) ? $variant : null;
    }
}
