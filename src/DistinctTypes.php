<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Type\Literal\LiteralStringType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;

/**
 * Scramble keeps one of several returned types of the same class, whatever
 * their attributes say. It does compare what it knows of their properties, so
 * that is where the difference is noted.
 */
class DistinctTypes
{
    private const PROPERTY = '#scramble-extras';

    public static function mark(ObjectType $type): void
    {
        // Older Scramble versions only compare names.
        if (! property_exists($type, 'propertyTypes')) {
            return;
        }

        $shape = ResponseShape::of($type);

        $type->propertyTypes[self::PROPERTY] = new LiteralStringType((string) json_encode([
            $type->getAttribute(ResponseWrapping::ATTRIBUTE),
            $type->getAttribute(LaravelDataResponseMethodReturnTypeExtension::ARRAY_ATTRIBUTE),
            $shape->partials,
            array_map(fn (Type $value) => $value->toString(), $shape->additional),
        ]));
    }
}
