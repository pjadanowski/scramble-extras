<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\NumberType as OpenApiNumberType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType as OpenApiUnknownType;

/**
 * The values #[In] and #[Enum] allow, as the `enum` of a schema.
 */
class AllowedValues
{
    /**
     * @param  array<int, mixed>  $args
     */
    public static function in(AttributeAnalysis $a, array $args): void
    {
        // On an array, Laravel's `in` checks every item.
        $type = $a->type instanceof OpenApiArrayType && $a->type->items instanceof OpenApiType
            ? $a->type->items
            : $a->type;

        $values = array_map(fn (mixed $value) => self::coerce($type, $value), AttributeValues::scalarize($args));

        if ($values !== []) {
            $type->enum(array_values(array_unique($values, SORT_REGULAR)));
        }
    }

    /**
     * Laravel compares loosely, but a JSON Schema enum doesn't: 1 is
     * never valid for `type: string`.
     */
    private static function coerce(OpenApiType $type, mixed $value): mixed
    {
        return match (true) {
            $type instanceof OpenApiUnknownType => $value,
            $type instanceof OpenApiStringType && (is_int($value) || is_float($value)) => (string) $value,
            $type instanceof OpenApiNumberType && is_string($value) && is_numeric($value) => $value + 0,
            default => $value,
        };
    }

    /**
     * Only the cases the rule accepts: `only` and `except` narrow the enum.
     */
    public static function enum(AttributeAnalysis $a, mixed $enumClass, mixed $only = null, mixed $except = null): void
    {
        if (! is_string($enumClass) || ! is_a($enumClass, \BackedEnum::class, true)) {
            return;
        }

        $cases = array_filter(
            $enumClass::cases(),
            fn (\BackedEnum $case) => (! is_array($only) || $only === [] || in_array($case, $only, true))
                && (! is_array($except) || ! in_array($case, $except, true)),
        );

        $a->type->enum(array_values(array_map(fn (\BackedEnum $case) => self::coerce($a->type, $case->value), $cases)));
    }
}
