<?php

namespace PawelJadanowski\ScrambleExtras;

use Illuminate\Support\Arr;
use ReflectionAttribute;
use ReflectionClass;
use Spatie\LaravelData\Support\Validation\References\FieldReference;

/**
 * The arguments of a validation attribute, and how they read in a description.
 */
class AttributeValues
{
    /**
     * The attribute's arguments by position. Named arguments are put at the
     * position of their constructor parameter; extra ones (collected by a
     * variadic parameter) come last.
     *
     * @param  ReflectionAttribute<object>  $attribute
     * @return array<int, mixed>
     */
    public static function of(ReflectionAttribute $attribute): array
    {
        $arguments = $attribute->getArguments();

        if (array_is_list($arguments) || ! class_exists($attribute->getName())) {
            return $arguments;
        }

        $parameters = (new ReflectionClass($attribute->getName()))->getConstructor()?->getParameters() ?? [];
        foreach ($parameters as $position => $parameter) {
            if (array_key_exists($parameter->getName(), $arguments)) {
                $arguments[$position] = $arguments[$parameter->getName()];
                unset($arguments[$parameter->getName()]);
            }
        }

        $named = array_filter($arguments, 'is_string', ARRAY_FILTER_USE_KEY);
        $positional = array_diff_key($arguments, $named);
        ksort($positional);

        foreach ($named as $value) {
            $positional[] = $value;
        }

        return $positional;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, scalar>
     */
    public static function scalarize(array $values): array
    {
        $out = [];
        foreach (Arr::flatten($values) as $v) {
            if ($v instanceof \BackedEnum) {
                $out[] = $v->value;
            } elseif ($v instanceof \UnitEnum) {
                $out[] = $v->name;
            } elseif (is_scalar($v)) {
                $out[] = $v;
            }
        }

        return $out;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    public static function listOf(array $values, string $separator = ', '): string
    {
        return implode($separator, array_map(self::stringify(...), Arr::flatten($values)));
    }

    public static function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if ($value instanceof FieldReference) {
            return $value->name;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return (string) $value;
        }

        return '';
    }
}
