<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use ReflectionProperty;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataProperty;

/**
 * The default value of a Data property.
 */
class PropertyDefault
{
    /**
     * What the property is when the client leaves it out. A `@default` tag
     * says it better; null says nothing `nullable` doesn't.
     */
    public function apply(ReflectionProperty $property, OpenApiType $type): void
    {
        if (PhpDocTags::first((string) $property->getDocComment(), 'default') !== null) {
            return;
        }

        $definition = $this->definition($property);
        $default = $definition?->hasDefaultValue ? $this->jsonValue($definition->defaultValue) : null;

        // An empty PHP array would be a JSON list, not an object.
        if ($default === null || ($default === [] && $type instanceof OpenApiObjectType)) {
            return;
        }

        $type->default($default);
    }

    public function exists(ReflectionProperty $property): bool
    {
        return $this->definition($property)->hasDefaultValue ?? false;
    }

    protected function definition(ReflectionProperty $property): ?DataProperty
    {
        return app(DataConfig::class)->getDataClass($property->class)->properties->get($property->getName());
    }

    /**
     * A default as the client would send it, or null when it has no such
     * form (`new Carbon`, a Data object).
     */
    protected function jsonValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if (is_array($value)) {
            $items = array_map($this->jsonValue(...), $value);

            return in_array(null, $items, true) ? null : $items;
        }

        return is_scalar($value) ? $value : null;
    }
}
