<?php

namespace PawelJadanowski\ScrambleExtras;

use ReflectionProperty;
use Spatie\LaravelData\Attributes\Validation as V;

/**
 * Tells which properties hold an uploaded file, by their type or their rules.
 */
class FileProperties
{
    public static function includes(ReflectionProperty $property): bool
    {
        $type = $property->getType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : ($type ? [$type] : []);

        foreach ($types as $t) {
            if ($t instanceof \ReflectionNamedType && is_a($t->getName(), \SplFileInfo::class, true)) {
                return true;
            }
        }

        foreach ([V\File::class, V\Image::class, V\Mimes::class, V\MimeTypes::class, V\Dimensions::class] as $fileRule) {
            if ($property->getAttributes($fileRule) !== []) {
                return true;
            }
        }

        return false;
    }
}
