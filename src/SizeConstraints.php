<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType as OpenApiIntegerType;
use Dedoc\Scramble\Support\Generator\Types\NumberType as OpenApiNumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;

/**
 * Puts the size rules (#[Min], #[Between], #[GreaterThan], #[Digits], ...) on a
 * schema: what they bound depends on its type.
 */
class SizeConstraints
{
    public function __construct(protected StringPatterns $patterns) {}

    public function min(AttributeAnalysis $a, mixed $value): void
    {
        $this->applyBound($a, 'min', $value);
    }

    public function max(AttributeAnalysis $a, mixed $value): void
    {
        $this->applyBound($a, 'max', $value);
    }

    /**
     * Laravel's size rules count kilobytes of a file, items of an array and
     * characters of a string, and compare the value of a number.
     *
     * @param  'min'|'max'  $bound
     */
    protected function applyBound(AttributeAnalysis $a, string $bound, mixed $value): void
    {
        if (! is_numeric($value)) {
            return;
        }

        $value = $value + 0;
        $type = $a->type;

        if ($a->isFile) {
            $a->addNote(($bound === 'min' ? 'Minimum' : 'Maximum')." file size: {$value} kilobytes.");

            return;
        }

        // A map: Scramble's object type has no minProperties.
        if ($type instanceof OpenApiObjectType) {
            $a->addNote(($bound === 'min' ? 'Minimum' : 'Maximum')." number of entries: {$value}.");

            return;
        }

        if ($type instanceof OpenApiArrayType || $type instanceof OpenApiStringType) {
            $value = (int) $value;
        } elseif (! $type instanceof OpenApiNumberType) {
            return;
        }

        $bound === 'min' ? $type->setMin($value) : $type->setMax($value);
    }

    /**
     * #[GreaterThan] and its siblings compare with a number, which becomes a
     * bound, or with another field, which is described in a note.
     *
     * @param  'min'|'max'  $bound
     */
    public function comparison(AttributeAnalysis $a, string $bound, mixed $value, bool $exclusive): void
    {
        if (is_numeric($value)) {
            $exclusive ? $this->applyExclusiveBound($a, $bound, $value) : $this->applyBound($a, $bound, $value);

            return;
        }

        $field = AttributeValues::stringify($value);
        if ($field !== '') {
            $comparison = ($bound === 'min' ? 'greater' : 'less').' than'.($exclusive ? '' : ' or equal to');
            $a->addNote("Must be {$comparison} field {$field}.");
        }
    }

    /**
     * @param  array<int, mixed>  $args
     */
    public function between(AttributeAnalysis $a, array $args): void
    {
        $this->min($a, $args[0] ?? null);
        $this->max($a, $args[1] ?? null);
    }

    public function size(AttributeAnalysis $a, mixed $value): void
    {
        $this->min($a, $value);
        $this->max($a, $value);
    }

    /**
     * @param  'min'|'max'  $bound
     */
    protected function applyExclusiveBound(AttributeAnalysis $a, string $bound, mixed $value): void
    {
        if (! is_numeric($value)) {
            return;
        }

        $type = $a->type;

        // A length or an item count is whole: more than 3 is at least 4.
        if (! $a->isFile && ($type instanceof OpenApiStringType || $type instanceof OpenApiArrayType)) {
            $this->applyBound($a, $bound, $bound === 'min' ? floor($value + 0) + 1 : max(0, ceil($value + 0) - 1));

            return;
        }

        if (! ($type instanceof OpenApiNumberType)) {
            return;
        }

        $rich = $this->upgradeNumber($a, $type);
        $bound === 'min'
            ? $rich->setExclusiveMin($value + 0)
            : $rich->setExclusiveMax($value + 0);
    }

    public function multipleOf(AttributeAnalysis $a, mixed $value): void
    {
        if (! is_numeric($value)) {
            return;
        }

        $type = $a->type;
        if (! ($type instanceof OpenApiNumberType)) {
            return;
        }

        $this->upgradeNumber($a, $type)->setMultipleOf($value + 0);
    }

    protected function upgradeNumber(AttributeAnalysis $a, OpenApiNumberType $current): ConstrainedNumberType
    {
        if ($current instanceof ConstrainedNumberType) {
            return $current;
        }

        $rich = new ConstrainedNumberType($current->type);
        $rich->setMin($current->min);
        $rich->setMax($current->max);
        $rich->addProperties($current);
        $rich->format($current->format);
        $a->type = $rich;

        return $rich;
    }

    public function digits(AttributeAnalysis $a, mixed $count): void
    {
        if (! is_numeric($count)) {
            return;
        }

        $this->digitsBetween($a, $count, $count);
    }

    /**
     * On an integer, a digit count bounds the value (3 digits: 100-999); on
     * a string, it bounds the length and the characters.
     */
    public function digitsBetween(AttributeAnalysis $a, mixed $min, mixed $max): void
    {
        if (! is_numeric($min) || ! is_numeric($max)) {
            return;
        }

        $min = (int) $min;
        $max = (int) $max;

        if (self::isInteger($a->type)) {
            $this->minDigits($a, $min);
            $this->maxDigits($a, $max);

            return;
        }

        if ($a->type instanceof OpenApiStringType) {
            $a->type->setMin($min);
            $a->type->setMax($max);
        }

        $this->patterns->apply($a, $min === $max ? '^\\d{'.$min.'}$' : '^\\d{'.$min.','.$max.'}$');
    }

    public function minDigits(AttributeAnalysis $a, mixed $count): void
    {
        if (! is_numeric($count)) {
            return;
        }

        if (self::isInteger($a->type)) {
            $a->type->setMin($this->smallestWithDigits((int) $count) ?? $a->type->min);
        } elseif ($a->type instanceof OpenApiStringType) {
            $a->type->setMin((int) $count);
        }
    }

    public function maxDigits(AttributeAnalysis $a, mixed $count): void
    {
        if (! is_numeric($count)) {
            return;
        }

        if (self::isInteger($a->type)) {
            $a->type->setMax($this->largestWithDigits((int) $count) ?? $a->type->max);
        } elseif ($a->type instanceof OpenApiStringType) {
            $a->type->setMax((int) $count);
        }
    }

    /**
     * An int property stays `type: integer` after #[GreaterThan]/#[MultipleOf]
     * upgrade it to ConstrainedNumberType, which is not an IntegerType.
     */
    public static function isInteger(OpenApiType $type): bool
    {
        return $type instanceof OpenApiIntegerType
            || ($type instanceof OpenApiNumberType && $type->type === 'integer');
    }

    /**
     * Null when the number doesn't fit in an integer, which then can't break
     * the bound either.
     */
    protected function smallestWithDigits(int $digits): ?int
    {
        $smallest = $digits <= 1 ? 0 : 10 ** ($digits - 1);

        return is_int($smallest) ? $smallest : null;
    }

    protected function largestWithDigits(int $digits): ?int
    {
        $next = 10 ** max($digits, 1);

        return is_int($next) ? $next - 1 : null;
    }

    /**
     * The minimum length is 12 unless given. It is unknown when the rule comes
     * from elsewhere (`default: true`, a `rule` object, a reference).
     *
     * @param  array<int, mixed>  $args
     */
    public function password(AttributeAnalysis $a, array $args): void
    {
        $a->type->format('password');

        if (($args[7] ?? false) === false && ($args[8] ?? null) === null) {
            $this->min($a, $args[0] ?? 12);
        }

        $requirements = array_keys(array_filter([
            'letters' => $args[1] ?? false,
            'upper and lower case letters' => $args[2] ?? false,
            'numbers' => $args[3] ?? false,
            'symbols' => $args[4] ?? false,
        ], fn (mixed $value) => $value === true));

        if ($requirements !== []) {
            $a->addNote('Must contain: '.implode(', ', $requirements).'.');
        }
    }
}
