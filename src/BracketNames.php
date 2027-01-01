<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Types\ArrayType as OpenApiArrayType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType as OpenApiObjectType;

/**
 * Flattens an object for a multipart body (flat form fields) or a query string
 * (flat parameters). Nested values take the bracket keys PHP parses back into
 * arrays: `address[city]` for an object's fields and `tags[]` for a list of
 * scalars or files. Lists of objects keep their schema: their keys need an
 * index.
 */
class BracketNames
{
    public static function flatten(OpenApiObjectType $schema): OpenApiObjectType
    {
        $flat = new OpenApiObjectType;
        self::flattenInto($flat, $schema, '', true);

        if ($schema->description !== '') {
            $flat->setDescription($schema->description);
        }

        return $flat;
    }

    /**
     * A nested field is required only when every object above it is.
     */
    private static function flattenInto(OpenApiObjectType $flat, OpenApiObjectType $schema, string $prefix, bool $parentRequired): void
    {
        foreach ($schema->properties as $name => $type) {
            $key = $prefix === '' ? $name : "{$prefix}[{$name}]";
            $isRequired = $parentRequired && in_array($name, $schema->required, true);

            if ($type instanceof OpenApiObjectType && $type->properties !== []) {
                self::flattenInto($flat, $type, $key, $isRequired);

                continue;
            }

            if ($type instanceof OpenApiArrayType && ! $type->items instanceof OpenApiObjectType && ! $type->items instanceof Reference) {
                $key .= '[]';
            }

            $flat->addProperty($key, $type);

            if ($isRequired) {
                $flat->addRequired([$key]);
            }
        }
    }
}
