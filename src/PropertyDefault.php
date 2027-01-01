<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use ReflectionProperty;
use Spatie\LaravelData\Support\DataConfig;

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

        $definition = app(DataConfig::class)->getDataClass($property->class)->properties->get($property->getName());
        $default = $definition?->hasDefaultValue ? $this->jsonValue($definition->defaultValue) : null;

        // An empty PHP array would be a JSON list, not an object.
        if ($default === null || ($default === [] && $type instanceof OpenApiObjectType)) {
            return;
        }

        $type->default($default);
    }

    public function exists(ReflectionProperty $property): bool
    {
        if (! $property->isPromoted()) {
            return $property->hasDefaultValue();
        }

        $constructor = $property->getDeclaringClass()->getConstructor();
        if (! $constructor) {
            return false;
        }

        foreach ($constructor->getParameters() as $param) {
            if ($param->getName() === $property->getName()) {
                return $param->isDefaultValueAvailable() || $param->isOptional();
            }
        }

        return false;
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
