<?php

namespace PawelJadanowski\ScrambleExtras;

use Dedoc\Scramble\Support\Generator\Types\MixedType;
use Dedoc\Scramble\Support\Generator\Types\Type;

/**
 * A value of any type. Older Scramble versions write an empty schema for it,
 * without the description or the allowed values.
 */
class AnyType extends MixedType
{
    public function toArray()
    {
        $array = (array) Type::toArray();
        unset($array['type']);

        // Yes, an object: an empty array would be a JSON list.
        return $array === [] ? (object) [] : $array;
    }
}
