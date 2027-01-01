<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\NumberType as OpenApiNumberType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType as OpenApiStringType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use ReflectionProperty;

/**
 * The `@example` and `@default` values in a property's PHPDoc.
 */
class PhpDocValues
{
    public function apply(ReflectionProperty $property, OpenApiType $type): void
    {
        $doc = (string) ($property->getDocComment() ?: '');
        if ($doc === '') {
            return;
        }

        $examples = array_map(fn (string $value) => $this->coerceValue($type, $value), PhpDocTags::values($doc, 'example'));
        if (count($examples) === 1) {
            $type->example($examples[0]);
        } elseif ($examples !== []) {
            $type->examples($examples);
        }

        $default = PhpDocTags::first($doc, 'default');
        if ($default !== null) {
            $type->default($this->coerceValue($type, $default));
        }
    }

    /**
     * A PHPDoc value as the property's type: `true` stays text on a string,
     * and `["a"]` is a list on an array.
     */
    protected function coerceValue(OpenApiType $type, string $raw): mixed
    {
        if ($type instanceof OpenApiStringType) {
            return $raw;
        }
        if ($type instanceof OpenApiNumberType && is_numeric($raw)) {
            return SizeConstraints::isInteger($type) ? (int) $raw : (float) $raw;
        }
        if ($type instanceof OpenApiArrayType || $type instanceof OpenApiObjectType) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : $raw;
        }
        if (in_array(strtolower($raw), ['true', 'false'], true)) {
            return strtolower($raw) === 'true';
        }

        return $raw;
    }
}
