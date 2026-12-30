<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;
use Dedoc\Scramble\Support\Generator\Types\Type as OpenApiType;
use Dedoc\Scramble\Support\Type\ObjectType;
use ReflectionClass;
use ReflectionMethod;
use Spatie\LaravelData\Contracts\WrappableData;
use Throwable;

/**
 * The key laravel-data wraps a response in: the one given to ->wrap() (none
 * after ->withoutWrapping()), else the class's defaultWrap(), else
 * config('data.wrap').
 */
class ResponseWrapping
{
    /**
     * Attribute on an inferred type holding the key given to ->wrap(), or
     * false after ->withoutWrapping().
     */
    public const ATTRIBUTE = 'scramble-extras:wrap';

    public static function keyFor(ObjectType $type): ?string
    {
        if (! is_a($type->name, WrappableData::class, true)) {
            return null;
        }

        $explicit = $type->getAttribute(self::ATTRIBUTE);
        if ($explicit !== null) {
            return $explicit === false ? null : $explicit;
        }

        return self::defaultWrap($type->name) ?? self::globalKey();
    }

    public static function globalKey(): ?string
    {
        return config('data.wrap') ?: null;
    }

    public static function wrap(?string $key, OpenApiType $schema): OpenApiType
    {
        return $key === null
            ? $schema
            : (new OpenApiObjectType)->addProperty($key, $schema)->setRequired([$key]);
    }

    private static function defaultWrap(string $class): ?string
    {
        if (! method_exists($class, 'defaultWrap')) {
            return null;
        }

        try {
            return (new ReflectionMethod($class, 'defaultWrap'))
                ->invoke((new ReflectionClass($class))->newInstanceWithoutConstructor());
        } catch (Throwable) {
            // It depends on the instance's data: unknown here.
            return null;
        }
    }
}
